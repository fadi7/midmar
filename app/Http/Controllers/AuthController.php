<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Deletion;
use App\Support\Totp;
use App\Support\UserSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /**
     * Email and password sign-in. "Remember me" keeps the browser signed in after the session ends.
     * A system admin, once two-factor is set up, gets {"two_factor": true} instead and finishes with a code.
     */
    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string', 'remember' => 'sometimes|boolean']);
        $credentials = ['email' => $data['email'], 'password' => $data['password']];
        $guard = Auth::guard('web');
        if (! $guard->validate($credentials)) {
            return response()->json(['message' => 'بيانات الدخول غير صحيحة.'], 422);
        }
        /** @var User $user */
        $user = $guard->getProvider()->retrieveByCredentials(['email' => $data['email']]);
        if ($user->is_agent) {
            return response()->json(['message' => 'حسابات الوكلاء الذكية تعمل برمز وصول فقط.'], 403);
        }
        if (! $user->active) {
            return response()->json(['message' => 'هذا الحساب موقوف. يُرجى التواصل مع مدير النظام.'], 403);
        }
        $remember = (bool) ($data['remember'] ?? false);
        if ($user->usesTwoFactor() && $user->hasTwoFactor()) {
            $request->session()->put(self::PENDING, ['id' => $user->id, 'remember' => $remember, 'until' => now()->addMinutes(5)->getTimestamp()]);

            return response()->json(['two_factor' => true]);
        }
        $guard->login($user, $remember);
        $request->session()->regenerate();

        return response()->noContent();
    }

    private const PENDING = 'login.two_factor';

    /** Second step of an admin's sign-in: the 6-digit code from Google Authenticator. */
    public function twoFactorLogin(Request $request)
    {
        $data = $request->validate(['code' => 'required|string|max:10']);
        $pending = $request->session()->get(self::PENDING);
        if ($pending === null || $pending['until'] < now()->getTimestamp()) {
            $request->session()->forget(self::PENDING);

            return response()->json(['message' => 'انتهت مهلة الدخول. أدخل البريد وكلمة المرور من جديد.'], 419);
        }

        $user = DB::transaction(function () use ($pending, $data) {
            $user = User::query()->lockForUpdate()->find($pending['id']);
            if ($user === null || ! $user->active || ! $user->hasTwoFactor()) {
                return null;
            }
            $step = Totp::verify($user->two_factor_secret, $data['code'], $user->two_factor_last_step);
            if ($step === null) {
                throw ValidationException::withMessages(['code' => 'رمز التحقق غير صحيح.']);
            }
            $user->forceFill(['two_factor_last_step' => $step])->save();

            return $user;
        });
        $request->session()->forget(self::PENDING);
        abort_if($user === null, 403, 'لا يمكن الدخول بهذا الحساب.');
        Auth::guard('web')->login($user, $pending['remember']);
        $request->session()->regenerate();

        return response()->noContent();
    }

    /** Starts Google Authenticator setup for a system admin: a new secret, kept in the session until confirmed. */
    public function twoFactorSetup(Request $request)
    {
        $user = $this->adminInBrowser($request);
        $secret = Totp::newSecret();
        $request->session()->put('two_factor.setup', $secret);
        $uri = Totp::uri($secret, $user->email, config('app.name'));
        $svg = (new \TCPDF2DBarcode($uri, 'QRCODE,M'))->getBarcodeSVGcode(5, 5, 'black');

        return ['secret' => $secret, 'qr_svg' => $svg];
    }

    public function twoFactorConfirm(Request $request)
    {
        $user = $this->adminInBrowser($request);
        $data = $request->validate(['code' => 'required|string|max:10']);
        $secret = $request->session()->get('two_factor.setup');
        $step = $secret === null ? null : Totp::verify($secret, $data['code']);
        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'رمز التحقق غير صحيح. تأكد من وقت الجهاز وأعد المحاولة.']);
        }
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step])->save();
        $request->session()->forget('two_factor.setup');
        // Other browsers signed in with the password alone must now sign in with a code too.
        UserSessions::endAll($user->id, $request->session()->getId());

        return response()->noContent();
    }

    private function adminInBrowser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->usesTwoFactor() && ! $user->currentAccessToken() instanceof PersonalAccessToken, 403);
        abort_if($user->hasTwoFactor(), 409, 'المصادقة الثنائية مفعلة. لإعادة ضبطها شغل أمر archive:reset-two-factor على الخادم.');

        return $user;
    }

    public function logout(Request $request)
    {
        // With an API token, "logout" revokes that token.
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();

            return response()->noContent();
        }
        Auth::guard('web')->logout();
        Auth::forgetGuards();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /** The signed-in user, their roles and what the interface may offer them. */
    public function me(Request $request)
    {
        $user = $request->user();
        $token = $user->currentAccessToken();
        $viaToken = $token instanceof PersonalAccessToken;

        return $user->toApi() + [
            'auth' => $viaToken ? 'token' : 'session',
            'token' => $viaToken ? [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'expires_at' => $token->expires_at?->toIso8601String(),
            ] : null,
            // Effective permissions: roles narrowed by the token's abilities.
            'abilities' => [
                'read' => $user->canRead(),
                'write' => $user->canWrite(),
                'approve' => $user->canApprove(),
                'delete' => Gate::forUser($user)->allows('delete'),
                'manage_signers' => $user->canApprove(),
                'manage_tokens' => Gate::forUser($user)->allows('manage-tokens'),
                'manage_users' => $user->isAdmin(),
                'renumber' => Gate::forUser($user)->allows('renumber'),
                'delete_record_history' => $user->can('delete-record-history'),
                'edit_record_content' => $user->can('edit-record-content'),
                'delete_any' => $user->canDeleteAnything(),
            ],
            'needs_two_factor_setup' => $user->usesTwoFactor() && ! $viaToken && ! $user->hasTwoFactor(),
            'agent_delete_window_minutes' => $user->is_agent ? Deletion::windowMinutes() : null,
        ];
    }
}
