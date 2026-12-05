<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * A player account, or a guest. Deleting an account through the Account page soft deletes it
 * (App\Accounts\AccountDeleter::delete()): the row stays anonymised for the duels it took part in, and the global scope
 * hides it from every lookup, login included. Relations that show a duel's players (Play::user, Duel::challenger,
 * opponent, winner) include it.
 *
 * A guest (POST /api/guest) plays without signing up: no email, no password, the name ''. Its plays are unranked, it
 * reaches no account-only route (App\Http\Middleware\EnsureAccount), no other player can find it, and guests:prune
 * deletes it once it was not seen for 30 days. Signing up in the same browser turns the row into the account.
 *
 * @property string|null $email null for a guest
 * @property string|null $password null for a guest and for an account made with Google that never set one
 * @property bool $guest
 * @property Carbon|null $last_seen_at a guest's last request (App\Http\Middleware\TouchGuestActivity); null for an
 *                                     account
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    /** The name a deleted account shows; no live account may take it (AccountRules::name()). */
    public const string DELETED_NAME = 'Deleted player';

    /** Same as the column default, so a new model matches its row. */
    protected $attributes = ['guest' => false];

    /**
     * @return HasMany<Play, $this>
     */
    public function plays(): HasMany
    {
        return $this->hasMany(Play::class);
    }

    /**
     * @return HasMany<DuelInvite, $this>
     */
    public function challengesSent(): HasMany
    {
        return $this->hasMany(DuelInvite::class, 'challenger_id');
    }

    /**
     * @return HasMany<DuelInvite, $this>
     */
    public function challengesReceived(): HasMany
    {
        return $this->hasMany(DuelInvite::class, 'opponent_id');
    }

    /**
     * @return HasMany<UserIdentity, $this>
     */
    public function identities(): HasMany
    {
        return $this->hasMany(UserIdentity::class);
    }

    /**
     * An account without a password gives '' instead of null: the session guard refuses a remember cookie for a
     * user whose password is not a string, so a Google-only player would be signed out once the session ends. The
     * cookie then carries the HMAC of '' and its 60-character remember_token does the protecting. Password login
     * stays impossible: the hasher never accepts an empty hash. The column stays NULL.
     */
    public function getAuthPassword(): string
    {
        return $this->password ?? '';
    }

    /**
     * The player's notifications, newest first (replaces the Notifiable trait's relation, which uses the
     * framework's model).
     *
     * @return MorphMany<Notification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(Notification::class, 'notifiable')->latest()->orderByDesc('id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'guest' => 'boolean',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
