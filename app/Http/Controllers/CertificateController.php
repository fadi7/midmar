<?php

namespace App\Http\Controllers;

use App\Services\CertificatePdf;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipArchive;

class CertificateController extends Controller
{
    private const TYPES = ['participation', 'merit', 'follow_up'];

    public function index(): JsonResponse
    {
        return response()->json(DB::table('certificate_events as events')
            ->leftJoin('certificates', function (JoinClause $join): void {
                $join->on('certificates.certificate_event_id', '=', 'events.id')->whereNull('certificates.deleted_at');
            })
            ->select('events.*')
            ->selectRaw('COUNT(certificates.id) AS total')
            ->selectRaw("SUM(CASE WHEN certificates.type = 'participation' AND certificates.revoked_at IS NULL THEN 1 ELSE 0 END) AS participation")
            ->selectRaw("SUM(CASE WHEN certificates.type = 'merit' AND certificates.revoked_at IS NULL THEN 1 ELSE 0 END) AS merit")
            ->selectRaw("SUM(CASE WHEN certificates.type = 'follow_up' AND certificates.revoked_at IS NULL THEN 1 ELSE 0 END) AS follow_up")
            ->selectRaw('COUNT(certificates.revoked_at) AS revoked')
            ->groupBy('events.id', 'events.name', 'events.location', 'events.starts_on', 'events.ends_on', 'events.issuer', 'events.certificate_types', 'events.issue_location', 'events.issue_date', 'events.created_at', 'events.updated_at')
            ->orderByDesc('events.starts_on')->orderByDesc('events.id')->get()->map($this->decodeEvent(...)));
    }

