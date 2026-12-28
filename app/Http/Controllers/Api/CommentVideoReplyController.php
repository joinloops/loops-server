<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Traits\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\VideoResource;
use App\Models\Comment;
use App\Models\Video;
use App\Models\VideoCommentReply;
use App\Services\CommentVideoReplyService;
use App\Services\UserFilterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CommentVideoReplyController extends Controller
{
    use ApiHelpers;

    public function index(Request $request, $videoId, $commentId)
    {
        abort_unless(app(CommentVideoReplyService::class)->enabled(), 404);

        $video = Video::with('profile')->published()->canComment()->find($videoId);

        abort_if(! $video || ! $video->profile || $video->profile->status != 1, 404, 'Resource not available');

        abort_if(Gate::denies('view', $video), 404, 'Resource not available');

        $user = $request->user();

        if ($user) {
            abort_if(! $user->is_admin && UserFilterService::isBlocking($user->profile_id, $video->profile_id), 404, 'Resource not available');
        }

        $comment = Comment::whereVideoId($video->id)
            ->where('is_hidden', false)
            ->where('status', 'active')
            ->findOrFail($commentId);

        $query = Video::published()
            ->whereIn('id', VideoCommentReply::select('video_id')->where('comment_id', $comment->id))
            ->orderByDesc('id');

        if ($user) {
            $filtered = UserFilterService::getAll($user->profile_id);

            if (! empty($filtered)) {
                $query->whereNotIn('profile_id', $filtered);
            }
        } else {
            $query->where('visibility', 1);
        }

        $videos = $query->cursorPaginate(10)->withQueryString();

        return VideoResource::collection($videos);
    }
}
