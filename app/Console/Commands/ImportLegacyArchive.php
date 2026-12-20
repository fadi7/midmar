<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\RecordEvents;
use App\Support\VerificationLink;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * One-off import of the old archive (tables box, attach, comments, users in a MySQL database on the same server)
 * and its files (named {attach.id}{extension}). Rows that share a number are merged into one letter: the last added
 * is the letter and its file the main attachment; the others' files become supplementary attachments and a note
 * lists their recipients, subjects and dates. The source database and folder are only read.
 */
class ImportLegacyArchive extends Command
{
    protected $signature = 'archive:import-legacy
        {--source= : Folder holding the old files}
        {--legacy-database=legacy_archive : Database holding the old tables}
        {--actor= : Email of the account recorded as having imported everything}
        {--signer= : Id of the signer recorded on issued letters}
        {--dry-run : Import inside a transaction that is rolled back, without copying files}';

    protected $description = 'Import the old archive database and files into an empty archive';

    private const TYPES = ['0' => 'incoming', '1' => 'outgoing', '2' => 'circular'];

    private const MEDIA_TYPES = [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    /** Organizations longer than this are a person's description and go to the addressee name. */
    private const PERSON_LENGTH = 80;

    private int $actorId;

    private object $signer;

    private bool $dryRun;

    private string $source;

    /** @var array<string, int> */
    private array $organizations = [];

    /** @var array<int, int> legacy user id => user id */
    private array $users = [];

    /** @var list<string> */
    private array $writtenFiles = [];

    /** @var array<string, int> */
    private array $counts = [];

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');
        $this->source = rtrim((string) $this->option('source'), '\\/');
        $actor = User::query()->where('email', (string) $this->option('actor'))->first();
        $signer = DB::table('signers')->where('id', (int) $this->option('signer'))->first();
        if (! is_dir($this->source) || $actor === null || $signer === null) {
            $this->error('Give an existing --source folder, an --actor account email and a --signer id.');

            return self::FAILURE;
        }
        if (DB::table('correspondence_records')->exists()) {
            $this->error('The archive already has records. Import only into an empty archive.');

            return self::FAILURE;
        }
        $this->actorId = (int) $actor->id;
        $this->signer = $signer;
        config(['database.connections.legacy' => ['database' => (string) $this->option('legacy-database')] + config('database.connections.'.config('database.default'))]);

        DB::beginTransaction();
        try {
            $this->importUsers();
            $this->importOrganizations();
            $this->importRecords();
            $this->bumpSequences();
            $this->dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $failure) {
            DB::rollBack();
            foreach ($this->writtenFiles as $key) {
                Storage::disk('local')->delete($key);
            }
            throw $failure;
        }
        if ($this->dryRun) {
            $this->warn('Dry run: nothing was saved.');
        }

        $this->table(['Item', 'Count'], collect($this->counts)->map(fn ($count, $item) => [$item, $count])->values()->all());

        return self::SUCCESS;
    }

    private function legacy(string $table): Builder
    {
        return DB::connection('legacy')->table($table);
    }

    private function count(string $item, int $by = 1): void
    {
        $this->counts[$item] = ($this->counts[$item] ?? 0) + $by;
    }

    /** Old accounts with a matching email are reused; the others are created inactive, without roles, for an admin to finish. */
    private function importUsers(): void
    {
        foreach ($this->legacy('users')->get() as $old) {
            $email = trim((string) $old->email);
            $existing = $email === '' ? null : DB::table('users')->where('email', $email)->value('id');
            if ($existing !== null) {
                $this->users[$old->id] = (int) $existing;

                continue;
            }
            $this->users[$old->id] = (int) DB::table('users')->insertGetId([
                'name' => mb_substr(trim((string) $old->name) ?: (string) $old->username, 0, 180),
                'email' => $email !== '' ? $email : "legacy-user-{$old->id}@midmar.invalid",
                'password' => bcrypt(Str::random(40)),
                'active' => false,
                'created_at' => now(),
            ]);
            $this->count('Accounts created (inactive)');
        }
    }

    private function importOrganizations(): void
    {
        $names = $this->legacy('box')->where('type', '!=', '2')->pluck('from_to')
            ->map(fn ($name) => $this->clean((string) $name))
            ->filter(fn ($name) => $name !== '' && mb_strlen($name) < self::PERSON_LENGTH)->unique();
        foreach ($names as $name) {
            $this->organizations[$name] = (int) (DB::table('organizations')->where('name', $name)->value('id')
                ?? DB::table('organizations')->insertGetId(['name' => $name]));
        }
        $this->count('Organizations', count($this->organizations));
    }

