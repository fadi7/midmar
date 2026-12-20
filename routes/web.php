<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BoardDecisionController;
use App\Http\Controllers\BoardDecisionResourcesController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\DeadlineController;
use App\Http\Controllers\ExecutiveBoardMemberController;
use App\Http\Controllers\IncomingController;
use App\Http\Controllers\NoteController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationTagController;
use App\Http\Controllers\OutgoingController;
use App\Http\Controllers\RecordController;
use App\Http\Controllers\RecordTagController;
use App\Http\Controllers\ReplyLinkController;
use App\Http\Controllers\SignerController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\SystemSettingsController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserTokenController;
use App\Http\Controllers\VerificationController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'archive')->name('login');

Route::view('/{section}', 'archive')->where('section', 'organizations|signers|deadlines|users|tokens|alerts|stats|system-settings|certificates|decisions');
Route::view('/decisions/{decision}', 'archive')->where('decision', '[0-9]+|new');
Route::view('/decisions/{decision}/edit', 'archive')->whereNumber('decision');
Route::view('/certificates/{event}/{certificate?}', 'archive')->whereNumber(['event', 'certificate']);
Route::view('/records/{screen}', 'archive')->where('screen', 'incoming|outgoing|circular|[0-9]+');
Route::view('/records/{type}/new', 'archive')->where('type', 'incoming|outgoing|circular');
Route::view('/records/{type}/{record}', 'archive')->where('type', 'incoming|outgoing|circular')->whereNumber('record');
Route::view('/records/{type}/{record}/edit', 'archive')->where('type', 'outgoing|circular')->whereNumber('record');
Route::view('/records/{record}/edit', 'archive')->whereNumber('record');

Route::post('/api/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/api/login/two-factor', [AuthController::class, 'twoFactorLogin'])->middleware('throttle:5,1');

