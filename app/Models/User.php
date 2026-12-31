<?php

namespace App\Models;

use App\Actions\Moderation\MarkUserTrustedAction;
use App\Enums\NoticeKind;
use App\Enums\ProfileActivityVisibility;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Support\Auth\EmailCanonicalizer;
use App\Support\Locale\LocaleManager;
use App\Support\Media\AvatarUrlResolver;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * @property UserRole|null $role
 * @property UserStatus|null $status
 * @property int|null $trust_level
 * @property ProfileActivityVisibility|null $rating_activity_visibility
 * @property Carbon|null $anonymized_at
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $terms_accepted_at
 * @property Carbon|null $email_first_verified_at
 * @property string|null $email_canonical
 * @property string|null $session_generation
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $previous_visit_at
 * @property string|null $signup_ip
 * @property string|null $signup_ip_hash
 * @property string|null $signup_country
 * @property string|null $signup_city
 * @property Carbon|null $visit_started_at
 * @property string|null $visit_ip
 * @property string|null $visit_ip_hash
 * @property string|null $visit_country
 * @property string|null $scale_country Sizes and units: the country whose regional rating scales the member sees, or "auto" for the one they are in; null while they chose nothing
 * @property string|null $visit_city
 * @property string|null $timezone
 * @property bool $show_level
 * @property list<string>|null $notices_off the kinds of notices switched off in the bell (NoticeKind); see wantsNotice()
 * @property CarbonImmutable|null $activity_told_until up to which moment the evening's summary counted their votes and followers
 * @property int|null $shown_title_id
 * @property-read EngagementProfile|null $engagementProfile
 */
