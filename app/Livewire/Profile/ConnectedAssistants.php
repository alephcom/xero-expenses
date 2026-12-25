<?php

namespace App\Livewire\Profile;

use App\Models\User;
use App\Support\AssistantConnectionLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Livewire\Component;

/**
 * AI assistants the user has connected through OAuth, and a way to disconnect them.
 */
class ConnectedAssistants extends Component
{
    public function render(): View
    {
        return view('livewire.profile.connected-assistants', [
            'connections' => $this->activeTokens()
                ->groupBy('client_id')
                ->map(fn (Collection $tokens): array => [
                    'client' => $tokens->first()->client,
                    'last_renewed_at' => $tokens->max('created_at'),
                ])
                ->sortByDesc('last_renewed_at'),
        ]);
    }

    public function disconnect(string $clientId): void
    {
        /** @var User $user */
        $user = auth()->user();

        AssistantConnectionLock::hold([$clientId], function () use ($user, $clientId): void {
            $tokenIds = $user->tokens()->where('client_id', $clientId)->pluck('id');

            Passport::refreshToken()->newQuery()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
            Passport::token()->newQuery()->whereKey($tokenIds)->update(['revoked' => true]);
            // A code approved just before this could still be exchanged for new tokens.
            Passport::authCode()->newQuery()->where('user_id', $user->id)->where('client_id', $clientId)->update(['revoked' => true]);
        });
    }

    /**
     * Access tokens last an hour, so a connection is live while its refresh token is.
     *
     * @return Collection<int, Token>
     */
    private function activeTokens(): Collection
    {
        /** @var User $user */
        $user = auth()->user();

        return $user->tokens()
            ->where('revoked', false)
            ->whereHas('refreshToken', fn (Builder $q) => $q->where('revoked', false)->where('expires_at', '>', now()))
            ->with('client')
            ->get();
    }
}
