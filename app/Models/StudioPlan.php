<?php

namespace App\Models;

use App\Enums\StudioPlanKind;
use App\Enums\StudioPlanPublicationMode;
use App\Enums\StudioPlanStatus;
use App\Support\StudioAi\StudioLanguage;
use Carbon\CarbonImmutable;
use Database\Factories\StudioPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One publication prepared in Content Studio: the photo, the post's texts and
 * taxonomy, the Persona it is to be published as, and when. A plan is not a
 * post — nothing of it is on the site until it is approved and run, and until
 * then no post exists for it at all.
 *
 * Approval (ApproveStudioPlanAction) records who approved it and when, and
 * writes the action that will publish it (`actions`); an approved plan is no
 * longer edited or deleted.
 *
 * A Draft may be as incomplete as an editor leaves it: no author, no photo,
 * no title, no category, no date. Whatever it does hold has passed the checks
 * a post's own fields pass (StudioPlanValidationRules); whether it is complete
 * enough to publish is asked when it is approved.
 *
 * A boost (StudioPlanKind::Boost) publishes no post of its own: it writes
 * comments on a post already published (`target_post_id`) — a Studio post
 * or a member's — and its date is the moment they start from. It has no
 * author, photo, texts, category, tags or answers; its photo analysis is of
 * the post's media (analysedImageAssetId()).
 *
 * Written only by the Content Studio actions (app/Actions/Studio). Only the
 * fields an editor sets are fillable; the status, the kind, the post a boost
 * targets, the creator, the photo, the approval and the lock version are the
 * server's to write.
 *
 * @property int $id
 * @property StudioPlanKind $kind
 * @property int|null $target_post_id the published post a boost comments on; none for a publication, or once that post is purged
 * @property CarbonImmutable|null $stopped_at
 * @property StudioPlanStatus $status
 * @property int|null $author_user_id
 * @property int $created_by_user_id
 * @property int|null $approved_by_user_id
 * @property CarbonImmutable|null $approved_at
 * @property int|null $image_asset_id
 * @property string|null $title
 * @property string|null $description
 * @property string|null $source_url
 * @property int|null $category_id
 * @property list<int> $tag_ids
 * @property list<int> $author_answer_option_ids
 * @property StudioPlanPublicationMode $publication_mode
 * @property CarbonImmutable|null $publish_at
 * @property string $language the language its post is written in: a site locale code, the project's default until given another
 * @property int $lock_version
 */
#[Fillable(['author_user_id', 'title', 'description', 'source_url', 'category_id', 'tag_ids', 'author_answer_option_ids', 'publication_mode', 'publish_at', 'language'])]
class StudioPlan extends Model
{
    /** @use HasFactory<StudioPlanFactory> */
    use HasFactory;

