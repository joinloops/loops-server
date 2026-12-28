<?php

namespace App\Http\Controllers;

use App\Federation\ActivityBuilders\CreateActivityBuilder;
use App\Federation\ActivityBuilders\StarterKitActivityBuilder;
use App\Federation\Audience;
use App\Federation\Coauthors;
use App\Models\Comment;
use App\Models\CommentReply;
use App\Models\Profile;
use App\Models\QuoteAuthorization;
use App\Models\StarterKit;
use App\Models\StarterKitAccount;
use App\Models\Video;
use App\Models\VideoCollaboration;
use App\Services\ActivityPubCacheService;
use App\Services\CollabService;
use App\Services\ConfigService;
use App\Services\HashidService;
use App\Services\Migration\OutboundMigrationService;
use App\Services\UsernameService;
use App\Services\VideoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ObjectController extends Controller
{
    protected $apCache;

    public function __construct(ActivityPubCacheService $apCache)
    {
        $this->apCache = $apCache;
    }

    public function showProfile(Request $request, $username)
    {
        $config = app(ConfigService::class);

        if ($request->wantsJson()) {
            if (! $config->federation()) {
                return abort(404, 'Not found');
            }

            $profile = Profile::whereIn('status', [1, 9])->whereUsername($username)->whereLocal(true)->first();

            if (! $profile) {
                $movedTo = $this->reservedUsernameTarget($username);

                if ($movedTo) {
                    return redirect('/@'.$movedTo, 301);
                }

                return $this->activityPubError('Record not found', 404);
            }

            if ($profile->status != 1 && ! $profile->isMoved()) {
                return $this->activityPubError('Record not available', 400);
            }

            $cacheKey = $this->apCache->profileKey($profile->id);
            $activityPub = $this->apCache->getOrCache($cacheKey, function () use ($profile) {
                return $profile->toActivityPub();
            });

            return $this->activityPubResponseWithCache($activityPub);
        }

        $profile = Profile::whereUsername($username)->first();

        if (! $profile) {
            $movedTo = $this->reservedUsernameTarget($username);

            if ($movedTo) {
                return redirect('/@'.$movedTo, 301);
            }

            abort(404, 'Profile not found');
        }

        if ($profile->status != 1) {
            return view('welcome');
        }

        return view('profile', compact('profile'));
    }

    protected function reservedUsernameTarget(string $username): ?string
    {
        if (str_contains($username, '@')) {
            return null;
        }

        $reservation = app(UsernameService::class)->reservationFor($username);

        if (! $reservation) {
            return null;
        }

        $holder = Profile::whereKey($reservation->profile_id)->whereLocal(true)->first(['id', 'username', 'status']);

        if (! $holder || $holder->status != 1) {
            return null;
        }

        return $holder->username;
    }

    public function showVideo(Request $request, $hashId)
    {
        $id = HashidService::safeDecode($hashId);

        if ($redirect = $this->movedVideoRedirect($request, $id)) {
            return $redirect;
        }

        $video = Video::with('profile')->whereStatus(2)->findOrFail($id);

        if ($request->wantsJson()) {
            abort_if($video->profile->status != 1, 403, 'Resource is not available');

            $config = app(ConfigService::class);

            if (! $config->federation()) {
                return abort(404, 'Not found');
            }

            if ($video->visibility !== 1) {
                return $this->activityPubError('You do not have permission to access this resource.', 403);
            }

            if ($request->filled('cid')) {
                $hashId = $request->input('cid');
                $cid = HashidService::safeDecode($hashId);
                $vid = $id;
                $videoHashId = $hashId;

                return $this->renderVideoCommentObject($video, $videoHashId, $hashId, $vid, $cid);
            } elseif ($request->filled('rid')) {
                $replyHashId = $request->input('rid');
                $cid = HashidService::safeDecode($replyHashId);
                $vid = $id;
                $videoHashId = $hashId;
                $comment = CommentReply::with('parent')->where('visibility', 1)->whereNull('ap_id')->where('status', 'active')->where('video_id', $vid)->findOrFail($cid);

                return $this->renderVideoCommentReplyObject($video, $comment, $videoHashId, $hashId, $vid, $cid);
            } elseif ($video->is_local) {
                return $this->renderVideoObject($video, $hashId);
            } else {
                return view('welcome');
            }
        }

        if ($video->profile->status != 1 || Gate::denies('view', $video)) {
            return view('welcome');
        }

        $videoData = VideoService::getMediaData($id);

        return view('video', compact('videoData'));
    }

    protected function movedVideoRedirect(Request $request, $videoId, $profileId = null)
    {
        if (! is_numeric($videoId)) {
            return;
        }

        $video = Video::with('profile:id,status,moved_to_profile_id')->find($videoId);

        if (! $video || ! $video->is_local || ! $video->profile?->isMoved()) {
            return;
        }

        if ($profileId !== null && (string) $profileId !== (string) $video->profile_id) {
            return;
        }

        $target = app(OutboundMigrationService::class)->redirectFor($video);

        if (! $target) {
            return;
        }

        return redirect()->away($request->wantsJson() ? $target['id'] : $target['url'], 301);
    }

    protected function renderVideoObject($video, $hashId)
    {
        $cacheKey = $this->apCache->videoKey($video->id);

        $res = $this->apCache->getOrCache($cacheKey, function () use ($video) {
            return CreateActivityBuilder::buildForVideoFlat($video->profile, $video);
        });

        return $this->activityPubResponseWithCache($res);
    }

    public function showVideoObject(Request $request, $actor, $id)
    {
        if ($redirect = $this->movedVideoRedirect($request, $id, $actor)) {
            return $redirect;
        }

        $profile = Profile::active()->findOrFail($actor);
        $video = Video::whereStatus(2)->findOrFail($id);
        abort_if($actor != $video->profile_id || ! $video->is_local, 404);
        $hashId = HashidService::safeEncode($video->id);

        if ($request->wantsJson()) {
            return $this->renderVideoObject($video, $hashId);
        }

        return redirect('/v/'.$hashId);
    }

    public function showComment(Request $request, $videoHashId, $hashId)
    {
        $vid = HashidService::safeDecode($videoHashId);
        $cid = HashidService::safeDecode($hashId);

        $video = Video::whereStatus(2)->findOrFail($vid);

        if ($request->wantsJson() && $video->is_local) {
            if ($video->visibility !== 1) {
                return $this->activityPubError('You do not have permission to access this resource.', 403);
            }

            return $this->renderVideoCommentObject($video, $videoHashId, $hashId, $vid, $cid);
        }

        return redirect('/v/'.$videoHashId.'?c='.$hashId);
    }

    public function showCommentObject(Request $request, $actor, $id)
    {
        $comment = Comment::with('profile')->where('visibility', 1)->whereNull('ap_id')->where('status', 'active')->findOrFail($id);
        abort_if($comment->profile->status != 1, 403, 'Resource not available');
        $video = Video::whereStatus(2)->findOrFail($comment->video_id);
        $videoHashId = HashidService::safeEncode($video->id);
        $hashId = HashidService::safeEncode($comment->id);
        $vid = $video->id;
        $cid = $comment->id;

        return $this->renderVideoCommentObject($video, $videoHashId, $hashId, $vid, $cid);
    }

    public function showReplyObject(Request $request, $actor, $id)
    {
        $comment = CommentReply::with(['parent', 'profile'])->where('visibility', 1)->whereNull('ap_id')->where('status', 'active')->findOrFail($id);
        abort_if($comment->profile->status != 1, 403, 'Resource not available');
        $video = Video::whereStatus(2)->findOrFail($comment->video_id);
        $videoHashId = HashidService::safeEncode($video->id);
        $hashId = HashidService::safeEncode($comment->id);
        $vid = $video->id;
        $cid = $comment->id;

        return $this->renderVideoCommentReplyObject($video, $comment, $videoHashId, $hashId, $vid, $cid);
    }

    protected function renderVideoCommentObject($video, $videoHashId, $hashId, $vid, $cid)
    {
        $comment = Comment::with('profile')->where('visibility', 1)->whereNull('ap_id')->where('status', 'active')->whereVideoId($vid)->findOrFail($cid);
        abort_if($comment->profile->status != 1, 403, 'Resource not available');

        $cacheKey = $this->apCache->commentKey($comment->id);

        $res = $this->apCache->getOrCache($cacheKey, function () use ($comment) {
            return CreateActivityBuilder::buildForCommentFlat($comment->profile, $comment);
        });

        return $this->activityPubResponseWithCache($res);
    }

    protected function renderVideoCommentReplyObject($video, $comment, $videoHashId, $hashId, $vid, $cid)
    {
        abort_if($comment->profile->status != 1, 403, 'Resource not available');

        $cacheKey = $this->apCache->replyKey($comment->id);

        $res = $this->apCache->getOrCache($cacheKey, function () use ($comment) {
            return CreateActivityBuilder::buildForCommentReplyFlat($comment->profile, $comment);
        });

        return $this->activityPubResponseWithCache($res);
    }

    public function getQuoteAuthorization($profileId, $authId)
    {
        $authorization = QuoteAuthorization::where('id', $authId)
            ->where('quoted_profile_id', $profileId)
            ->firstOrFail();

        $cacheKey = "quote_auth:{$authId}";

        $activityPub = $this->apCache->getOrCache($cacheKey, function () use ($authorization) {
            return $authorization->toActivityPub();
        }, 900);

        return $this->activityPubResponseWithCache($activityPub);
    }

    public function getCoauthorAuthorization($profileId, $collabId)
    {
        abort_unless(app(ConfigService::class)->federation(), 404);

        $collab = VideoCollaboration::with(['video.profile', 'profile'])
            ->where('id', $collabId)
            ->where('profile_id', $profileId)
            ->where('is_local', true)
            ->first();

        abort_if(! $collab || ! $collab->video || ! $collab->video->is_local, 404);

        $video = $collab->video;
        $live = $collab->isApproved()
            && $video->isLive()
            && (int) $video->visibility !== Audience::VISIBILITY_LOCAL_ONLY
            && $collab->profile
            && (int) $collab->profile->status === 1
            && $video->profile
            && (int) $video->profile->status === 1;

        if (! $live) {
            if (in_array($collab->state, [VideoCollaboration::STATE_REMOVED], true) && $collab->profile) {
                return response()->json(Coauthors::tombstone($collab), 410, [
                    'Content-Type' => 'application/activity+json; charset=utf-8',
                    'Cache-Control' => 'no-store',
                ], JSON_UNESCAPED_SLASHES);
            }

            abort(404);
        }

        $activityPub = $this->apCache->getOrCache(
            app(CollabService::class)->attestationCacheKey($collab->id),
            fn () => Coauthors::authorization($collab),
            900
        );

        return response(json_encode($activityPub, JSON_UNESCAPED_SLASHES))
            ->header('Content-Type', 'application/activity+json; charset=utf-8')
            ->header('Cache-Control', 'public, max-age=300')
            ->header('Vary', 'Accept');
    }

    public function showVideoObjectLikes(Request $request, $actor, $id)
    {
        $config = app(ConfigService::class);

        if (! $config->federation()) {
            return abort(404, 'Not found');
        }

        $videoMetadata = VideoService::getMediaData($id);

        if (! $videoMetadata) {
            return response()->json(['error' => 'Resource does not exist'], 404);
        }

        $isLocal = data_get($videoMetadata, 'is_local');

        if ($isLocal === false) {
            return response()->json(['error' => 'Resource does not exist'], 404);
        }

        $acctId = data_get($videoMetadata, 'account.id', null);

        if (! hash_equals($acctId, $actor)) {
            return response()->json(['error' => 'Resource does not exist'], 404);
        }

        $cacheKey = "video_object_likes:v1:{$id}";

        $activityPub = $this->apCache->getOrCache($cacheKey, function () use ($actor, $id) {
            $video = Video::with('profile')->whereProfileId($actor)->whereStatus(2)->find($id);

            if ($video && $video->is_local && $video->visibility === 1) {
                abort_if($video->profile->status != 1, 403, 'Resource is not available');

                return [
                    '@context' => 'https://www.w3.org/ns/activitystreams',
                    'id' => $video->permalink('/likes'),
                    'type' => 'Collection',
                    'totalItems' => (int) $video->likes,
                ];

            } else {
                return ['error' => 'Resource does not exist'];
            }
        }, 900);

        return $this->activityPubResponseWithCache($activityPub);
    }

    public function showVideoObjectShares(Request $request, $actor, $id)
    {
        $config = app(ConfigService::class);

        if (! $config->federation()) {
            return abort(404, 'Not found');
        }

        $videoMetadata = VideoService::getMediaData($id);

        if (! $videoMetadata) {
            return response()->json(['error' => 'Resource does not exist'], 404);
        }

        $isLocal = data_get($videoMetadata, 'is_local');

        if ($isLocal === false) {
            return response()->json(['error' => 'Resource does not exist'], 404);
        }

        $acctId = data_get($videoMetadata, 'account.id', null);

        if (! hash_equals($acctId, $actor)) {
            return response()->json(['error' => 'Resource does not exist'], 404);
        }

        $cacheKey = "video_object_shares:v1:{$id}";

        $activityPub = $this->apCache->getOrCache($cacheKey, function () use ($actor, $id) {
            $video = Video::with('profile')->whereProfileId($actor)->whereStatus(2)->find($id);

            if ($video && $video->is_local && $video->visibility === 1) {
                abort_if($video->profile->status != 1, 403, 'Resource is not available');

                return [
                    '@context' => 'https://www.w3.org/ns/activitystreams',
                    'id' => $video->permalink('/shares'),
                    'type' => 'Collection',
                    'totalItems' => (int) $video->shares,
                ];

            } else {
                return ['error' => 'Resource does not exist'];
            }
        }, 900);

        return $this->activityPubResponseWithCache($activityPub);
    }

    public function showStarterKitRedirect(Request $request, $hid, $slug)
    {
        abort_unless(app(ConfigService::class)->starterKits(), 404);

        $hashId = HashidService::safeDecode($hid);
        $kit = StarterKit::active()->findOrFail($hashId);

        if ($request->wantsJson()) {
            $cacheKey = "starter_kit_obj:v1:{$kit->id}";

            $activityPub = $this->apCache->getOrCache($cacheKey, function () use ($kit) {
                return StarterKitActivityBuilder::buildKit($kit);
            }, 900);

            return $this->activityPubResponseWithCache($activityPub);
        }

        return view('welcome');
    }

    public function showStarterKit(Request $request, $id)
    {
        abort_unless(app(ConfigService::class)->starterKits(), 404);

        $kit = StarterKit::active()->findOrFail($id);

        if ($request->wantsJson()) {
            return $this->activityPubResponseWithCache(StarterKitActivityBuilder::buildKit($kit));
        }

        return view('welcome');
    }

    public function showStarterKitAccountItem(Request $request, $kit, $pid)
    {
        abort_unless(app(ConfigService::class)->starterKits(), 404);

        $kit = StarterKit::active()->findOrFail($kit);
        $account = StarterKitAccount::approved()->whereStarterKitId($kit->id)->whereProfileId($pid)->firstOrFail();

        return response(StarterKitActivityBuilder::buildAccountItem($account))->header('Content-Type', 'application/activity+json');
    }

    public function showStarterKitAccountAttestation(Request $request, $kit, $id)
    {
        abort_unless(app(ConfigService::class)->starterKits(), 404);

        $kit = StarterKit::active()->findOrFail($kit);
        $account = StarterKitAccount::approved()->whereStarterKitId($kit->id)->findOrFail($id);

        return response(StarterKitActivityBuilder::buildAccountAttestation($account, $kit))->header('Content-Type', 'application/activity+json');
    }

    /**
     * Return ActivityPub response with proper cache headers
     */
    protected function activityPubResponseWithCache($data)
    {
        $json = is_array($data) ? json_encode($data, JSON_UNESCAPED_SLASHES) : $data;
        $etag = $this->apCache->getETag($json);

        return response($json)
            ->header('Content-Type', 'application/activity+json; charset=utf-8')
            ->header('Cache-Control', 'public, max-age=3600, s-maxage=7200, stale-while-revalidate=86400')
            ->header('ETag', $etag)
            ->header('Vary', 'Accept');
    }
}