    private function importRecords(): void
    {
        $boxes = $this->legacy('box')->orderBy('id')->get();
        $attachments = $this->legacy('attach')->orderBy('type')->orderBy('id')->get()->groupBy('b_id');
        $comments = $this->legacy('comments')->orderBy('date')->orderBy('id')->get()->groupBy('b_id');
        $groups = $boxes->groupBy(fn ($box) => "{$box->type}-{$box->year}-{$box->b_id}");
        $bar = $this->output->createProgressBar($groups->count());

        foreach ($groups as $group) {
            /** @var Collection<int, object> $group */
            $main = $group->last();
            $merged = $group->slice(0, -1)->values();
            $type = self::TYPES[$main->type];
            $date = $this->documentDate($main, $boxes);
            $recordId = $this->insertRecord($main, $type, $date);
            $this->count(['incoming' => 'Incoming', 'outgoing' => 'Outgoing', 'circular' => 'Circulars'][$type]);

            $files = $this->copyAttachments($recordId, $attachments->get($main->id, collect()), true);
            foreach ($merged as $other) {
                $files['missing'] = array_merge($files['missing'], $this->copyAttachments($recordId, $attachments->get($other->id, collect()), false)['missing']);
            }
            if ($type !== 'incoming') {
                $this->issue($recordId, $type, $main, $date, $files['main']);
            }

            if ($date !== $this->rawDate($main)) {
                $this->note($recordId, 'تاريخ الكتاب في النسخة القديمة «'.($this->rawDate($main) ?? 'غير مسجل')."» لا يوافق سنة الترقيم {$main->year}؛ سُجل بتاريخ {$date}.", $main->date);
                $this->count('Dates corrected');
            }
            if ($merged->isNotEmpty()) {
                $this->note($recordId, $this->mergeNote($main, $merged), $date);
                $this->count('Duplicate numbers merged');
                $this->count('Rows folded into another letter', $merged->count());
            }
            if ($files['missing'] !== []) {
                $this->note($recordId, 'الملف غير موجود في النسخة القديمة: '.implode('، ', $files['missing']).'.', $date);
            }
            foreach ($group as $box) {
                foreach ($comments->get($box->id, collect()) as $comment) {
                    $this->note($recordId, (string) $comment->com, $comment->date, $this->users[$comment->u_id] ?? $this->actorId);
                    $this->count('Comments');
                }
            }
            $bar->advance();
        }
        $bar->finish();
        $this->newLine();
    }

    /** The old date when it falls in the numbering year; otherwise the same day in that year, or the date of the letter numbered before it. */
    private function documentDate(object $box, Collection $boxes): string
    {
        $raw = $this->rawDate($box);
        if ($raw !== null && (int) substr($raw, 0, 4) === (int) $box->year) {
            return $raw;
        }
        if ($raw !== null && checkdate((int) substr($raw, 5, 2), (int) substr($raw, 8, 2), (int) $box->year)) {
            return $box->year.substr($raw, 4);
        }
        $previous = $boxes->filter(fn ($other) => $other->type === $box->type && (int) $other->year === (int) $box->year
            && $other->b_id < $box->b_id && $this->rawDate($other) !== null && str_starts_with($this->rawDate($other), (string) $box->year))
            ->sortByDesc('b_id')->first();

        return $previous !== null ? $this->rawDate($previous) : "{$box->year}-01-01";
    }

    private function rawDate(object $box): ?string
    {
        $date = (string) $box->date;

        return $date === '' || str_starts_with($date, '0000') ? null : substr($date, 0, 10);
    }

