<?php

namespace App\Services;

use App\Jobs\Federation\VerifyRemoteCommentVideoReplyJob;
use App\Jobs\PushNotifications\SendPushNotificationJob;
use App\Models\Comment;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoCommentReply;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommentVideoReplyService
{
    public const CONTEXT_CACHE_KEY = 'loops:cvr:ctx:';

    public const CAPTION_SNAPSHOT_LENGTH = 500;

    public const DEFAULT_STICKER = ['x' => 0.5, 'y' => 0.3, 'scale' => 1.0];

    public function enabled(): bool
    {
        return (bool) config('loops.comment_video_replies.enabled', true);
    }

    public function resolveReplyTarget(User $user, $commentId): Comment
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages(['reply_comment_id' => 'Video replies are not available on this server.']);
        }

        $comment = Comment::find($commentId);

        if (! $comment || $comment->status !== 'active' || $comment->is_hidden) {
            throw ValidationException::withMessages(['reply_comment_id' => 'That comment is no longer available.']);
        }

        $video = Video::published()->canComment()->find($comment->video_id);

        if (! $video || $user->cannot('view', [Video::class, $video])) {
            throw ValidationException::withMessages(['reply_comment_id' => 'That video is unavailable or has comments turned off.']);
        }

        $commenter = Profile::find($comment->profile_id);

        if (! $commenter || (int) $commenter->status !== 1) {
            throw ValidationException::withMessages(['reply_comment_id' => 'That comment is no longer available.']);
        }

        $pid = $user->profile_id;

        if (UserFilterService::isBlocking($pid, $comment->profile_id) || UserFilterService::isBlocking($pid, $video->profile_id)) {
            throw ValidationException::withMessages(['reply_comment_id' => 'You can\'t reply to this comment.']);
        }

        return $comment;
    }

    public function attach(Video $video, Comment $comment, $x = null, $y = null, $scale = null): VideoCommentReply
    {
        $sticker = $this->normalizeSticker($x, $y, $scale);

        $link = VideoCommentReply::updateOrCreate(
            ['video_id' => $video->id],
            [
                'comment_id' => $comment->id,
                'parent_video_id' => $comment->video_id,
                'comment_profile_id' => $comment->profile_id,
                'comment_ap_id' => $comment->getObjectUrl(),
                'comment_caption' => $this->snapshot($comment->caption),
                'comment_has_media' => (bool) $comment->has_media,
                'sticker_x' => $sticker['x'],
                'sticker_y' => $sticker['y'],
                'sticker_scale' => $sticker['scale'],
                'is_local' => true,
                'is_verified' => true,
            ]
        );

        $this->forgetContext($video->id);

        return $link;
    }

    public function normalizeSticker($x, $y, $scale): array
    {
        $clamp = function ($value, float $min, float $max, float $default): float {
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                return $default;
            }

            return round(max($min, min($max, (float) $value)), 4);
        };

        return [
            'x' => $clamp($x, 0, 1, self::DEFAULT_STICKER['x']),
            'y' => $clamp($y, 0, 1, self::DEFAULT_STICKER['y']),
            'scale' => $clamp($scale, 0.5, 2, self::DEFAULT_STICKER['scale']),
        ];
    }

    public function published(Video $video): void
    {
        $link = VideoCommentReply::where('video_id', $video->id)->first();

        if (! $link) {
            return;
        }

        $this->forgetContext($video->id);

        if ($link->comment_id) {
            $this->recount($link->comment_id);
        }

        $claimed = VideoCommentReply::whereKey($link->id)
            ->whereNull('notified_at')
            ->update(['notified_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $this->notify($video, $link);
    }

    public function refreshForVideo(Video $video): void
    {
        $commentId = VideoCommentReply::where('video_id', $video->id)->value('comment_id');

        Cache::forget(self::CONTEXT_CACHE_KEY.$video->id);

        if ($commentId) {
            $this->recount($commentId);
        }
    }

    public function recount($commentId): int
    {
        $count = DB::table('video_comment_replies')
            ->join('videos', 'videos.id', '=', 'video_comment_replies.video_id')
            ->where('video_comment_replies.comment_id', $commentId)
            ->where('videos.status', 2)
            ->count();

        DB::table('comments')->where('id', $commentId)->update(['video_replies' => $count]);

        return $count;
    }

    public function presentForVideo($videoId): ?array
    {
        $raw = $this->contextForVideo($videoId);

        if (! $raw) {
            return null;
        }

        $account = $raw['comment_profile_id'] ? AccountService::compact($raw['comment_profile_id']) : null;

        return [
            'comment_id' => $raw['comment_id'],
            'video_id' => $raw['video_id'],
            'video_account_id' => $raw['video_account_id'],
            'account' => $account ?: null,
            'caption' => $raw['caption'],
            'has_media' => $raw['has_media'],
            'is_available' => $raw['is_available'],
            'sticker' => $raw['sticker'],
        ];
    }

    public function contextForVideo($videoId): ?array
    {
        $raw = Cache::remember(self::CONTEXT_CACHE_KEY.$videoId, now()->addHours(6), function () use ($videoId) {
            $link = VideoCommentReply::where('video_id', $videoId)->first();

            return $link ? $this->buildContext($link) : [];
        });

        return $raw ?: null;
    }

    public function forgetContext($videoId): void
    {
        Cache::forget(self::CONTEXT_CACHE_KEY.$videoId);

        $apCache = app(ActivityPubCacheService::class);
        $apCache->forget($apCache->videoKey((int) $videoId));
    }

    public function syncComment(Comment $comment): void
    {
        $videoIds = VideoCommentReply::where('comment_id', $comment->id)->pluck('video_id');

        if ($videoIds->isEmpty()) {
            return;
        }

        if ($comment->status !== 'active' || $comment->trashed()) {
            VideoCommentReply::where('comment_id', $comment->id)->update([
                'comment_caption' => null,
                'comment_has_media' => false,
            ]);
        }

        foreach ($videoIds as $videoId) {
            $this->forgetContext($videoId);
        }
    }

    public function commentsRemoved(array $commentIds): void
    {
        $commentIds = array_values(array_filter($commentIds));

        if (empty($commentIds)) {
            return;
        }

        $videoIds = VideoCommentReply::whereIn('comment_id', $commentIds)->pluck('video_id');

        if ($videoIds->isEmpty()) {
            return;
        }

        VideoCommentReply::whereIn('comment_id', $commentIds)->update([
            'comment_caption' => null,
            'comment_has_media' => false,
        ]);

        Notification::where('type', Notification::COMMENT_VIDEO_REPLY)
            ->whereIn('comment_id', $commentIds)
            ->delete();

        foreach ($videoIds as $videoId) {
            $this->forgetContext($videoId);
        }
    }

    public function purgeForVideoIds(array $videoIds): void
    {
        $videoIds = array_values(array_filter($videoIds));

        if (empty($videoIds)) {
            return;
        }

        $commentIds = VideoCommentReply::whereIn('video_id', $videoIds)
            ->whereNotNull('comment_id')
            ->pluck('comment_id')
            ->unique()
            ->values()
            ->all();

        VideoCommentReply::whereIn('video_id', $videoIds)->delete();

        $orphaned = VideoCommentReply::whereIn('parent_video_id', $videoIds)->pluck('video_id');

        if ($orphaned->isNotEmpty()) {
            VideoCommentReply::whereIn('parent_video_id', $videoIds)->update(['parent_video_id' => null]);

            foreach ($orphaned as $videoId) {
                $this->forgetContext($videoId);
            }
        }

        $recipients = Notification::where('type', Notification::COMMENT_VIDEO_REPLY)
            ->whereIn('video_id', $videoIds)
            ->pluck('user_id')
            ->unique();

        if ($recipients->isNotEmpty()) {
            Notification::where('type', Notification::COMMENT_VIDEO_REPLY)
                ->whereIn('video_id', $videoIds)
                ->delete();

            foreach ($recipients as $recipientId) {
                NotificationService::clearUnreadCount($recipientId);
            }
        }

        foreach ($commentIds as $commentId) {
            $this->recount($commentId);
        }

        foreach ($videoIds as $videoId) {
            Cache::forget(self::CONTEXT_CACHE_KEY.$videoId);
        }
    }

    public function federationPayload(Video $video): ?array
    {
        $link = VideoCommentReply::where('video_id', $video->id)->first();

        if (! $link || ! $link->comment_ap_id) {
            return null;
        }

        $comment = $link->comment_id ? Comment::withTrashed()->find($link->comment_id) : null;
        $parent = $link->parent_video_id ? Video::find($link->parent_video_id) : null;
        $available = $comment
            ? ($comment->status === 'active' && ! $comment->trashed())
            : ($link->is_verified && $link->comment_caption !== null);
        $actorId = $available && $link->comment_profile_id ? AccountService::getActorId($link->comment_profile_id) : null;

        $object = array_filter([
            'id' => $link->comment_ap_id,
            'type' => 'Note',
            'attributedTo' => $actorId,
            'inReplyTo' => $parent?->getObjectUrl(),
            'content' => $available && $link->comment_caption ? '<p>'.e($link->comment_caption).'</p>' : null,
            'stickerPosition' => [
                'x' => (float) $link->sticker_x,
                'y' => (float) $link->sticker_y,
                'scale' => (float) $link->sticker_scale,
            ],
        ], fn ($value) => $value !== null);

        $mention = null;

        if ($actorId && (string) $link->comment_profile_id !== (string) $video->profile_id) {
            $acct = AccountService::compact($link->comment_profile_id);

            if (! empty($acct)) {
                $mention = [
                    'type' => 'Mention',
                    'href' => $actorId,
                    'name' => '@'.$acct['username'],
                ];
            }
        }

        return [
            'object' => $object,
            'mention' => $mention,
        ];
    }

    public function deliveryProfileIds(Video $video): array
    {
        $link = VideoCommentReply::where('video_id', $video->id)->first();

        if (! $link || ! $link->comment_profile_id || (string) $link->comment_profile_id === (string) $video->profile_id) {
            return [];
        }

        return [(int) $link->comment_profile_id];
    }

    public function linkRemote(Video $video, Profile $actor, array $payload): ?VideoCommentReply
    {
        if (! $this->enabled() || $video->is_local) {
            return null;
        }

        $commentUrl = $payload['id'] ?? null;

        if (! is_string($commentUrl) || strlen($commentUrl) > 2048 || ! str_starts_with($commentUrl, 'https://') || ! filter_var($commentUrl, FILTER_VALIDATE_URL)) {
            return null;
        }

        $claimedActor = is_string($payload['attributedTo'] ?? null) ? $payload['attributedTo'] : null;
        $sticker = $this->normalizeSticker(
            data_get($payload, 'stickerPosition.x'),
            data_get($payload, 'stickerPosition.y'),
            data_get($payload, 'stickerPosition.scale'),
        );

        $comment = $this->findCommentByObjectUrl($commentUrl);

        if ($comment) {
            if ($claimedActor && AccountService::getActorId($comment->profile_id) !== $claimedActor) {
                return null;
            }

            $link = VideoCommentReply::updateOrCreate(
                ['video_id' => $video->id],
                [
                    'comment_id' => $comment->id,
                    'parent_video_id' => $comment->video_id,
                    'comment_profile_id' => $comment->profile_id,
                    'comment_ap_id' => $comment->getObjectUrl(),
                    'comment_caption' => $comment->status === 'active' && ! $comment->trashed() ? $this->snapshot($comment->caption) : null,
                    'comment_has_media' => (bool) $comment->has_media,
                    'sticker_x' => $sticker['x'],
                    'sticker_y' => $sticker['y'],
                    'sticker_scale' => $sticker['scale'],
                    'is_local' => false,
                    'is_verified' => true,
                ]
            );

            $this->forgetContext($video->id);

            if ((int) $video->status === 2) {
                $this->published($video);
            }

            return $link;
        }

        if ($this->isLocalUrl($commentUrl)) {
            return null;
        }

        $link = VideoCommentReply::updateOrCreate(
            ['video_id' => $video->id],
            [
                'comment_id' => null,
                'parent_video_id' => null,
                'comment_profile_id' => null,
                'comment_ap_id' => $commentUrl,
                'comment_caption' => null,
                'comment_has_media' => false,
                'sticker_x' => $sticker['x'],
                'sticker_y' => $sticker['y'],
                'sticker_scale' => $sticker['scale'],
                'is_local' => false,
                'is_verified' => false,
            ]
        );

        $this->forgetContext($video->id);

        VerifyRemoteCommentVideoReplyJob::dispatch((string) $video->id, $commentUrl, $claimedActor);

        return $link;
    }

    public function applyVerifiedRemote(Video $video, string $commentUrl, array $object): bool
    {
        $link = VideoCommentReply::where('video_id', $video->id)
            ->where('comment_ap_id', $commentUrl)
            ->first();

        if (! $link) {
            return false;
        }

        $actorUrl = is_string($object['attributedTo'] ?? null) ? $object['attributedTo'] : null;
        $commenter = $actorUrl ? Profile::where('uri', $actorUrl)->first() : null;
        $inReplyTo = is_string($object['inReplyTo'] ?? null) ? $object['inReplyTo'] : null;
        $parent = $inReplyTo ? $this->findVideoByObjectUrl($inReplyTo) : null;
        $comment = Comment::where('ap_id', $commentUrl)->first();
        $content = app(SanitizeService::class)->cleanHtmlWithSpacing((string) ($object['content'] ?? ''));

        $link->forceFill([
            'comment_id' => $comment?->id,
            'parent_video_id' => $comment ? $comment->video_id : $parent?->id,
            'comment_profile_id' => $comment ? $comment->profile_id : $commenter?->id,
            'comment_caption' => $this->snapshot($content),
            'comment_has_media' => ! empty($object['attachment']),
            'is_verified' => true,
        ])->save();

        $this->forgetContext($video->id);

        if ($comment) {
            $this->recount($comment->id);
        }

        return true;
    }

    public function findCommentByObjectUrl(string $url): ?Comment
    {
        if ($this->isLocalUrl($url)) {
            $match = app(SanitizeService::class)->matchUrlTemplate(
                url: $url,
                templates: ['/ap/users/{profileId}/comment/{commentId}'],
                useAppHost: true,
                constraints: ['profileId' => '\d+', 'commentId' => '\d+']
            );

            if (! $match || ! isset($match['profileId'], $match['commentId'])) {
                return null;
            }

            return Comment::withTrashed()
                ->whereProfileId($match['profileId'])
                ->whereKey($match['commentId'])
                ->first();
        }

        return Comment::withTrashed()->where('ap_id', $url)->first();
    }

    public function findVideoByObjectUrl(string $url): ?Video
    {
        if ($this->isLocalUrl($url)) {
            $match = app(SanitizeService::class)->matchUrlTemplate(
                url: $url,
                templates: ['/ap/users/{profileId}/video/{videoId}'],
                useAppHost: true,
                constraints: ['profileId' => '\d+', 'videoId' => '\d+']
            );

            if (! $match || ! isset($match['profileId'], $match['videoId'])) {
                return null;
            }

            return Video::whereProfileId($match['profileId'])->whereKey($match['videoId'])->first();
        }

        return Video::where('ap_id', $url)->first();
    }

    protected function buildContext(VideoCommentReply $link): array
    {
        $comment = $link->comment_id ? Comment::withTrashed()->find($link->comment_id) : null;
        $parent = $link->parent_video_id ? Video::published()->find($link->parent_video_id) : null;

        $available = $comment
            ? ($comment->status === 'active' && ! $comment->trashed() && ! $comment->is_hidden && $parent !== null)
            : ($link->is_verified && $link->comment_caption !== null);

        return [
            'comment_id' => $comment && $available ? (string) $comment->id : null,
            'video_id' => $parent ? (string) $parent->id : null,
            'video_account_id' => $parent ? (string) $parent->profile_id : null,
            'comment_profile_id' => $available && $link->comment_profile_id ? (string) $link->comment_profile_id : null,
            'caption' => $available ? $link->comment_caption : null,
            'has_media' => $available && $link->comment_has_media,
            'is_available' => $available,
            'sticker' => [
                'x' => (float) $link->sticker_x,
                'y' => (float) $link->sticker_y,
                'scale' => (float) $link->sticker_scale,
            ],
        ];
    }

    protected function notify(Video $video, VideoCommentReply $link): void
    {
        if (! $link->comment_id || ! $link->comment_profile_id) {
            return;
        }

        if ((string) $link->comment_profile_id === (string) $video->profile_id) {
            return;
        }

        $comment = Comment::find($link->comment_id);

        if (! $comment || $comment->status !== 'active') {
            return;
        }

        $commenter = Profile::find($link->comment_profile_id);

        if (! $commenter || ! $commenter->local || (int) $commenter->status !== 1) {
            return;
        }

        if (UserFilterService::isBlocking($commenter->id, $video->profile_id)) {
            return;
        }

        NotificationService::newCommentVideoReply($video->profile_id, $commenter->id, $video->id, $comment->id);

        if (app(ConfigService::class)->pushNotifications()) {
            SendPushNotificationJob::dispatch_newCommentVideoReply(
                profileId: (int) $commenter->id,
                videoId: (int) $video->id,
                actorId: (int) $video->profile_id,
                commentId: (int) $comment->id,
            );
        }
    }

    protected function snapshot(?string $caption): ?string
    {
        if ($caption === null || trim($caption) === '') {
            return null;
        }

        return Str::limit(trim($caption), self::CAPTION_SNAPSHOT_LENGTH);
    }

    protected function isLocalUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $host !== '' && $host === $appHost;
    }
}