#[Fillable(['name', 'display_name', 'username', 'email', 'locale', 'theme_preference', 'content_mode', 'scale_country', 'notify_followed_author_posts', 'avatar_asset_id', 'bio', 'profile_website_url', 'rating_activity_visibility', 'role', 'status', 'trust_level', 'password', 'terms_accepted_at'])]
#[Hidden(['password', 'remember_token', 'session_generation', 'email_canonical', 'signup_ip', 'signup_ip_hash', 'visit_ip', 'visit_ip_hash'])]
class User extends Authenticatable implements FilamentUser, HasLocalePreference, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * What AnonymizeUserAccountAction stores into `name`, so nothing personal
     * survives in the column. Public UI shows the reader's own translation of
     * it (`ui.user.deleted`) through resolved_display_name instead.
     */
    public const TOMBSTONE_DISPLAY_NAME = 'Deleted user';

    /** Whether a Google or Facebook identity signs in to it, once asked. */
    private ?bool $signInIdentity = null;

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            if ($user->trust_level === null) {
                $user->trust_level = MarkUserTrustedAction::TRUSTED_LEVEL;
            }
        });

        // Follows the address through every write, a tombstone's included,
        // whose address is no mailbox.
        static::saving(function (User $user): void {
            if (! $user->exists || $user->isDirty('email')) {
                $user->email_canonical = EmailCanonicalizer::canonical($user->email);
            }
        });

        // The first confirmation of an address is kept for good: a change of
        // address clears email_verified_at, never this. Every way an address
        // is confirmed saves the account, so it is caught here, once.
        static::saving(function (User $user): void {
            if ($user->email_first_verified_at === null && $user->email_verified_at !== null) {
                $user->email_first_verified_at = $user->email_verified_at;
            }
        });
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
            'terms_accepted_at' => 'datetime',
            'email_first_verified_at' => 'datetime',
            'anonymized_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'previous_visit_at' => 'datetime',
            'visit_started_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'status' => UserStatus::class,
            'trust_level' => 'integer',
            'notify_followed_author_posts' => 'boolean',
            'notices_off' => 'array',
            'activity_told_until' => 'immutable_datetime',
            'rating_activity_visibility' => ProfileActivityVisibility::class,
            'show_level' => 'boolean',
        ];
    }

    // Lifecycle capability conveniences. Every method delegates to the
    // central contract on UserStatus and fails closed when status is null —
    // no lifecycle meaning may live here (docs/architecture/user-lifecycle.md).
    // Posting, commenting, voting and following also ask for a confirmed
    // address (hasConfirmedIdentity), which is not lifecycle.

    /**
     * The language this user is written to in, for anything that leaves the
     * application — mail today, anything queued tomorrow.
     *
     * Returning NULL rather than the fallback is deliberate, and is what makes
     * this safe to add. Laravel's NotificationSender treats a null preference
     * as "no preference" and renders in the CURRENT application locale, which
     * inside a web request is the language the visitor is looking at. So a
     * user who has never chosen a language keeps exactly today's behaviour,
     * while a user who has one stops depending on which browser happens to be
     * asking — which is the whole point for a password reset, where the person
     * is not logged in and the request locale is not theirs.
     *
     * A stored locale the project does not offer — uninstalled, or installed
     * but not enabled — is treated the same way as none at all. The column is
     * left as it is, so the preference comes back if the language is offered
     * again.
     */
    public function preferredLocale(): ?string
    {
        $locale = $this->locale;

        if (! is_string($locale) || $locale === '') {
            return null;
        }

        return app(LocaleManager::class)->isEnabled($locale) ? $locale : null;
    }

    public function canCreateContent(): bool
    {
        return ($this->status?->canCreateContent() ?? false) && $this->hasConfirmedIdentity();
    }

    public function canVote(): bool
    {
        return ($this->status?->canVote() ?? false) && $this->hasConfirmedIdentity();
    }

    public function canComment(): bool
    {
        return ($this->status?->canComment() ?? false) && $this->hasConfirmedIdentity();
    }

    /**
     * Whether the account has shown it is someone's: its address is
     * confirmed, or it signs in with Google or Facebook. Until then it may
     * not post, comment, vote or follow, and a week after signing up it is
     * removed with everything it did (UnconfirmedAccountsQuery). Staff and
     * Personas never need to: a Persona's address is synthetic by design.
     */
    public function hasConfirmedIdentity(): bool
    {
        return $this->isStaff()
            || $this->isPersona()
            || $this->hasVerifiedEmail()
            || $this->hasSignInIdentity();
    }

    /**
     * Whether the account may gain a Google or Facebook sign-in that does not
     * prove its own address (LinkSocialAccountAction): one whose address is
     * confirmed, staff, or one a provider made — no password, signed in
     * through that provider. Not one registered with a password whose address
     * nobody proved, whatever sign-ins it carries already: one of them may be
     * its registrant's.
     */
    public function mayConnectSignIns(): bool
    {
        return $this->isStaff()
            || $this->hasVerifiedEmail()
            || (! $this->hasPassword() && $this->hasSignInIdentity());
    }

    /**
     * Whether a confirmed address is all the account lacks to take part:
     * it is living and unsanctioned, and has not confirmed one yet.
     */
    public function needsAddressConfirmation(): bool
    {
        return ($this->status?->canCreateContent() ?? false) && ! $this->hasConfirmedIdentity();
    }

    /**
     * Whether a Google or Facebook identity signs in to the account. Asked
     * once per instance — every card of a feed asks it — and only of an
     * account whose address is not confirmed.
     */
    private function hasSignInIdentity(): bool
    {
        if ($this->relationLoaded('socialAccounts')) {
            return $this->socialAccounts->isNotEmpty();
        }

        return $this->signInIdentity ??= $this->exists && $this->socialAccounts()->exists();
    }

    public function canReport(): bool
    {
        return $this->status?->canReport() ?? false;
    }

    public function canFollow(): bool
    {
        return ($this->status?->canFollow() ?? false) && $this->hasConfirmedIdentity();
    }

    public function canBeFollowed(): bool
    {
        return $this->status?->canBeFollowed() ?? false;
    }

    public function canManageContent(): bool
    {
        return $this->status?->canManageContent() ?? false;
    }

    public function canUpdateProfile(): bool
    {
        return $this->status?->canUpdateProfile() ?? false;
    }

    public function canAuthenticate(): bool
    {
        return $this->status?->canAuthenticate() ?? false;
    }

    /**
     * Whether this account may hold a session of its own — signed in by
     * password, by Google or Facebook, or kept from before. Lifecycle says
     * whether the account is living (canAuthenticate); role says whether it
     * is anyone's to sign in to. A Persona is driven only by trusted
     * administrative actions and never signs in, whatever its status.
     *
     * canAuthenticate() stays the lifecycle answer on its own: whether an
     * account is living does not depend on who drives it.
     */
    public function canSignIn(): bool
    {
        return $this->canAuthenticate()
            && ! $this->isPersona();
    }

    /**
     * Whether the account has a password at all. An account created through
     * Google or Facebook has none until its owner sets one through the
     * emailed password link; the password flows ask for one only then.
     */
    public function hasPassword(): bool
    {
        return filled($this->getAuthPassword());
    }

    public function canAccessPrivilegedPanel(): bool
    {
        return $this->status?->canAccessPrivilegedPanel() ?? false;
    }

    /** Whether the member's bell tells them of this: every kind does until they switch it off. */
    public function wantsNotice(NoticeKind $kind): bool
    {
        // Followers are looked for by theirs, thousands at a time (NotifyFollowersAboutNewPostAction): a column of its own.
        return $kind === NoticeKind::FollowedPosts
            ? (bool) $this->notify_followed_author_posts
            : ! in_array($kind->value, $this->notices_off ?? [], true);
    }

    /** One kind of notice switched on or off, not saved yet. */
    public function chooseNotice(NoticeKind $kind, bool $wanted): static
    {
        if ($kind === NoticeKind::FollowedPosts) {
            return $this->forceFill(['notify_followed_author_posts' => $wanted]);
        }

        $off = array_values(array_diff($this->notices_off ?? [], [$kind->value]));

        return $this->forceFill(['notices_off' => ($wanted ? $off : [...$off, $kind->value]) ?: null]);
    }

    /**
     * Irreversible deleted-account tombstone (see
     * docs/architecture/user-lifecycle.md). Not a capability — a state
     * check used by the presentation boundary (accessors below), query
     * scopes and moderation guards.
     */
    public function isTombstoned(): bool
    {
        return $this->status === UserStatus::Deleted;
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeWithoutTombstoned(Builder $query): Builder
    {
        return $query->where('status', '!=', UserStatus::Deleted);
    }

    /**
     * A tombstone never receives notifications again: its inbox was purged
     * at anonymization and every channel address is scrambled/invalid.
     * Overriding the Notifiable entry point keeps this rule in one place
     * instead of at every ->notify() call site.
     *
     * @param  Notification  $instance
     */
    public function notify($instance): void
    {
        if ($this->isTombstoned()) {
            return;
        }

        app(NotificationDispatcher::class)->send($this, $instance);
    }

    public function isModerator(): bool
    {
        return $this->role === UserRole::Moderator;
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isPersona(): bool
    {
        return $this->role === UserRole::Persona;
    }

    public function isTranslator(): bool
    {
        return $this->role === UserRole::Translator;
    }

    /** Admin or Moderator, as UserRole::isStaff() defines it; no role is no staff. */
    public function isStaff(): bool
    {
        return $this->role?->isStaff() ?? false;
    }

    /**
     * A Persona has no password to reset, and its address is a synthetic
     * identifier nobody reads: the broker answers as it does for any other
     * account and nothing is sent. ResetPasswordAction refuses a Persona on
     * its own, whatever token arrives.
     */
    public function sendPasswordResetNotification(#[SensitiveParameter] $token): void
    {
        if ($this->isPersona()) {
            return;
        }

        parent::sendPasswordResetNotification($token);
    }

    /**
     * A Persona's synthetic address is never confirmed — confirming it is no
     * way to let a managed account publish — so no link is ever sent for it,
     * whether asked for or fired by Registered.
     */
    public function sendEmailVerificationNotification(): void
    {
        if ($this->isPersona()) {
            return;
        }

        parent::sendEmailVerificationNotification();
    }

    /**
     * Where mail to this account goes. A Persona's address is a technical
     * identifier on a reserved domain, so the mail channel has nowhere to
     * deliver, whatever the notification. Only mail is closed: its database
     * notifications arrive like anyone else's.
     */
    public function routeNotificationForMail(): ?string
    {
        return $this->isPersona() ? null : $this->email;
    }

    /** @return HasMany<Post, $this> */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    /** @return HasMany<Comment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /** @return HasMany<PostVote, $this> */
    public function postVotes(): HasMany
    {
        return $this->hasMany(PostVote::class);
    }

    /** @return HasMany<CommentVote, $this> */
    public function commentVotes(): HasMany
    {
        return $this->hasMany(CommentVote::class);
    }

    /**
     * The person's answers to the questions asked on posts, one for each question they answered.
     *
     * @return HasMany<RatingVote, $this>
     */
    public function ratingVotes(): HasMany
    {
        return $this->hasMany(RatingVote::class);
    }

    /**
     * The reports the person filed on others' posts, comments and accounts.
     *
     * @return HasMany<Report, $this>
     */
    public function filedReports(): HasMany
    {
        return $this->hasMany(Report::class, 'reporter_id');
    }

    /** @return HasMany<PostSave, $this> */
    public function postSaves(): HasMany
    {
        return $this->hasMany(PostSave::class);
    }

    /** @return BelongsToMany<Post, $this> */
    public function savedPostItems(): BelongsToMany
    {
        return $this->belongsToMany(Post::class, 'post_saves')->withTimestamps();
    }

    /** @return HasMany<Follow, $this> */
    public function followingRelations(): HasMany
    {
        return $this->hasMany(Follow::class, 'follower_id');
    }

    /** @return HasMany<Follow, $this> */
    public function followerRelations(): HasMany
    {
        return $this->hasMany(Follow::class, 'author_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function followingAuthors(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'follower_id', 'author_id')->withTimestamps();
    }

    /** @return BelongsToMany<User, $this> */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'author_id', 'follower_id')->withTimestamps();
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function avatarAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'avatar_asset_id');
    }

    /**
     * What Content Studio keeps about a Persona for itself — internal, never
     * public, removed by anonymization. Having one does not make an account a
     * Persona; its role does.
     *
     * @return HasOne<PersonaProfile, $this>
     */
    public function personaProfile(): HasOne
    {
        return $this->hasOne(PersonaProfile::class);
    }

    /**
     * The title the member chose to show by their nickname (docs/architecture/engagement.md, "Titles").
     *
     * @return BelongsTo<EngagementTitle, $this>
     */
    public function shownTitle(): BelongsTo
    {
        return $this->belongsTo(EngagementTitle::class, 'shown_title_id');
    }

    /**
     * The member's XP and site level (docs/architecture/engagement.md, "XP and levels"): none before their first XP.
     *
     * @return HasOne<EngagementProfile, $this>
     */
    public function engagementProfile(): HasOne
    {
        return $this->hasOne(EngagementProfile::class);
    }

    /**
     * The external sign-in identities (Google, Facebook) attached to this
     * account: at most one per provider, deleted by anonymization.
     *
     * @return HasMany<SocialAccount, $this>
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function getResolvedDisplayNameAttribute(): string
    {
        if ($this->isTombstoned()) {
            return __('ui.user.deleted');
        }

        return $this->display_name ?: ($this->name ?: $this->username);
    }

    /**
     * The username as it may be shown/linked in public UI. Tombstoned
     * accounts have no public handle: views that guard on this accessor
     * render plain "Deleted user" text with no @handle and no profile
     * link, exactly like a user without a username.
     */
    public function getPublicUsernameAttribute(): ?string
    {
        return $this->isTombstoned() ? null : $this->username;
    }

    /**
     * Temporary compatibility accessor kept only because Blade views and API
     * resources already call it in many places — removing it would ripple
     * across the presentation layer for no behavioral gain. It carries no
     * filesystem knowledge of its own: it just delegates to
     * AvatarUrlResolver, which delegates to MediaUrlResolver. New code
     * should prefer injecting AvatarUrlResolver directly.
     */
    public function getResolvedAvatarUrlAttribute(): ?string
    {
        return app(AvatarUrlResolver::class)->url($this);
    }

    /**
     * Same compatibility-accessor shape as getResolvedAvatarUrlAttribute()
     * above, for the srcset half of AvatarUrlResolver::responsive(). Reads
     * the already-loaded avatarAsset.variants relation — no query here
     * beyond what resolved_avatar_url already risks lazy-loading.
     */
    public function getResolvedAvatarSrcsetAttribute(): ?string
    {
        return app(AvatarUrlResolver::class)->responsive($this)?->srcset;
    }

    /**
     * The same srcset in AVIF, for the avatar's <source type="image/avif">:
     * null unless every size of it has its AVIF copy.
     */
    public function getResolvedAvatarAvifSrcsetAttribute(): ?string
    {
        return app(AvatarUrlResolver::class)->responsive($this)?->avifSrcset;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() !== 'admin') {
            return false;
        }

        // Two independent dimensions: lifecycle eligibility (status) AND
        // role. A banned/limited/shadowbanned admin fails closed; an active
        // regular user is lifecycle-eligible but lacks the role. A translator
        // is let in to translate, and every page but Translation Center's
        // refuses it by its own gate.
        return ($this->status?->canAccessPrivilegedPanel() ?? false)
            && ($this->isAdmin() || $this->isModerator() || $this->isTranslator());
    }
}