    private function insertRecord(object $box, string $type, string $date): int
    {
        $subject = $this->clean((string) $box->desc);
        $party = $this->clean((string) $box->from_to);
        $isPerson = $party !== '' && $party !== 'all' && ! isset($this->organizations[$party]);
        $fields = [
            'record_type' => $type,
            'subject' => mb_substr($subject !== '' ? $subject : 'بدون موضوع', 0, 512),
            'body' => mb_strlen($subject) > 512 ? nl2br(e($subject)) : null,
            'organization_id' => $this->organizations[$party] ?? null,
            'addressee_name' => $isPerson ? mb_substr($party, 0, 180) : null,
            'created_by' => $this->actorId,
            'created_at' => $date.' 00:00:00',
            'updated_at' => $date.' 00:00:00',
        ];
        if ($type === 'incoming') {
            $fields += [
                'received_on' => $date, 'received_via' => 'أخرى', 'incoming_year' => (int) $box->year,
                'incoming_number' => (int) $box->b_id, 'incoming_status' => 'archived',
            ];
        } else {
            $fields += [
                'signer_id' => $this->signer->id, 'draft_document_date' => $date, 'sent_at' => $date.' 00:00:00',
                'approval_status' => 'approved', 'approval_decided_by' => $this->actorId, 'approval_decided_at' => $date.' 00:00:00',
            ];
        }

        return (int) DB::table('correspondence_records')->insertGetId($fields);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return array{main: ?int, missing: list<string>}
     */
    private function copyAttachments(int $recordId, Collection $rows, bool $isMainRow): array
    {
        $result = ['main' => null, 'missing' => []];
        foreach ($rows as $row) {
            $name = trim((string) $row->name);
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $path = $this->source.DIRECTORY_SEPARATOR.$row->id.($extension === '' ? '' : ".$extension");
            if (! is_file($path)) {
                $result['missing'][] = $name;
                $this->count('Files missing in the old copy');

                continue;
            }
            $role = $isMainRow && (int) $row->type === 0 && $result['main'] === null ? 'main' : 'supplementary';
            $key = 'legacy/'.Str::uuid().($extension === '' ? '' : ".$extension");
            if (! $this->dryRun) {
                $stream = fopen($path, 'rb');
                if ($stream === false || ! Storage::disk('local')->writeStream($key, $stream)) {
                    throw new RuntimeException("Unable to copy {$path}.");
                }
                fclose($stream);
                $this->writtenFiles[] = $key;
            }
            $id = (int) DB::table('attachments')->insertGetId([
                'record_id' => $recordId,
                'original_name' => mb_substr($name, 0, 255),
                'storage_key' => $key,
                'media_type' => self::MEDIA_TYPES[$extension] ?? 'application/octet-stream',
                'byte_size' => filesize($path),
                'sha256' => hash_file('sha256', $path, true),
                'attachment_role' => $role,
                'created_by' => $this->actorId,
            ]);
            if ($role === 'main') {
                $result['main'] = $id;
            }
            $this->count('Files copied');
        }

        return $result;
    }

    /** Old letters keep their number and date and their file as it is: no new stamp or QR. */
    private function issue(int $recordId, string $type, object $box, string $date, ?int $mainAttachment): void
    {
        DB::table('number_sequences')->insertOrIgnore(['record_type' => $type, 'archive_year' => (int) $box->year, 'last_number' => 0]);
        DB::table('issue_reservations')->insert([
            'record_id' => $recordId,
            'record_type' => $type,
            'archive_year' => (int) $box->year,
            'registration_number' => (int) $box->b_id,
            'document_date' => $date,
            'verification_token' => DB::raw("UNHEX('".bin2hex(random_bytes(VerificationLink::TOKEN_BYTES))."')"),
        ]);
        if ($mainAttachment === null) {
            $this->count('Letters without a file (number kept, not issued)');

            return;
        }
        DB::table('issuances')->insert([
            'record_id' => $recordId,
            'final_attachment_id' => $mainAttachment,
            'signer_id' => $this->signer->id,
            'signer_name' => $this->signer->name,
            'signer_title' => $this->signer->title,
            'signature_method' => 'uploaded_signed_file',
            'issued_at' => $date.' 00:00:00',
        ]);
    }

    /** @param  Collection<int, object>  $merged */
    private function mergeNote(object $main, Collection $merged): string
    {
        $lines = $merged->map(fn ($box) => '• '.$this->party((string) $box->from_to).' — '.$this->clean((string) $box->desc).' — '.($this->rawDate($box) ?? 'بدون تاريخ'));

        return "تكرر الرقم {$main->b_id}/{$main->year} في النسخة القديمة لأكثر من كتاب، فدُمجت في هذا الكتاب. المرفق الرئيسي من آخر كتاب أُضيف، "
            .'وملفات الكتب الأخرى مضافة كمرفقات فرعية. الكتب المدموجة:<br>'.$lines->map(fn ($line) => e($line))->implode('<br>');
    }

    private function party(string $value): string
    {
        $party = $this->clean($value);

        return $party === 'all' ? 'تعميم لجميع الجهات' : ($party !== '' ? $party : 'بدون جهة');
    }

    private function note(int $recordId, string $text, ?string $at, ?int $authorId = null): void
    {
        $body = str_contains($text, '<br>') ? $text : nl2br(e(trim($text)));
        if (trim(strip_tags($body)) === '') {
            return;
        }
        $at = $at === null || str_starts_with($at, '0000') ? now() : $at;
        $authorId ??= $this->actorId;
        $noteId = DB::table('notes')->insertGetId(['record_id' => $recordId, 'body' => $body, 'created_by' => $authorId, 'created_at' => $at]);
        RecordEvents::log($recordId, $authorId, 'note_added', extra: ['note_id' => $noteId, 'note_text' => $body, 'occurred_at' => $at, 'recorded_at' => $at]);
        $this->count('Notes');
    }

    private function bumpSequences(): void
    {
        DB::statement('INSERT INTO number_sequences (record_type, archive_year, last_number)
            SELECT record_type, archive_year, MAX(registration_number) FROM issue_reservations GROUP BY record_type, archive_year
            ON DUPLICATE KEY UPDATE last_number = GREATEST(number_sequences.last_number, VALUES(last_number))');
        DB::statement('INSERT INTO incoming_sequences (archive_year, last_number)
            SELECT incoming_year, MAX(incoming_number) FROM correspondence_records WHERE incoming_year IS NOT NULL GROUP BY incoming_year
            ON DUPLICATE KEY UPDATE last_number = GREATEST(incoming_sequences.last_number, VALUES(last_number))');
    }

    private function clean(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace("\u{0651}", '', $value)) ?? '');
    }
}
