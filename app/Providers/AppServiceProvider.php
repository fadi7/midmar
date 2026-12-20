<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    /**
     * Abilities used by the `can:` middleware on the API routes. Each needs the role and,
     * for API-token requests, the matching token ability (see User::tokenAllows):
     * read (records:read), write (clerk/approver/admin + records:write),
     * approve and manage-signers (approver/admin + records:approve), manage-users (admin + users:manage).
     */
    public function boot(): void
    {
        Gate::define('read', fn (User $user) => $user->canRead()
            ? Response::allow()
            : Response::deny('رمز الوصول لا يسمح بالاطلاع على المعاملات.'));

        Gate::define('write', fn (User $user) => $user->canWrite()
            ? Response::allow()
            : Response::deny('ليست لديك صلاحية لتعديل البيانات. حسابك للاطلاع فقط.'));

        Gate::define('approve', fn (User $user) => $user->canApprove()
            ? Response::allow()
            : Response::deny('الاعتماد والإصدار من صلاحية المعتمد فقط.'));

        Gate::define('manage-signers', fn (User $user) => $user->canApprove()
            ? Response::allow()
            : Response::deny('إدارة الموقعين من صلاحية المعتمد أو مدير النظام فقط.'));

        // Through an API token this also needs users:manage, so an agent cannot mint tokens with its own token.
        Gate::define('manage-tokens', fn (User $user) => $user->hasRole('admin', 'approver') && $user->tokenAllows('users:manage')
            ? Response::allow()
            : Response::deny('إدارة رموز الوصول من صلاحية المعتمد أو مدير النظام فقط.'));

        Gate::define('manage-users', fn (User $user) => $user->isAdmin()
            ? Response::allow()
            : Response::deny('إدارة المستخدمين من صلاحية مدير النظام فقط.'));

        Gate::define('delete-record-history', fn (User $user) => $user->isAdmin()
            ? Response::allow()
            : Response::deny('حذف الأحداث والملاحظات من صلاحية مدير النظام فقط.'));

        Gate::define('edit-record-content', fn (User $user) => $user->hasRole('admin') && $user->canWrite()
            ? Response::allow()
            : Response::deny('تعديل نسخ المعاملات المحفوظة من صلاحية مدير النظام فقط.'));

        // Choosing or changing an outgoing letter's or circular's registration number: admins only.
        Gate::define('renumber', fn (User $user) => $user->hasRole('admin') && $user->tokenAllows('records:approve')
            ? Response::allow()
            : Response::deny('تغيير رقم الصادر من صلاحية مدير النظام فقط.'));

        // Deletion rules depend on the item (see App\Support\Deletion).
        Gate::define('delete', fn (User $user) => $user->canWrite()
            ? Response::allow()
            : Response::deny('ليست لديك صلاحية الحذف. حسابك للاطلاع فقط.'));

        // API-token requests: per-token limit. Browser sessions are not limited here.
        RateLimiter::for('api-token', function (Request $request) {
            $token = $request->user()?->currentAccessToken();

            return $token instanceof PersonalAccessToken
                ? Limit::perMinute(max(1, (int) config('archive.token_rate_limit', 60)))->by('token:'.$token->getKey())
                : Limit::none();
        });
    }
}
