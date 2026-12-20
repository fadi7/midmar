<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\UserSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Employee and AI agent accounts and their roles (admin only). */
class UserController extends Controller
{
    public function index()
    {
        return User::query()->orderBy('is_agent')->orderBy('name')->get()->map(fn (User $user) => $user->toApi());
    }

    public function store(Request $request)
    {
        $agent = $request->boolean('is_agent');
        $data = $request->validate($this->rules(null, $agent));
        $user = DB::transaction(function () use ($data, $agent) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                // Agents never sign in with a password: they get a random one nobody knows.
                'password' => $agent ? Str::random(64) : $data['password'],
                'active' => $data['active'] ?? true,
                'is_agent' => $agent,
            ]);
            $user->syncRoles($data['roles']);

            return $user;
        });

        return response()->json($user->fresh()->toApi(), 201);
    }

    public function update(Request $request, string $id)
    {
        $user = User::query()->findOrFail($id);
        $data = $request->validate($this->rules($user, $user->is_agent));

        DB::transaction(function () use ($request, $user, $data) {
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            $user->fill(array_filter(
                array_intersect_key($data, array_flip(['name', 'email', 'password', 'active'])),
                fn ($value) => $value !== null,
            ));
            if ($user->is($request->user()) && $user->isDirty('active') && ! $user->active) {
                throw ValidationException::withMessages(['active' => 'لا يمكنك إيقاف حسابك.']);
            }
            $passwordChanged = $user->isDirty('password');
            $user->save();
            if (isset($data['roles'])) {
                $user->syncRoles($data['roles']);
            }
            $this->ensureAnActiveAdminRemains();
            // A new password signs the account out everywhere, except the admin's own current browser.
            if ($passwordChanged) {
                UserSessions::endAll($user->id, $user->is($request->user()) ? $request->session()->getId() : null);
            }
        });

        return $user->fresh()->toApi();
    }

    public function sessions(Request $request, string $id)
    {
        $user = User::query()->findOrFail($id);

        return UserSessions::forUser($user->id, $request->hasSession() ? $request->session()->getId() : null);
    }

    public function endSession(string $id, string $sessionId)
    {
        $user = User::query()->findOrFail($id);
        abort_unless(UserSessions::end($user->id, $sessionId), 404);

        return response()->noContent();
    }

    /** Signs the user out of every browser except the caller's own. */
    public function endAllSessions(Request $request, string $id)
    {
        $user = User::query()->findOrFail($id);
        UserSessions::endAll($user->id, $request->hasSession() ? $request->session()->getId() : null);

        return response()->noContent();
    }

    private function rules(?User $user, bool $agent): array
    {
        $required = $user === null ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:180'],
            'email' => [$required, 'email', 'max:254', Rule::unique('users', 'email')->ignore($user?->id)],
            'password' => $agent
                ? ['prohibited']
                : [$user === null ? 'required' : 'nullable', 'string', 'min:8', 'max:72'],
            'active' => ['sometimes', 'boolean'],
            'is_agent' => ['sometimes', 'boolean'],
            'roles' => [$required, 'array', 'min:1', 'max:4'],
            'roles.*' => ['required', 'distinct', Rule::in(User::ROLES)],
        ];
    }

    private function ensureAnActiveAdminRemains(): void
    {
        $admins = DB::table('users')->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->where('user_roles.role', 'admin')->where('users.active', true)->where('users.is_agent', false)
            ->lockForUpdate()->count();
        if ($admins === 0) {
            throw ValidationException::withMessages(['roles' => 'يجب أن يبقى مدير نظام مفعل واحد على الأقل.']);
        }
    }
}