    public function storeEvent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:180',
            'location' => 'required|string|max:140',
            'starts_on' => 'required|date_format:Y-m-d',
            'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
            'issuer' => 'required|in:federation,center',
            'certificate_types' => 'required|array|list|min:1|max:3',
            'certificate_types.*' => ['required', 'distinct', Rule::in(self::TYPES)],
        ] + $this->issueDefaultsRules());
        $data['issue_location'] ??= config('archive.certificate_issue_location');
        $data['certificate_types'] = json_encode($data['certificate_types'], JSON_THROW_ON_ERROR);
        $id = DB::transaction(function () use ($request, $data): int {
            $id = DB::table('certificate_events')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            $this->logActivity($request, $id, 'event_created', ['name' => $data['name']]);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function updateDefaults(Request $request, int $event): JsonResponse
    {
        $before = $this->event($event);
        $data = $request->validate([
            'certificate_types' => 'sometimes|required|array|list|min:1|max:3',
            'certificate_types.*' => ['required', 'distinct', Rule::in(self::TYPES)],
        ] + $this->issueDefaultsRules());
        if (isset($data['certificate_types'])) {
            $data['certificate_types'] = json_encode($data['certificate_types'], JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('issue_location', $data)) {
            $data['issue_location'] ??= config('archive.certificate_issue_location');
        }
        DB::transaction(function () use ($request, $event, $data, $before): void {
            DB::table('certificate_events')->where('id', $event)->update($data + ['updated_at' => now()]);
            $old = array_intersect_key((array) $before, $data);
            if (isset($old['certificate_types'])) {
                $old['certificate_types'] = json_encode($old['certificate_types'], JSON_THROW_ON_ERROR);
            }
            $this->logActivity($request, $event, 'event_updated', ['old' => $old, 'new' => $data]);
        });

        return response()->json($this->event($event));
    }

    /** Finds a certificate by the code on its file name, e.g. SY-00042. */
    public function lookup(Request $request): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'regex:/^[A-Za-z]{2}-?\d{1,9}$/D']])['code'];
        $certificate = DB::table('certificates')->whereNull('deleted_at')
            ->where('country', strtoupper(substr($code, 0, 2)))->where('id', (int) ltrim(substr($code, 2), '-'))
            ->first(['id', 'certificate_event_id']);
        abort_unless($certificate, 404, 'لا توجد شهادة بهذا الرقم.');

        return response()->json(['id' => $certificate->id, 'event_id' => $certificate->certificate_event_id]);
    }

    public function show(int $event): JsonResponse
    {
        $details = $this->event($event);
        $certificates = $this->certificates($event)->orderByDesc('id')->get();

        return response()->json(['event' => $details, 'certificates' => $certificates]);
    }

    public function issue(Request $request, int $event): JsonResponse
    {
        $details = $this->event($event);
        if ($request->input('type') === 'merit' && $request->has('winners')) {
            return $this->issuePodium($request, $details);
        }
        $data = $request->validate([
            'country' => 'required|regex:/^[A-Z]{2}$/D',
            'type' => ['required', Rule::in($details->certificate_types)],
            'recipients' => 'required|array|list|min:1|max:100',
            'recipients.*' => $request->input('type') === 'merit' ? 'required|string|max:160' : 'required|string|max:263',
            'participation_role' => 'exclude_if:type,merit|nullable|string|max:100',
            'discipline' => 'exclude_unless:type,merit|required|string|max:120',
            'placement' => 'exclude_unless:type,merit|required|string|max:80',
        ] + $this->issueDefaultsRules());
        $recipients = $data['recipients'];
        unset($data['recipients']);
        $rows = [];
        foreach ($recipients as $index => $line) {
            $row = $data + ['recipient' => $line];
            if ($data['type'] !== 'merit') {
                $parts = preg_split('/\h+[-–—]\h+/u', $line, 2);
                $row['recipient'] = trim($parts[0]);
                $row['participation_role'] = isset($parts[1]) ? trim($parts[1]) : ($data['participation_role'] ?? null);
                if (mb_strlen($row['recipient']) > 160 || mb_strlen($row['participation_role'] ?? '') > 100) {
                    throw ValidationException::withMessages(['recipients' => 'الاسم أو صفة المشاركة طويلة جدًا في السطر '.($index + 1).'.']);
                }
            }
            $rows[] = $row;
        }

        return $this->saveBatch($request, $details, $rows, $data);
    }

    /** Merit certificates for the places of one race, each winner with their own country; any place may be left out. */
    private function issuePodium(Request $request, object $event): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in($event->certificate_types)],
            'discipline' => 'required|string|max:120',
            'winners' => 'required|array|list|min:1|max:10',
            'winners.*.recipient' => 'required|string|max:160',
            'winners.*.country' => 'required|regex:/^[A-Z]{2}$/D',
            'winners.*.placement' => 'required|string|max:80',
        ] + $this->issueDefaultsRules(), [
            'winners.*.country.required' => 'اختر بلد كل فائز.',
        ]);
        $rows = array_map(fn (array $winner): array => [
            'type' => 'merit',
            'discipline' => $data['discipline'],
            'recipient' => $winner['recipient'],
            'country' => $winner['country'],
            'placement' => $winner['placement'],
        ], $data['winners']);

        return $this->saveBatch($request, $event, $rows, $data);
    }

    public function template(int $event, string $type): StreamedResponse
    {
        abort_unless(in_array($type, $this->event($event)->certificate_types, true), 404);

        return response()->streamDownload(function () use ($type): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues($this->headers($type)));
            $writer->close();
        }, 'certificate-template-'.$type.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function import(Request $request, int $event): JsonResponse
    {
        $details = $this->event($event);
        $data = $request->validate([
            'type' => ['required', Rule::in($details->certificate_types)],
            'workbook' => 'required|file|mimes:xlsx|max:5120',
        ] + $this->issueDefaultsRules());
        $type = $data['type'];
        $reader = new Reader;
        $rows = [];

        try {
            $reader->open($data['workbook']->getPathname());
            foreach ($reader->getSheetIterator() as $sheet) {
                $header = null;
                foreach ($sheet->getRowIterator() as $line => $row) {
                    $values = array_map(static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '', $row->toArray());
                    if ($header === null) {
                        $header = $values;
                        if (array_slice($header, 0, count($this->headers($type))) !== $this->headers($type)) {
                            throw ValidationException::withMessages(['workbook' => 'استخدم نموذج Excel الخاص بنوع الشهادة المحدد.']);
                        }

                        continue;
                    }
                    if (count($rows) >= 500) {
                        throw ValidationException::withMessages(['workbook' => 'الحد الأقصى 500 شهادة لكل ملف Excel.']);
                    }
                    $validator = validator([
                        'recipient' => $values[0] ?? '',
                        'country' => strtoupper($values[1] ?? ''),
                        'participation_role' => $type !== 'merit' ? ($values[2] ?? null) : null,
                        'discipline' => $type === 'merit' ? ($values[2] ?? '') : null,
                        'placement' => $type === 'merit' ? ($values[3] ?? '') : null,
                    ], [
                        'recipient' => 'required|string|max:160',
                        'country' => 'required|regex:/^[A-Z]{2}$/D',
                        'participation_role' => 'nullable|string|max:100',
                        'discipline' => $type === 'merit' ? 'required|string|max:120' : 'nullable',
                        'placement' => $type === 'merit' ? 'required|string|max:80' : 'nullable',
                    ]);
                    if ($validator->fails()) {
                        throw ValidationException::withMessages(['workbook' => 'راجع بيانات الشهادة في صف Excel رقم '.$line.'.']);
                    }
                    $rows[] = $validator->validated() + ['type' => $type];
                }

                break;
            }
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable) {
            throw ValidationException::withMessages(['workbook' => 'تعذّرت قراءة ملف Excel. احفظ النموذج بصيغة XLSX وحاول مجددًا.']);
        } finally {
            $reader->close();
            unset($sheet, $reader);
            // OpenSpout row iterators retain XML callbacks when validation stops the read early.
            gc_collect_cycles();
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['workbook' => 'أضف اسمًا واحدًا على الأقل إلى النموذج.']);
        }

        return $this->saveBatch($request, $details, $rows, $data);
    }

    public function download(CertificatePdf $pdf, int $event, int $certificate): Response
    {
        $details = $this->event($event);
        $item = $this->certificates($event)->whereNull('revoked_at')->where('id', $certificate)->first();
        abort_unless($item, 404);

        return response($pdf->render($details, $item), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, CertificatePdf::fileCode($item).'.pdf'),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function batch(Request $request, CertificatePdf $pdf, int $event): BinaryFileResponse
    {
        $details = $this->event($event);
        $filters = $request->validate([
            'country' => 'nullable|regex:/^[A-Z]{2}$/D',
            'type' => ['nullable', Rule::in(self::TYPES)],
            'batch_id' => 'nullable|uuid',
        ]);
        $query = $this->certificates($event)->whereNull('revoked_at');
        foreach (array_filter($filters) as $column => $value) {
            $query->where($column, $value);
        }
        abort_unless($query->exists(), 404);
        $path = tempnam(sys_get_temp_dir(), 'midmar-cert-');
        abort_if($path === false, 500);
        $zip = new ZipArchive;

        // Each certificate is drawn over a full-page image, so a large event takes longer than the default limit.
        set_time_limit(300);
        $opened = false;
        try {
            abort_unless($zip->open($path, ZipArchive::OVERWRITE) === true, 500);
            $opened = true;
            foreach ($query->lazyById() as $item) {
                $name = CertificatePdf::fileCode($item).'.pdf';
                abort_unless($zip->addFromString($name, $pdf->render($details, $item)), 500);
            }
            $closed = $zip->close();
            $opened = false;
            abort_unless($closed, 500);
        } catch (Throwable $error) {
            if ($opened) {
                $zip->close();
            }
            if (is_file($path)) {
                unlink($path);
            }

            throw $error;
        }

        return response()->download($path, $this->safeName($details->name, 'zip'), ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
    }

    public function revoke(Request $request, int $event, int $certificate): Response
    {
        $this->changeCertificate($request, $event, $certificate, 'revoked',
            fn (Builder $query): int => $query->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]));

        return response()->noContent();
    }

    public function reactivate(Request $request, int $event, int $certificate): Response
    {
        $this->changeCertificate($request, $event, $certificate, 'reactivated',
            fn (Builder $query): int => $query->whereNotNull('revoked_at')->update(['revoked_at' => null, 'updated_at' => now()]));

        return response()->noContent();
    }

    public function destroy(Request $request, int $event, int $certificate): Response
    {
        $this->changeCertificate($request, $event, $certificate, 'deleted',
            fn (Builder $query): int => $query->update(['deleted_at' => now(), 'updated_at' => now()]));

        return response()->noContent();
    }

    public function verify(string $code): Response
    {
        $certificate = DB::table('certificates')->whereNull('deleted_at')->where('verification_code', $code)->first();
        $event = $certificate ? $this->event($certificate->certificate_event_id) : null;

        return response()->view('certificate-verification', compact('certificate', 'event'), $certificate ? 200 : 404, [
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function event(int $id): object
    {
        $event = DB::table('certificate_events')->find($id);
        abort_unless($event, 404);

        return $this->decodeEvent($event);
    }

    private function decodeEvent(object $event): object
    {
        $event->certificate_types = json_decode($event->certificate_types, true, flags: JSON_THROW_ON_ERROR);

        return $event;
    }

    private function issueDefaultsRules(): array
    {
        return [
            'issue_location' => 'nullable|string|max:120',
            'issue_date' => 'nullable|date_format:Y-m-d',
        ];
    }

    private function saveBatch(Request $request, object $event, array $rows, array $options): JsonResponse
    {
        $batch = (string) Str::uuid();
        $now = now();
        $issueDetails = [
            'issue_location' => $options['issue_location'] ?? $event->issue_location,
            'issue_date' => $options['issue_date'] ?? $event->issue_date ?? $now->copy()->timezone(config('archive.timezone'))->toDateString(),
        ];
        DB::transaction(function () use ($request, $event, $rows, $batch, $now, $issueDetails): void {
            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('certificates')->insert(array_map(fn (array $row): array => $issueDetails + [
                    'participation_role' => ($row['participation_role'] ?? '') ?: CertificatePdf::defaultRole($row['type']),
                ] + $row + [
                    'certificate_event_id' => $event->id,
                    'batch_id' => $batch,
                    'created_by' => $request->user()->id,
                    'verification_code' => bin2hex(random_bytes(16)),
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }
            $this->logActivity($request, $event->id, 'batch_issued', [
                'batch_id' => $batch, 'type' => $rows[0]['type'], 'count' => count($rows),
            ]);
        });

        return response()->json(['count' => count($rows), 'batch_id' => $batch], 201);
    }

    /**
     * Applies one change to a certificate of the event and records who made it.
     *
     * @param  Closure(Builder): int  $change  Returns how many rows changed; none means the certificate was not in a state to change.
     */
    private function changeCertificate(Request $request, int $event, int $certificate, string $action, Closure $change): void
    {
        DB::transaction(function () use ($request, $event, $certificate, $action, $change): void {
            $item = $this->certificates($event)->where('id', $certificate)->lockForUpdate()->first(['recipient', 'country', 'type']);
            abort_unless($item && $change($this->certificates($event)->where('id', $certificate)), 404);
            $this->logActivity($request, $event, $action, (array) $item, $certificate);
        });
    }

    /** @param  array<string, mixed>  $details */
    private function logActivity(Request $request, int $event, string $action, array $details = [], ?int $certificate = null): void
    {
        DB::table('certificate_activities')->insert([
            'certificate_event_id' => $event,
            'certificate_id' => $certificate,
            'actor_id' => $request->user()->id,
            'action' => $action,
            'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** A download name made of the given text, without characters that file systems refuse. */
    private function safeName(string $text, string $extension): string
    {
        $name = preg_replace(['~[\\\\/:*?"<>|\x00-\x1F]+~u', '~\s+~u'], ' ', $text);

        return trim(mb_substr(trim($name), 0, 150)).'.'.$extension;
    }

    private function headers(string $type): array
    {
        return match ($type) {
            'merit' => ['الاسم', 'رمز البلد', 'السباق', 'المركز'],
            default => ['الاسم', 'رمز البلد', 'الصفة'],
        };
    }

    private function certificates(int $event): Builder
    {
        return DB::table('certificates')->where('certificate_event_id', $event)->whereNull('deleted_at');
    }
}
