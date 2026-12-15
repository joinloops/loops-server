<?php

namespace App\Models;

use App\Concerns\HasSnowflakePrimary;
use App\Concerns\HasSyncHashtagsFromCaption;
use App\Concerns\HasSyncMentionsFromCaption;
use App\Observers\VideoObserver;
use App\Services\HashidService;
use App\Services\VideoService;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

#[ObservedBy([VideoObserver::class])]
/**
 * @property int $id
 * @property string|null $profile_id
 * @property string|null $vid
 * @property string|null $vid_optimized
 * @property int $status
 * @property int $visibility
 * @property int|null $duration
 * @property int|null $size_kb
 * @property string|null $caption
 * @property bool $is_local
 * @property string|null $uri
 * @property string|null $remote_media_url
 * @property string|null $remote_thumb_url
 * @property string|null $remote_hls_url
 * @property string|null $tags
 * @property int $likes
 * @property int $comments
 * @property int $shares
 * @property int $views
 * @property bool $is_sensitive
 * @property int $is_adult
 * @property int $has_audio
 * @property int $has_thumb
 * @property int $has_processed
 * @property int $is_approved
 * @property string|null $features
 * @property array<array-key, mixed>|null $media_metadata
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int $comment_state
 * @property string|null $cw_title
 * @property string|null $cw_body
 * @property string|null $sha512_hash
 * @property int $has_hls
 * @property int $can_download
 * @property int $can_duet
 * @property bool $is_duet
 * @property string|null $original_duet_id
 * @property string|null $duet_path
 * @property int $duet_layout
 * @property int $can_stitch
 * @property int $is_pinned
 * @property int|null $pinned_order
 * @property int|null $width
 * @property int|null $height
 * @property string|null $category
 * @property string|null $ap_published_at
 * @property string|null $last_fetched_at
 * @property int $fetch_failure_count
 * @property int $is_edited
 * @property string|null $alt_text
 * @property string|null $lang
 * @property bool $contains_ai
 * @property bool $contains_ad
 * @property-read \Illuminate\Database\Eloquent\Relations\BelongsToMany<Hashtag, $this, VideoHashtag, 'pivot'> $hashtags
 * @property-read int|null $hashtags_count
 * @property-read \App\Models\Profile|null $profile
 *
 * @method static Builder<static>|Video canComment()
 * @method static Builder<static>|Video newModelQuery()
 * @method static Builder<static>|Video newQuery()
 * @method static Builder<static>|Video published()
 * @method static Builder<static>|Video query()
 * @method static Builder<static>|Video whereApPublishedAt($value)
 * @method static Builder<static>|Video whereCanDownload($value)
 * @method static Builder<static>|Video whereCanDuet($value)
 * @method static Builder<static>|Video whereCanStitch($value)
 * @method static Builder<static>|Video whereCaption($value)
 * @method static Builder<static>|Video whereCategory($value)
 * @method static Builder<static>|Video whereCommentState($value)
 * @method static Builder<static>|Video whereComments($value)
 * @method static Builder<static>|Video whereCreatedAt($value)
 * @method static Builder<static>|Video whereCwBody($value)
 * @method static Builder<static>|Video whereCwTitle($value)
 * @method static Builder<static>|Video whereDuration($value)
 * @method static Builder<static>|Video whereFeatures($value)
 * @method static Builder<static>|Video whereFetchFailureCount($value)
 * @method static Builder<static>|Video whereHasAudio($value)
 * @method static Builder<static>|Video whereHasHls($value)
 * @method static Builder<static>|Video whereHasProcessed($value)
 * @method static Builder<static>|Video whereHasThumb($value)
 * @method static Builder<static>|Video whereId($value)
 * @method static Builder<static>|Video whereIsAdult($value)
 * @method static Builder<static>|Video whereIsApproved($value)
 * @method static Builder<static>|Video whereIsLocal($value)
 * @method static Builder<static>|Video whereIsPinned($value)
 * @method static Builder<static>|Video whereIsSensitive($value)
 * @method static Builder<static>|Video whereLastFetchedAt($value)
 * @method static Builder<static>|Video whereLikes($value)
 * @method static Builder<static>|Video whereMediaMetadata($value)
 * @method static Builder<static>|Video wherePinnedOrder($value)
 * @method static Builder<static>|Video whereProfileId($value)
 * @method static Builder<static>|Video whereRemoteHlsUrl($value)
 * @method static Builder<static>|Video whereRemoteMediaUrl($value)
 * @method static Builder<static>|Video whereRemoteThumbUrl($value)
 * @method static Builder<static>|Video whereSha512Hash($value)
 * @method static Builder<static>|Video whereShares($value)
 * @method static Builder<static>|Video whereSizeKb($value)
 * @method static Builder<static>|Video whereStatus($value)
 * @method static Builder<static>|Video whereTags($value)
 * @method static Builder<static>|Video whereUpdatedAt($value)
 * @method static Builder<static>|Video whereUri($value)
 * @method static Builder<static>|Video whereVid($value)
 * @method static Builder<static>|Video whereVidOptimized($value)
 * @method static Builder<static>|Video whereViews($value)
 * @method static Builder<static>|Video whereVisibility($value)
 *
 * @property array<string, mixed>|null $media_hashes
 * @property string|null $previous_ap_id
 * @property string|null $previous_ap_id_hash
 *
 * @mixin \Eloquent
 */