    /**
     * A new plan is an empty Draft, published as soon as it runs, at its
     * first version.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'kind' => 'publication',
        'tag_ids' => '[]',
        'author_answer_option_ids' => '[]',
        'publication_mode' => 'now',
        'lock_version' => 1,
    ];

    /** A new plan is in the project's default language until it is given another. */
    public function __construct(array $attributes = [])
    {
        $this->attributes['language'] ??= StudioLanguage::default();

        parent::__construct($attributes);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => StudioPlanStatus::class,
            'kind' => StudioPlanKind::class,
            'target_post_id' => 'integer',
            'author_user_id' => 'integer',
            'created_by_user_id' => 'integer',
            'approved_by_user_id' => 'integer',
            'approved_at' => 'immutable_datetime',
            'image_asset_id' => 'integer',
            'category_id' => 'integer',
            'tag_ids' => 'array',
            'author_answer_option_ids' => 'array',
            'publication_mode' => StudioPlanPublicationMode::class,
            'publish_at' => 'immutable_datetime',
            'stopped_at' => 'immutable_datetime',
            'lock_version' => 'integer',
        ];
    }

    /**
     * The Persona the post is to be published as. A plan keeps its author
     * through a sanction or a deletion of the account; whether that author can
     * still publish is asked when the plan is approved.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * The administrator who approved it, once it is approved.
     *
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * The photo: a post image owned by the administrator who uploaded it,
     * never by the author, so changing the author leaves it where it is.
     *
     * @return BelongsTo<MediaAsset, $this>
     */
    public function imageAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'image_asset_id');
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Its photo analysis — about the photo it has now, or about one it no
     * longer has, which is no analysis of the current photo at all
     * (StudioPlanImageAnalysis::isFor()).
     *
     * @return HasOne<StudioPlanImageAnalysis, $this>
     */
    public function imageAnalysis(): HasOne
    {
        return $this->hasOne(StudioPlanImageAnalysis::class);
    }

    /**
     * Every batch of post text suggestions it asked for — those written from
     * its photo, analysis and author's voice as they are now, and those from
     * earlier ones, kept as history (StudioPlanTextGeneration::isFor()).
     *
     * @return HasMany<StudioPlanTextGeneration, $this>
     */
    public function textGenerations(): HasMany
    {
        return $this->hasMany(StudioPlanTextGeneration::class);
    }

    /**
     * The scheduled writes approval made for it — today, the one that
     * publishes its post. Deleted with the plan.
     *
     * @return HasMany<StudioAction, $this>
     */
    public function actions(): HasMany
    {
        return $this->hasMany(StudioAction::class);
    }

    /**
     * The discussion it prepares for its post — comments on it and replies to
     * them — in the order they are listed: each level by its place, then by
     * id. Drafts only, until it is approved; deleted with the plan.
     *
     * @return HasMany<StudioDiscussionNode, $this>
     */
    public function discussionNodes(): HasMany
    {
        return $this->hasMany(StudioDiscussionNode::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The votes it prepares for its post, its comments and its rating
     * questions, in the order they are cast: by their moment, then their
     * place, then id. Intentions only, until it is approved; deleted with the
     * plan.
     *
     * @return HasMany<StudioPlanVote, $this>
     */
    public function votes(): HasMany
    {
        return $this->hasMany(StudioPlanVote::class)->orderBy('offset_seconds')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Every discussion generation it asked for — proposals written from its
     * post, photo, discussion and Personas as they were then, kept as history
     * whether or not one was taken into its discussion. Deleted with the plan.
     *
     * @return HasMany<StudioPlanDiscussionGeneration, $this>
     */
    public function discussionGenerations(): HasMany
    {
        return $this->hasMany(StudioPlanDiscussionGeneration::class);
    }

    /**
     * The published post a boost comments on. A purged post leaves it none;
     * a boost found so is refused by its checks or cancelled when it runs.
     *
     * @return BelongsTo<Post, $this>
     */
    public function targetPost(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'target_post_id');
    }

    public function isDraft(): bool
    {
        return $this->status === StudioPlanStatus::Draft;
    }

    /** Whether it writes comments on a post already published rather than a post of its own. */
    public function isBoost(): bool
    {
        return $this->kind === StudioPlanKind::Boost;
    }

    /**
     * Who wrote the post the plan's votes are on, and so never votes on it: a
     * publication's own author, as saved — or, for a boost, the author of the
     * post it targets, member or Persona, as that post has it now. None for a
     * publication with no author yet, or a boost whose post is purged.
     */
    public function postAuthorId(): ?int
    {
        if (! $this->isBoost()) {
            return $this->author_user_id;
        }

        $id = $this->target_post_id !== null ? Post::withTrashed()->whereKey($this->target_post_id)->value('user_id') : null;

        return $id !== null ? (int) $id : null;
    }

    /**
     * Whether a boost comments on a member's post rather than one Content
     * Studio published: its media is no running or completed publication's
     * photo. Content Studio's own media are always of verified adults who
     * agreed to their publication; a member's post is confirmed by an
     * administrator for each request, or not at all.
     */
    public function targetsMemberPost(): bool
    {
        if (! $this->isBoost()) {
            return false;
        }

        $media = $this->analysedImageAssetId();

        return $media === null || ! self::query()
            ->where('kind', StudioPlanKind::Publication)
            ->where('image_asset_id', $media)
            ->whereIn('status', [StudioPlanStatus::Running, StudioPlanStatus::Completed])
            ->exists();
    }

    /**
     * The media its analysis is of, and its discussion written from: its own
     * photo, or — for a boost — the media of the post it comments on, read
     * as that post has it now.
     */
    public function analysedImageAssetId(): ?int
    {
        if (! $this->isBoost()) {
            return $this->image_asset_id;
        }

        if ($this->target_post_id === null) {
            return null;
        }

        $id = Post::withTrashed()->whereKey($this->target_post_id)->value('image_asset_id');

        return $id !== null ? (int) $id : null;
    }
}
