<?php

namespace Tests;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use TCPDF;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** The schema defines the current_deadlines view. */
    protected bool $dropViews = true;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** Signs in a new user with the given roles (an admin by default). */
    protected function signIn(array $roles = ['admin'], array $attributes = []): User
    {
        $user = User::factory()->roles($roles)->create($attributes);
        $this->actingAs($user);

        return $user;
    }

    /** Creates an AI agent account with a token; requests then use `Authorization: Bearer`. */
    protected function agentToken(array $roles = ['clerk', 'approver'], ?array $abilities = null, ?User $agent = null): string
    {
        $agent ??= User::factory()->roles($roles)->create(['is_agent' => true]);

        return $agent->createToken('مساعد الأرشفة', $abilities ?? ['records:read', 'records:write', 'records:approve'])->plainTextToken;
    }

    /** The Sanctum guard keeps the user it resolved; start from fresh guards when switching users. */
    public function actingAs(UserContract $user, $guard = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::actingAs($user, $guard);
    }

    /** Sends the following requests with a bearer token and no session user. */
    public function withToken(string $token, string $type = 'Bearer'): static
    {
        $this->app['auth']->forgetGuards();

        return parent::withToken($token, $type);
    }

    /** Sends a draft for approval and issues it (as the signed-in user, who must be an approver or admin). */
    protected function submitAndIssue(string $type, int $id): array
    {
        $this->postJson("/api/records/$type/$id/submit")->assertOk();

        return $this->postJson("/api/records/$type/$id/issue")->assertOk()->json();
    }

    protected function pdf(string $name = 'letter.pdf', int $pages = 1): UploadedFile
    {
        $pdf = new TCPDF;
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        for ($page = 0; $page < $pages; $page++) {
            $pdf->AddPage();
            $pdf->Write(0, 'Test page '.($page + 1));
        }

        return UploadedFile::fake()->createWithContent($name, $pdf->Output('', 'S'));
    }

    protected function organization(string $name = 'الاتحاد المصري للدراجات'): int
    {
        return DB::table('organizations')->insertGetId(['name' => $name]);
    }

    protected function signer(array $overrides = []): int
    {
        return DB::table('signers')->insertGetId($overrides + ['name' => 'سعيد أحمد', 'title' => 'الأمين العام']);
    }

    protected function outgoingDraft(array $overrides = []): int
    {
        return $this->postJson('/api/records/outgoing', $overrides + [
            'subject' => 'دعوة لحضور البطولة العربية',
            'organization_id' => $this->organization(),
            'signer_id' => $this->signer(),
            'draft_document_date' => '2026-03-15',
        ])->assertCreated()->json('id');
    }

    protected function issuedOutgoing(array $overrides = []): array
    {
        $id = $this->outgoingDraft($overrides);
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();

        return $this->submitAndIssue('outgoing', $id);
    }

    protected function incoming(array $overrides = []): array
    {
        return $this->postJson('/api/records/incoming', $overrides + [
            'subject' => 'طلب استضافة بطولة',
            'received_on' => '2026-02-10',
            'received_via' => 'email',
        ])->assertCreated()->json();
    }
}