class Video extends Model
{
    use HasFactory, HasSnowflakePrimary, HasSyncHashtagsFromCaption, HasSyncMentionsFromCaption;

    /**
     * Status Bitmask
     * 0 = Unused
     * 1 = Pending Transcoding
     * 2 = Published
     * 3 = Reserved
     * 4 = Archived
     * 5 = Reserved
     * 6 = Admin unpublished
     * 7 = Account disabled
     * 8 = Account pending deletion
     * 9 = Pending unavailable/deleted
     **/

    /**
     * Visibility Bitmask
     * 0 = Unused
     * 1 = Public
     * 2 = Local
     * 3 = Unlisted
     * 4 = Followers only
     * 5 = Mentioned users only
     **/

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    public $guarded = [];

    public const PUBLISH_STATE_DRAFT = 0;

    public const PUBLISH_STATE_SCHEDULED = 1;

    public const PUBLISH_STATE_PUBLISHED = 2;

    public const PUBLISH_STATE_FAILED = 3;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration' => 'integer',
            'status' => 'integer',
            'profile_id' => 'string',
            'is_sensitive' => 'boolean',
            'media_metadata' => 'array',
            'is_local' => 'boolean',
            'is_edited' => 'boolean',
            'is_pinned' => 'boolean',
            'can_duet' => 'boolean',
            'can_stitch' => 'boolean',
            'can_download' => 'boolean',
            'can_comment' => 'boolean',
            'can_embed' => 'boolean',
            'bookmarks' => 'integer',
            'contains_ai' => 'boolean',
            'contains_ad' => 'boolean',
            'views' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'federated_at' => 'datetime',
            'last_fetched_at' => 'datetime',
            'audio_allow_reuse' => 'boolean',
            'has_hidden_comments' => 'boolean',
            'thumbnail_width' => 'integer',
            'thumbnail_height' => 'integer',
            'scheduled_at' => 'datetime',
            'publishing_at' => 'datetime',
            'ap_published_at' => 'datetime',
            'publish_state' => 'integer',
            'media_hashes' => 'array',
        ];
    }

    /**
     * @param  Builder<Video>  $query
     * @return Builder<Video>
     */
    protected function scopePublished(Builder $query): Builder
    {
        return $query->where('videos.status', 2);
    }

    /**
     * @param  Builder<Video>  $query
     * @return Builder<Video>
     */
    protected function scopeEmbeddable(Builder $query): Builder
    {
        return $query->where('can_embed', true);
    }

    /**
     * @param  Builder<Video>  $query
     * @return Builder<Video>
     */
    protected function scopeLocal(Builder $query): Builder
    {
        return $query->where('is_local', true);
    }

    public function isLive(): bool
    {
        return (int) $this->status === 2;
    }

    public function isScheduled(): bool
    {
        return $this->publish_state === self::PUBLISH_STATE_SCHEDULED && ! $this->isLive();
    }

    /**
     * @param  Builder<Video>  $query
     * @return Builder<Video>
     */
    public function scopeScheduled($query)
    {
        return $query->where('publish_state', self::PUBLISH_STATE_SCHEDULED)
            ->where('status', '!=', 2);
    }

    /**
     * @param  Builder<Video>  $query
     * @return Builder<Video>
     */
    protected function scopeSafeForWork(Builder $query): Builder
    {
        return $query->where('is_sensitive', false);
    }

    /**
     * @param  Builder<Video>  $query
     * @return Builder<Video>
     */
    protected function scopePublishedAndSafe(Builder $query): Builder
    {
        return $query->where('videos.status', 2)->where('videos.is_sensitive', false);
    }

    #[Scope]
    protected function canComment(Builder $query): void
    {
        $query->where('comment_state', 4);
    }

    #[Scope]
    protected function publishedAndPublic(Builder $query): void
    {
        $query->where('status', 2)->where('visibility', 1);
    }

    public function statusLabel()
    {
        return match ($this->status) {
            1 => 'pending',
            2 => 'published',
            4 => 'archived',
            6 => 'unpublished',
            default => null
        };
    }

    public function hashid()
    {
        return HashidService::encode($this->id);
    }

    public function thumb()
    {
        $thumb = url('/storage/videos/video-placeholder.jpg');
        if ($this->has_thumb) {
            if ($this->thumbnail) {
                $thumb = $this->thumbnail;
            } elseif ($this->thumbnail_path) {
                $thumb = Storage::disk('s3')->url($this->thumbnail_path);
            } else {
                $ext = pathinfo($this->vid, PATHINFO_EXTENSION);
                $url = str_replace('.'.$ext, '.jpg', $this->vid);
                $thumb = Storage::disk('s3')->url($url);
            }
        }

        return $thumb;
    }

    public function getObjectUrl($suffix = null): string
    {
        return $this->is_local ?
            url('/ap/users/'.$this->profile_id.'/video/'.$this->id.$suffix) :
            $this->uri;
    }

    public function permalink($suffix = null): string
    {
        return $this->is_local ?
            url('/ap/users/'.$this->profile_id.'/video/'.$this->id.$suffix) :
            $this->uri;
    }

    /** @return BelongsTo<Profile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    public function shareUrl(): string
    {
        return url('/v/'.HashidService::encode((string) $this->id));
    }

    public function mediaUrl(): string
    {
        return Storage::disk('s3')
            ->url(
                $this->has_processed && $this->vid_optimized ?
                    $this->vid_optimized :
                    $this->vid
            );
    }

    public function recalculateCommentsCount(): int
    {
        $actualCount = DB::selectOne("
            SELECT (
                (SELECT COUNT(*) FROM comments
                 WHERE video_id = ?)
                +
                (SELECT COUNT(*) FROM comment_replies
                 WHERE video_id = ? AND status = 'active' AND deleted_at IS NULL)
            ) as total_count
        ", [$this->id, $this->id])->total_count;

        $this->updateQuietly(['comments' => $actualCount]);

        VideoService::getMediaData($this->id, true);

        return $actualCount;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<Hashtag, $this, VideoHashtag, 'pivot'>
     */
    public function hashtags()
    {
        return $this->belongsToMany(Hashtag::class, 'video_hashtags')
            ->using(VideoHashtag::class);
    }

    /** @return MorphMany<Mention, $this> */
    public function mentions(): MorphMany
    {
        return $this->morphMany(Mention::class, 'mentionable');
    }

    public function commentReply(): HasOne
    {
        return $this->hasOne(VideoCommentReply::class, 'video_id');
    }

    /** @return HasMany<VideoCaptionEdit, $this> */
    public function edits(): HasMany
    {
        return $this->hasMany(VideoCaptionEdit::class);
    }

    /** @return BelongsToMany<Playlist, $this> */
    public function playlists(): BelongsToMany
    {
        return $this->belongsToMany(Playlist::class)
            ->withPivot('position')
            ->withTimestamps();
    }

    public function playlist(): ?Playlist
    {
        return $this->playlists()->first();
    }

    public function quoteAuthorizations(): MorphMany
    {
        return $this->morphMany(QuoteAuthorization::class, 'quotable');
    }

    /**
     * @param  Builder<Video>  $query
     * @return Builder<Video>
     */
    protected function scopeByAuthorOrCoauthor(Builder $query, $profileId): Builder
    {
        return $query->where(function ($q) use ($profileId) {
            $q->where('videos.profile_id', $profileId)
                ->orWhere(function ($q) use ($profileId) {
                    $q->where('videos.visibility', 1)
                        ->whereExists(function ($sub) use ($profileId) {
                            $sub->selectRaw(1)
                                ->from('video_collaborations')
                                ->whereColumn('video_collaborations.video_id', 'videos.id')
                                ->where('video_collaborations.profile_id', $profileId)
                                ->where('video_collaborations.state', VideoCollaboration::STATE_APPROVED);
                        });
                });
        });
    }

    /** @return HasMany<VideoCollaboration, $this> */
    public function collaborations(): HasMany
    {
        return $this->hasMany(VideoCollaboration::class);
    }

    public function remoteSearchImports(): MorphMany
    {
        return $this->morphMany(RemoteSearchImport::class, 'searchable');
    }

    protected function afterSyncHashtagsFromCaption(array $normalizedTags): void
    {
        $updates = [];

        if (
            ! $this->contains_ai &&
            in_array('ai', $normalizedTags, true)
        ) {
            $updates['contains_ai'] = true;
        }

        if (
            ! $this->contains_ad &&
            ! empty(array_intersect(['ad', 'sponsored'], $normalizedTags))
        ) {
            $updates['contains_ad'] = true;
        }

        if ($updates !== []) {
            $this->updateQuietly($updates);
        }
    }
}