// Every API route accepts the browser session or an `Authorization: Bearer <token>` header (Sanctum).
// Writes need a role and, for tokens, the matching ability (see AppServiceProvider).
Route::middleware(['auth:sanctum', 'active', 'throttle:api-token', 'can:read'])->prefix('api')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/two-factor/setup', [AuthController::class, 'twoFactorSetup']);
    Route::post('/two-factor/confirm', [AuthController::class, 'twoFactorConfirm'])->middleware('throttle:10,1');

    Route::get('/certificate-events', [CertificateController::class, 'index']);
    Route::get('/certificates/lookup', [CertificateController::class, 'lookup']);
    Route::get('/board-members', [ExecutiveBoardMemberController::class, 'index']);
    Route::get('/board-decisions', [BoardDecisionController::class, 'index']);
    Route::get('/board-decisions/{decision}', [BoardDecisionController::class, 'show'])->whereNumber('decision');
    Route::prefix('/board-decisions/{decision}')->whereNumber('decision')->group(function () {
        Route::get('/resources', [BoardDecisionResourcesController::class, 'show']);
        Route::get('/attachments/{attachment}', [BoardDecisionResourcesController::class, 'attachment'])->whereNumber('attachment');
        Route::middleware('can:write')->group(function () {
            Route::post('/attachments', [BoardDecisionResourcesController::class, 'storeAttachment']);
            Route::post('/notes', [BoardDecisionResourcesController::class, 'storeNote']);
            Route::put('/tags', [BoardDecisionResourcesController::class, 'syncTags']);
        });
    });
    Route::get('/board-decisions/{decision}/pdf', [BoardDecisionController::class, 'pdf'])->whereNumber('decision');
    Route::get('/board-decisions/{decision}/ballot', [BoardDecisionController::class, 'ballot'])->whereNumber('decision');
    Route::post('/board-decisions', [BoardDecisionController::class, 'store'])->middleware('can:write');
    Route::put('/board-decisions/{decision}', [BoardDecisionController::class, 'update'])->whereNumber('decision')->middleware('can:write');
    Route::post('/board-decisions/{decision}/approve', [BoardDecisionController::class, 'approve'])->whereNumber('decision')->middleware('can:approve');
    Route::delete('/board-decisions/{decision}', [BoardDecisionController::class, 'destroy'])->whereNumber('decision')->middleware('can:manage-users');
    Route::post('/board-decisions/{decision}/issue', [BoardDecisionController::class, 'issue'])->whereNumber('decision')->middleware('can:approve');
    Route::put('/board-decisions/{decision}/votes/{member}', [BoardDecisionController::class, 'vote'])->whereNumber(['decision', 'member'])->middleware('can:approve');
    Route::post('/certificate-events', [CertificateController::class, 'storeEvent'])->middleware('can:write');
    Route::prefix('/certificate-events/{event}')->whereNumber('event')->group(function () {
        Route::get('/', [CertificateController::class, 'show']);
        Route::patch('/', [CertificateController::class, 'updateDefaults'])->middleware('can:write');
        Route::post('/certificates', [CertificateController::class, 'issue'])->middleware('can:approve');
        Route::get('/templates/{type}', [CertificateController::class, 'template'])->whereIn('type', ['participation', 'merit', 'follow_up'])->middleware('can:approve');
        Route::post('/import', [CertificateController::class, 'import'])->middleware('can:approve');
        Route::get('/download', [CertificateController::class, 'batch'])->middleware('throttle:10,1');
        Route::get('/certificates/{certificate}/pdf', [CertificateController::class, 'download'])->whereNumber('certificate');
        Route::post('/certificates/{certificate}/reactivate', [CertificateController::class, 'reactivate'])->whereNumber('certificate')->middleware('can:manage-users');
        Route::delete('/certificates/{certificate}/remove', [CertificateController::class, 'destroy'])->whereNumber('certificate')->middleware('can:manage-users');
        Route::delete('/certificates/{certificate}', [CertificateController::class, 'revoke'])->whereNumber('certificate')->middleware('can:manage-users');
    });

    // Reading.
    Route::get('/records', [RecordController::class, 'index']);
    Route::get('/records/years', [RecordController::class, 'years']);
    Route::get('/records/activity', [RecordController::class, 'activity']);
    Route::get('/records/export', [RecordController::class, 'export']);
    Route::patch('/records/{id}/content', [RecordController::class, 'updateContent'])
        ->whereNumber('id')->middleware('can:edit-record-content');
    Route::get('/records/{id}', [RecordController::class, 'show'])->whereNumber('id');
    Route::post('/records/{id}/attachments', [AttachmentController::class, 'store'])->whereNumber('id');
    Route::post('/records/outgoing/{id}/replace-pdf', [OutgoingController::class, 'replacePdf'])
        ->whereNumber('id')->middleware('can:edit-record-content');
    Route::get('/records/{id}/attachments/{attachmentId}', [AttachmentController::class, 'show'])->whereNumber(['id', 'attachmentId']);
    Route::get('/records/{documentType}/{id}/pdf', [OutgoingController::class, 'pdf'])
        ->where(['documentType' => 'outgoing|circular', 'id' => '[0-9]+']);
    Route::get('/records/{id}/versions/{version}', [OutgoingController::class, 'version'])->whereNumber(['id', 'version']);
    Route::get('/deadlines', [DeadlineController::class, 'index']);
    Route::get('/alerts', [DeadlineController::class, 'alerts']);
    Route::get('/stats', StatsController::class);
    Route::get('/organizations', [OrganizationController::class, 'index']);
    Route::get('/organizations/{id}/logo', [OrganizationController::class, 'showLogo'])->whereNumber('id');
    Route::get('/organization-tags', [OrganizationTagController::class, 'index']);
    Route::get('/record-tags', [RecordTagController::class, 'index']);
    Route::get('/outgoing/signers', [SignerController::class, 'index']);
    Route::get('/signers', [SignerController::class, 'all']);

    // Data entry: clerk, approver, admin.
    Route::middleware('can:write')->group(function () {
        Route::post('/records/incoming', [IncomingController::class, 'store']);
        Route::prefix('/records/{documentType}')->where(['documentType' => 'outgoing|circular'])->group(function () {
            Route::post('/', [OutgoingController::class, 'store']);
            Route::prefix('/{id}')->where(['id' => '[0-9]+'])->group(function () {
                Route::put('/', [OutgoingController::class, 'update']);
                Route::post('/original-pdf', [OutgoingController::class, 'attachOriginal']);
                Route::post('/submit', [OutgoingController::class, 'submit']);
            });
        });
        Route::patch('/records/{id}/status', [RecordController::class, 'updateStatus'])->whereNumber('id');
        Route::patch('/records/{id}/circular-recipients/{organizationId}', [RecordController::class, 'updateCircularRecipient'])
            ->whereNumber(['id', 'organizationId']);
        Route::put('/records/{id}/tags', [RecordController::class, 'syncTags'])->whereNumber('id');
        Route::post('/records/{id}/reply-links', [ReplyLinkController::class, 'store'])->whereNumber('id');
        Route::delete('/records/{id}/reply-links/{otherId}', [ReplyLinkController::class, 'destroy'])->whereNumber(['id', 'otherId']);
        Route::post('/records/{id}/deadline-extensions', [DeadlineController::class, 'extend'])->whereNumber('id');
        Route::post('/records/{id}/deadline/close', [DeadlineController::class, 'close'])->whereNumber('id');
        Route::post('/records/{id}/notes', [NoteController::class, 'store'])->whereNumber('id');
        Route::post('/record-tags', [RecordTagController::class, 'store']);

        Route::post('/organizations', [OrganizationController::class, 'store']);
        Route::patch('/organizations/{id}', [OrganizationController::class, 'update'])->whereNumber('id');
        Route::post('/organizations/{id}/logo', [OrganizationController::class, 'storeLogo'])->whereNumber('id');
        Route::delete('/organizations/{id}/logo', [OrganizationController::class, 'destroyLogo'])->whereNumber('id');
        Route::post('/organization-tags', [OrganizationTagController::class, 'store']);
    });

    // Approval and issuance: approver, admin.
    Route::middleware('can:approve')->prefix('/records/{documentType}/{id}')
        ->where(['documentType' => 'outgoing|circular', 'id' => '[0-9]+'])->group(function () {
            Route::post('/issue', [OutgoingController::class, 'issue']);
            Route::post('/return', [OutgoingController::class, 'returnToDraft']);
            Route::post('/renumber', [OutgoingController::class, 'renumber'])->middleware('can:renumber');
        });

    // Permanent deletion of anything not approved or issued: clerk, approver, admin; agents only their own entries within the time window.
    Route::middleware('can:delete')->group(function () {
        Route::delete('/records/{id}/versions/{version}', [OutgoingController::class, 'destroyVersion'])->whereNumber(['id', 'version']);
        Route::delete('/records/{id}', [RecordController::class, 'destroy'])->whereNumber('id');
        Route::delete('/records/{id}/attachments/{attachmentId}', [AttachmentController::class, 'destroy'])->whereNumber(['id', 'attachmentId']);
        Route::delete('/records/{id}/notes/{noteId}', [NoteController::class, 'destroy'])->whereNumber(['id', 'noteId'])->middleware('can:delete-record-history');
        Route::delete('/records/{id}/events/{eventId}', [NoteController::class, 'destroyEvent'])->whereNumber(['id', 'eventId'])->middleware('can:delete-record-history');
    });

    // Signers: approver, admin.
    Route::middleware('can:manage-signers')->group(function () {
        Route::post('/outgoing/signers', [SignerController::class, 'store']);
        Route::post('/signers', [SignerController::class, 'store']);
        Route::patch('/signers/{id}', [SignerController::class, 'update'])->whereNumber('id');
        Route::get('/signers/{id}/signature', [SignerController::class, 'showSignature'])->whereNumber('id');
        Route::post('/signers/{id}/signature', [SignerController::class, 'storeSignature'])->whereNumber('id');
        Route::delete('/signers/{id}/signature', [SignerController::class, 'destroySignature'])->whereNumber('id');
    });

    // API tokens: admins for anyone, approvers for non-admin agent accounts.
    Route::get('/token-accounts', [UserTokenController::class, 'accounts'])->middleware('can:manage-tokens');
    Route::middleware('can:manage-tokens')->prefix('/users/{userId}/tokens')->whereNumber('userId')->group(function () {
        Route::get('/', [UserTokenController::class, 'index']);
        Route::post('/', [UserTokenController::class, 'store']);
        Route::delete('/{tokenId}', [UserTokenController::class, 'destroy'])->whereNumber('tokenId');
    });

    // Accounts: admin.
    Route::middleware('can:manage-users')->group(function () {
        Route::post('/board-members', [ExecutiveBoardMemberController::class, 'store']);
        Route::patch('/board-members/{member}', [ExecutiveBoardMemberController::class, 'update'])->whereNumber('member');
        Route::get('/system-settings', [SystemSettingsController::class, 'show']);
        Route::patch('/system-settings', [SystemSettingsController::class, 'update']);
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::patch('/users/{id}', [UserController::class, 'update'])->whereNumber('id');
        Route::get('/users/{id}/sessions', [UserController::class, 'sessions'])->whereNumber('id');
        Route::delete('/users/{id}/sessions', [UserController::class, 'endAllSessions'])->whereNumber('id');
        Route::delete('/users/{id}/sessions/{sessionId}', [UserController::class, 'endSession'])
            ->whereNumber('id')->where('sessionId', '[0-9a-f]{16}');
    });
});

Route::get('/verify/document/{token}', VerificationController::class)
    ->where('token', '[0-9a-f]{64}')->middleware('throttle:60,1');

Route::get('/v/{token}', VerificationController::class)
    ->where('token', '[A-Za-z0-9_-]{12}|[A-Za-z0-9_-]{43}')->middleware('throttle:60,1')->name('document.verify');

Route::get('/c/{code}', [CertificateController::class, 'verify'])->where('code', '[a-f0-9]{32}')->middleware('throttle:60,1')->name('certificates.verify');
