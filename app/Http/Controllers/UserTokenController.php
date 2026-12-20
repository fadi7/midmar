<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * API tokens (Sanctum personal access tokens) for AI agents and other API clients.
 * Admins manage any user's tokens; approvers manage tokens of non-admin agent accounts only.
 */
class UserTokenController extends Controller
{
    /** The accounts whose tokens the signed-in user may manage, with a count of their active tokens. */
    public function accounts(Request $request)
    {
        $actor = $request->user();

        return User::query()->when(! $actor->isAdmin(), fn ($query) => $query->where('is_agent', true))
            ->withCount(['tokens as active_tokens' => fn ($query) => $query->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))])
            ->orderByDesc('is_agent')->orderBy('name')->get()
            ->filter(fn (User $user) => $actor->isAdmin() || ! $user->isAdmin())
            ->map(fn (User $user) => $user->toApi() + ['active_tokens' => (int) $user->active_tokens])->values();
    }

    public function index(Request $request, string $userId)
    {
        $user = $this->target($request, $userId);

        return $user->tokens()->orderByDesc('id')->get()->map(fn (PersonalAccessToken $token) => $this->present($token));
    }

    public function store(Request $request, string $userId)
    {
        $user = $this->target($request, $userId);
        $grantable = $request->user()->isAdmin() ? User::TOKEN_ABILITIES : array_values(array_diff(User::TOKEN_ABILITIES, ['users:manage']));
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'abilities' => 'sometimes|array|min:1',
            'abilities.*' => ['required', 'distinct', Rule::in($grantable)],
            'expires_at' => 'nullable|date|after:now',
        ]);
        $abilities = $data['abilities'] ?? config('archive.default_token_abilities');
        $token = $user->createToken($data['name'], $abilities, isset($data['expires_at']) ? now()->parse($data['expires_at']) : null);

        return response()->json($this->present($token->accessToken) + ['token' => $token->plainTextToken], 201);
    }

    public function destroy(Request $request, string $userId, string $tokenId)
    {
        $user = $this->target($request, $userId);
        $deleted = $user->tokens()->where('id', $tokenId)->delete();
        abort_if($deleted === 0, 404);

        return response()->noContent();
    }

    private function target(Request $request, string $userId): User
    {
        $actor = $request->user();
        $user = User::query()->findOrFail($userId);
        abort_unless($actor->isAdmin() || ($user->is_agent && ! $user->isAdmin()), 403,
            'يدير المعتمد رموز الوكلاء الذكية فقط، وإدارة رموز بقية الحسابات من صلاحية مدير النظام.');

        return $user;
    }

    private function present(PersonalAccessToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'abilities' => $token->abilities,
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'expires_at' => $token->expires_at?->toIso8601String(),
            'created_at' => $token->created_at?->toIso8601String(),
            'expired' => $token->expires_at !== null && $token->expires_at->isPast(),
        ];
    }
}
