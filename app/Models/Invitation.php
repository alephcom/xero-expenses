<?php

namespace App\Models;

use App\Enums\OrganisationMembershipSource;
use App\Enums\OrganisationRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Invitation extends Model
{
    protected $fillable = [
        'email',
        'organisation_id',
        'role',
        'token_hash',
        'invited_by',
        'expires_at',
        'accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    public static function hashToken(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    /**
     * @return array{invitation: Invitation, plain_token: string}
     */
    public static function createWithPlainToken(array $attributes): array
    {
        $plain = Str::random(48);

        $invitation = static::query()->create([
            ...$attributes,
            'token_hash' => static::hashToken($plain),
        ]);

        return ['invitation' => $invitation, 'plain_token' => $plain];
    }

    /**
     * Replace any open invitation for this email and organisation with a fresh 7-day one.
     * Without an organisation, it invites a new customer to connect their own.
     *
     * @return string the plain token to put in the invitation email
     */
    public static function issue(?Organisation $organisation, string $email, string $role, User $invitedBy): string
    {
        static::query()
            ->where('organisation_id', $organisation?->id)
            ->whereRaw('LOWER(email) = ?', [strtolower($email)])
            ->whereNull('accepted_at')
            ->delete();

        return static::createWithPlainToken([
            'email' => $email,
            'organisation_id' => $organisation?->id,
            'role' => $role,
            'invited_by' => $invitedBy->id,
            'expires_at' => now()->addDays(7),
        ])['plain_token'];
    }

    public static function findValidByPlainToken(string $plainToken): ?static
    {
        $hash = static::hashToken($plainToken);

        return static::query()
            ->where('token_hash', $hash)
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * Add the user to the organisation with the invited role. An invitation is an explicit admin decision,
     * so it lifts any earlier removal and takes the membership out of automatic Xero SSO management.
     */
    public function acceptFor(User $user): void
    {
        if ($this->organisation_id === null) {
            DB::transaction(function () use ($user): void {
                $user->forceFill(['awaiting_own_organisation' => true])->save();
                $this->forceFill(['accepted_at' => now()])->save();
            });

            return;
        }

        $role = OrganisationRole::tryFrom($this->role) ?? OrganisationRole::Reviewer;

        OrganisationAccessExclusion::withMembershipLock($this->organisation_id, $user->id, function () use ($user, $role): void {
            DB::transaction(function () use ($user, $role): void {
                $this->organisation->users()->syncWithoutDetaching([
                    $user->id => ['role' => $role->value, 'source' => OrganisationMembershipSource::Invitation->value],
                ]);
                OrganisationAccessExclusion::query()
                    ->where('organisation_id', $this->organisation_id)
                    ->where('user_id', $user->id)
                    ->delete();
                $this->forceFill(['accepted_at' => now()])->save();
            });
        });
    }

    public function isValid(): bool
    {
        return $this->accepted_at === null && $this->expires_at->isFuture();
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('accepted_at')->where('expires_at', '>', now());
    }

    public function scopeExpiredUnaccepted(Builder $query): Builder
    {
        return $query->whereNull('accepted_at')->where('expires_at', '<=', now());
    }

    public function scopeAccepted(Builder $query): Builder
    {
        return $query->whereNotNull('accepted_at');
    }

    /**
     * @return 'accepted'|'expired'|'pending'
     */
    public function statusForDisplay(): string
    {
        if ($this->accepted_at !== null) {
            return 'accepted';
        }

        return $this->expires_at->isFuture() ? 'pending' : 'expired';
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function regenerateTokenForResend(User $actor): string
    {
        if ($this->accepted_at !== null) {
            throw new \InvalidArgumentException('Cannot resend an accepted invitation.');
        }

        $plain = Str::random(48);
        $this->forceFill([
            'token_hash' => static::hashToken($plain),
            'expires_at' => now()->addDays(7),
            'invited_by' => $actor->id,
        ])->save();

        return $plain;
    }
}
