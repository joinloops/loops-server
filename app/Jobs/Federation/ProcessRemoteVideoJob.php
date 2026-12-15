<?php

namespace App\Jobs\Federation;

use App\Federation\Audience;
use App\Models\Profile;
use App\Models\RemoteSearchImport;
use App\Models\Video;
use App\Services\CommentVideoReplyService;
use App\Services\SanitizeService;
use App\Services\VideoService;
use Carbon\Carbon;
use Exception;
use FFMpeg\Format\Video\X264;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use Throwable;

class ProcessRemoteVideoJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 600;

    public $tries = 3;

    public $backoff = [30, 60, 120];

    /**
     * The number of seconds after which the job's unique lock will be released.
     */
    public $uniqueFor = 3600;

    protected int $profileId;

    protected array $object;

    protected array $attachment;

    protected $remoteSearchImportId;

    const STATUS_PROCESSING = 1;

    const STATUS_PUBLISHED = 2;

    const STATUS_FAILED = 3;

    public function __construct(int $profileId, array $object, array $attachment, ?int $remoteSearchImportId = null)
    {
        $this->profileId = $profileId;
        $this->object = $object;
        $this->attachment = $attachment;
        $this->remoteSearchImportId = $remoteSearchImportId;
    }

    /**
     * Get the unique ID for the job based on the ActivityPub object ID.
     */
    public function uniqueId(): string
    {
        $apId = $this->object['id'] ?? 'unknown';

        return 'process-remote-video:'.hash('sha256', $apId);
    }

    public function handle(): void
    {
        $remoteUrl = $this->attachment['url'];
        $apId = $this->object['id'] ?? null;
        $relativeTempPath = null;
        $video = null;

        try {
            if ($apId && Video::where('ap_id', $apId)->exists()) {
                return;
            }

            $profile = Profile::find($this->profileId);
            if (! $profile) {
                throw new Exception("Profile not found: {$this->profileId}");
            }

            $video = $this->initializeVideoModel($profile);

            $relativeTempPath = $this->downloadVideo($remoteUrl);

            $media = FFMpeg::open($relativeTempPath);

            $fullTempPath = storage_path('app/private/'.$relativeTempPath);
            $duration = $media->getDurationInSeconds();
            $sizeKb = (int) round(filesize($fullTempPath) / 1024);

            $filename = Str::random(40).'.mp4';
            $s3Path = "videos/{$profile->id}/{$video->id}/{$filename}";
            $disk = 's3';

            $media->export()
                ->toDisk($disk)
                ->inFormat(new X264('aac', 'libx264'))
                ->withVisibility('public')
                ->save($s3Path);

            $thumbnailPath = $this->extractThumbnail($relativeTempPath, $s3Path, $video->id);

            $video->update([
                'vid' => $s3Path,
                'vid_optimized' => $s3Path,
                'thumbnail_path' => $thumbnailPath,
                'has_thumb' => $thumbnailPath !== null,
                'processing_status' => 'completed',
                'size_kb' => $sizeKb,
                'duration' => (int) round($duration),
                'status' => self::STATUS_PUBLISHED,
                'has_processed' => true,
                'alt_text' => isset($this->attachment['name']) && ! empty($this->attachment['name']) ? app(SanitizeService::class)->cleanPlainText($this->attachment['name']) : null,
                'is_sensitive' => $profile->enforce_nsfw_label || (bool) ($this->object['sensitive'] ?? false),
            ]);

            if ($video->caption) {
                $video->syncHashtagsFromCaption();
                $video->syncMentionsFromCaption();
            }

            VideoService::deleteMediaData($video->id);

            if (! empty($this->object['coauthors']) && is_array($this->object['coauthors'])) {
                VerifyRemoteCoauthorsJob::dispatch(
                    (string) $video->id,
                    (string) $this->object['id'],
                    is_string($this->object['attributedTo'] ?? null) ? $this->object['attributedTo'] : $profile->getActorId(),
                    array_values($this->object['coauthors']),
                    true,
                );
            }

            if (! empty($this->object['commentReply']) && is_array($this->object['commentReply'])) {
                try {
                    app(CommentVideoReplyService::class)->linkRemote($video->fresh(), $profile, $this->object['commentReply']);
                } catch (Throwable $e) {
                    Log::warning('ProcessRemoteVideoJob: Comment video reply link failed', [
                        'video_id' => $video->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($this->remoteSearchImportId) {
                RemoteSearchImport::where('id', $this->remoteSearchImportId)
                    ->whereNull('searchable_id')
                    ->update([
                        'searchable_id' => $video->id,
                        'searchable_type' => $video->getMorphClass(),
                    ]);
            }
        } catch (Throwable $e) {
            $this->handleFailure($e, $video, $remoteUrl);
        } finally {
            if ($relativeTempPath) {
                $fullTempPath = storage_path('app/private/'.$relativeTempPath);
                if (file_exists($fullTempPath)) {
                    @unlink($fullTempPath);
                }
            }
        }
    }

    /**
     * Creates the initial video record with 'Processing' status.
     */
    protected function initializeVideoModel(Profile $profile): Video
    {
        $video = new Video;
        $video->profile_id = $profile->id;
        $video->status = self::STATUS_PROCESSING;
        $video->is_local = false;
        $video->has_thumb = false;
        $video->caption = $this->extractContent($this->object);
        $video->visibility = $this->determineVisibilityFromObject($this->object, $profile);
        $video->ap_id = $this->object['id'];
        $video->remote_media_url = $this->attachment['url'];
        $video->created_at = $this->extractPublishedDate($this->object);
        $video->updated_at = now();
        $video->is_sensitive = $profile->enforce_nsfw_label || (bool) ($this->object['sensitive'] ?? false);
        $video->contains_ai = $profile->enforce_ai_label;
        $video->contains_ad = $profile->enforce_ad_label;

        if (isset($this->object['url'])) {
            $video->uri = is_string($this->object['url']) ? $this->object['url'] : null;
        }

        $video->save();

        return $video;
    }

    /**
     * Extracts a thumbnail from the local temp video and uploads it to S3.
     * Failures are logged but don't fail the job — video is still usable without a thumb.
     */
    protected function extractThumbnail(string $relativeTempPath, string $s3VideoPath, int $videoId): ?string
    {
        try {
            $ext = pathinfo($s3VideoPath, PATHINFO_EXTENSION);
            $randomStr = Str::random(8);
            $thumbS3Path = str_replace('.'.$ext, '_thumb_'.$randomStr.'.jpg', $s3VideoPath);

            FFMpeg::open($relativeTempPath)
                ->getFrameFromSeconds(0)
                ->export()
                ->toDisk('s3')
                ->withVisibility('public')
                ->save($thumbS3Path);

            if (! Storage::disk('s3')->exists($thumbS3Path)) {
                Log::warning('ProcessRemoteVideoJob: Thumbnail not created on S3', [
                    'video_id' => $videoId,
                    'path' => $thumbS3Path,
                ]);

                return null;
            }

            return $thumbS3Path;
        } catch (Throwable $e) {
            Log::warning('ProcessRemoteVideoJob: Thumbnail extraction failed', [
                'video_id' => $videoId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Downloads video to temp directory with security checks.
     */
    protected function downloadVideo(string $url): string
    {
        $this->validateUrlHost($url);

        $tempFilename = Str::random(40).'.mp4';
        $relativePath = 'tmp/'.$tempFilename;

        $fullPath = storage_path('app/private/'.$relativePath);

        $tmpDir = dirname($fullPath);
        if (! is_dir($tmpDir)) {
            mkdir($tmpDir, 0755, true);
        }

        $maxSize = 100 * 1024 * 1024;

        $fileHandle = fopen($fullPath, 'w+');

        $response = Http::timeout(120)
            ->withHeaders(['User-Agent' => app('user_agent')])
            ->withOptions([
                'sink' => $fileHandle,
                'progress' => function ($downloadTotal, $downloadedBytes) use ($maxSize) {
                    if ($downloadedBytes > $maxSize) {
                        throw new Exception('Download aborted: File exceeds 100MB limit.');
                    }
                },
            ])
            ->get($url);

        if (is_resource($fileHandle)) {
            fclose($fileHandle);
        }

        if (! $response->successful()) {
            @unlink($fullPath);
            throw new Exception('HTTP Error during download: '.$response->status());
        }

        if (! file_exists($fullPath)) {
            throw new Exception("File was not created at: {$fullPath}");
        }

        $mimeType = mime_content_type($fullPath);
        if (! str_starts_with($mimeType, 'video/')) {
            @unlink($fullPath);
            throw new Exception("Invalid mime type: {$mimeType}");
        }

        return $relativePath;
    }

    /**
     * SSRF Protection
     */
    protected function validateUrlHost(string $url): void
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! $host) {
            throw new Exception('Invalid URL format');
        }

        $ips = gethostbynamel($host);
        if (! $ips) {
            throw new Exception("Could not resolve host: $host");
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new Exception("Blocked attempt to access internal IP: $ip");
            }
        }
    }

    /**
     * Logic to handle failures and clean up DB state
     */
    protected function handleFailure(Throwable $e, ?Video $video, string $url): void
    {
        Log::error('ProcessRemoteVideoJob: Failed', [
            'profile_id' => $this->profileId,
            'url' => $url,
            'error' => $e->getMessage(),
            'video_id' => $video?->id,
        ]);

        if ($video) {
            $video->delete();
        }

        throw $e;
    }

    private function determineVisibilityFromObject(array $object, Profile $actor): int
    {
        $to = $object['to'] ?? [];
        $cc = $object['cc'] ?? [];
        if (! is_array($to)) {
            $to = [$to];
        }
        if (! is_array($cc)) {
            $cc = [$cc];
        }

        return Audience::determineVisibility($to, $cc, $actor->getFollowersUrl());
    }

    private function extractContent(array $object): string
    {
        $content = $object['content'] ?? '';

        return app(SanitizeService::class)->cleanHtmlWithSpacing($content);
    }

    private function extractPublishedDate(array $object): Carbon
    {
        return isset($object['published'])
            ? Carbon::parse($object['published'])
            : now();
    }
}
