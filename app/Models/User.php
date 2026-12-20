<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * An archive employee or an AI agent (is_agent: token sign-in only).
 * Roles live in user_roles; permissions are the union of the roles, narrowed by the abilities
 * of the API token when the request is authenticated with one.
 */
#[Fillable(['name', 'email', 'password', 'active', 'is_agent'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret'])]
class User extends Authenticatable
{
    public const UPDATED_AT = null;

    /** admin: everything; approver: clerk rights + approve/issue; clerk: data entry; viewer: read only. */
    public const ROLES = ['admin', 'approver', 'clerk', 'viewer'];

    public const ROLE_LABELS = [
        'admin' => 'مدير النظام',
        'approver' => 'معتمد',
        'clerk' => 'مدخل بيانات',
        'viewer' => 'مشاهد',
    ];

    /** Abilities an API token may carry. users:manage is never granted by default. */
    public const TOKEN_ABILITIES = ['records:read', 'records:write', 'records:approve', 'users:manage'];

    /** @var list<string>|null */
    private ?array $loadedRoles = null;

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
            'is_agent' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /** @return list<string> */
    public function roles(): array
    {
        return $this->loadedRoles ??= DB::table('user_roles')->where('user_id', $this->getKey())
            ->pluck('role')->sortBy(fn ($role) => array_search($role, self::ROLES, true))->values()->all();
    }

    public function hasRole(string ...$roles): bool
    {
        return array_intersect($roles, $this->roles()) !== [];
    }

    /** @param  list<string>  $roles */
    public function syncRoles(array $roles): void
    {
        $roles = array_values(array_unique($roles));
        DB::transaction(function () use ($roles) {
            DB::table('user_roles')->where('user_id', $this->getKey())->delete();
            DB::table('user_roles')->insert(array_map(fn ($role) => ['user_id' => $this->getKey(), 'role' => $role], $roles));
        });
        $this->loadedRoles = null;
    }

    /** False only when the request uses an API token that lacks the ability; sessions carry every ability. */
    public function tokenAllows(string $ability): bool
    {
        $token = $this->currentAccessToken();

        return ! $token instanceof PersonalAccessToken || $token->can($ability);
    }

    public function canRead(): bool
    {
        return $this->tokenAllows('records:read');
    }

    public function canWrite(): bool
    {
        return $this->hasRole('admin', 'approver', 'clerk') && $this->tokenAllows('records:write');
    }

    public function canApprove(): bool
    {
        return $this->hasRole('admin', 'approver') && $this->tokenAllows('records:approve');
    }

    public function isAdmin(): bool
    {
        return $this->hasRole('admin') && $this->tokenAllows('users:manage');
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /** Employee admins sign in with Google Authenticator once they have set it up. */
    public function usesTwoFactor(): bool
    {
        return ! $this->is_agent && $this->hasRole('admin');
    }

    /**
     * A system admin who may hard-delete anything, files included. Needs a browser session (never an API token)
     * and confirmed two-factor sign-in.
     */
    public function canDeleteAnything(): bool
    {
        return $this->usesTwoFactor() && $this->active
            && ! $this->currentAccessToken() instanceof PersonalAccessToken && $this->hasTwoFactor();
    }

    /** The shape returned by the user APIs. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'active' => (bool) ($this->active ?? true),
            'is_agent' => (bool) ($this->is_agent ?? false),
            'roles' => $this->roles(),
            'two_factor' => $this->hasTwoFactor(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
