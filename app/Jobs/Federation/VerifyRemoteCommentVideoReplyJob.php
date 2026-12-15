<?php

namespace App\Jobs\Federation;

use App\Models\Video;
use App\Services\ActivityPubService;
use App\Services\CommentVideoReplyService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class VerifyRemoteCommentVideoReplyJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public $timeout = 60;

    public $uniqueFor = 600;

    public function __construct(
        public string $videoId,
        public string $commentUrl,
        public ?string $claimedActor = null,
    ) {
        $this->onQueue('remote-video');
    }

    public function uniqueId(): string
    {
        return 'verify-comment-video-reply-'.$this->videoId;
    }

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(ActivityPubService $activityPub, CommentVideoReplyService $replies): void
    {
        $video = Video::find($this->videoId);

        if (! $video || $video->is_local) {
            return;
        }

        $object = $activityPub->get($this->commentUrl);

        if (! is_array($object) || ($object['id'] ?? null) !== $this->commentUrl || ($object['type'] ?? null) !== 'Note') {
            return;
        }

        $actor = $object['attributedTo'] ?? null;

        if (! is_string($actor)) {
            return;
        }

        if ($this->claimedActor && $this->claimedActor !== $actor) {
            return;
        }

        $commentHost = strtolower((string) parse_url($this->commentUrl, PHP_URL_HOST));
        $actorHost = strtolower((string) parse_url($actor, PHP_URL_HOST));

        if ($commentHost === '' || $commentHost !== $actorHost) {
            return;
        }

        $replies->applyVerifiedRemote($video, $this->commentUrl, $object);
    }
}
