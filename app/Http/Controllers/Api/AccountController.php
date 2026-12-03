<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Traits\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\SearchFollowersRequest;
use App\Http\Requests\UpdatePushNotificationRequest;
use App\Http\Resources\AccountCompactResource;
use App\Http\Resources\FollowerResource;
use App\Http\Resources\FollowingResource;
use App\Http\Resources\NotificationResource;
use App\Http\Resources\PlaylistResource;
use App\Http\Resources\ProfileResource;
use App\Http\Resources\UserVideoLikeResource;
use App\Jobs\Federation\DeliverBlockActivity;
use App\Jobs\Federation\DeliverFollowRequest;
use App\Jobs\Federation\DeliverUndoBlockActivity;
use App\Jobs\Federation\DeliverUndoFollowActivity;
use App\Jobs\Federation\DeliverUndoFollowRequestActivity;
use App\Jobs\PushNotifications\SendPushNotificationJob;
use App\Models\Follower;
use App\Models\FollowRequest;
use App\Models\HiddenSuggestion;
use App\Models\Notification;
use App\Models\Playlist;
use App\Models\Profile;
use App\Models\ProfileLink;
use App\Models\SystemMessage;
use App\Models\UserFilter;
use App\Models\UserInterest;
use App\Models\Video;
use App\Models\VideoLike;
use App\Services\AccountService;
use App\Services\AccountSuggestionService;
use App\Services\BlockedDomainService;
use App\Services\CollabService;
use App\Services\ConfigService;
use App\Services\FollowerService;
use App\Services\LinkLimitService;
use App\Services\NotificationService;
use App\Services\PushTokenCacheService;
use App\Services\ShareSheetService;
use App\Services\StudioService;
use App\Services\SystemMessageService;
use App\Services\UserActivityService;
use App\Services\UserAuditLogService;
use App\Services\UserFilterService;
use App\Support\CursorToken;
use Dedoc\Scramble\Attributes\ExcludeRouteFromDocs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AccountController extends Controller
{
    use ApiHelpers;

    public function __construct()
    {
        $this->middleware('auth');
    }

    #[ExcludeRouteFromDocs]
    public function selfAccountInfoV0Deprecated(Request $request)
    {
        $user = $request->user();
        $pid = $user->profile_id;
        $profile = Profile::findOrFail($pid);
        if ($profile->status != 1) {
            return $this->error('This resource is not available', 403);
        }
        $res = (new ProfileResource($profile))->toArray($request);
        $res['is_admin'] = (bool) $user->is_admin;
        $res['is_owner'] = true;
        $res['likes_count'] = (int) AccountService::getAccountLikesCount($pid);

        app(UserActivityService::class)->markActive($user);

        return response()->json(['data' => $res]);
    }

    public function selfAccountInfo(Request $request)
    {
        $user = $request->user();
        $pid = $user->profile_id;
        $profile = Profile::findOrFail($pid);
        if ($profile->status != 1) {
            return $this->error('This resource is not available', 403);
        }
        $res = (new ProfileResource($profile))->toArray($request);
        $res['is_admin'] = (bool) $user->is_admin;
        $res['is_owner'] = true;
        $res['likes_count'] = (int) AccountService::getAccountLikesCount($pid);

        app(UserActivityService::class)->markActive($user);

        return response()->json(['data' => $res]);
    }

    public function getAccountInfo(Request $request, $id)
    {
        $pid = false;
        $user = auth('web')->user() ?? auth('api')->user();
        if ($user) {
            $pid = $user->profile_id;
            app(UserActivityService::class)->markActive($user);
        }
        $profile = Profile::active()->find($id);

        if (! $profile || $request->user()->cannot('view', $profile)) {
            return $this->error('Account not found or is unavailable', 404);
        }

        $res = (new ProfileResource($profile))->toArray($request);
        $res['is_owner'] = $pid ? $pid == $profile->id : false;
        $res['likes_count'] = (int) AccountService::getAccountLikesCount($id);

        return response()->json(['data' => $res]);
    }

    public function notifications(Request $request)
    {
        $validated = $request->validate([
            'type' => 'sometimes|in:all,activity,system,followers,videoLike,videoShare,comments,commentLike,commentShare,starterKits',
        ]);

        $pid = $request->user()->profile_id;
        $hasCursor = $request->filled('cursor');
        $type = data_get($validated, 'type', 'all');
        $types = match ($type) {
            'all' => Notification::allTypes(),
            'activity' => Notification::activityTypes(),
            'followers' => Notification::followerTypes(),
            'system' => Notification::systemTypes(),
            'videoLike' => Notification::videoLikeTypes(),
            'videoShare' => Notification::videoShareTypes(),
            'comments' => Notification::commentsTypes(),
            'commentLike' => Notification::commentLikeTypes(),
            'commentShare' => Notification::commentShareTypes(),
            'starterKits' => Notification::starterKitTypes(),
            default => Notification::allTypes()
        };

        $res = Notification::whereUserId($pid)
            ->whereIn('type', $types)
            ->where('actor_state', 1)
            ->orderByDesc('created_at')
            ->cursorPaginate(20);

        app(UserActivityService::class)->markActive($request->user());

        if ($hasCursor) {
            return NotificationResource::collection($res);
        }

        return NotificationResource::collection($res)->additional([
            'meta' => [
                'unread_counts' => NotificationService::getTotalUnreadCount($pid),
            ],
        ])->response()->setEncodingOptions(JSON_UNESCAPED_SLASHES);
    }

    public function notificationUnreadCount(Request $request)
    {
        $user = $request->user();
        app(UserActivityService::class)->markActive($user);
        $pid = $user->profile_id;

        return $this->data(['unread_count' => NotificationService::getUnreadCount($pid)]);
    }

    public function markNotificationAsRead(Request $request, $id)
    {
        $pid = $request->user()->profile_id;

        $notify = Notification::whereUserId($pid)->findOrFail($id);
        $notify->read_at = now();
        $notify->save();

        NotificationService::clearUnreadCount($pid);

        return new NotificationResource($notify);
    }

    public function markAllNotificationsAsRead(Request $request)
    {
        $validated = $request->validate([
            'type' => 'sometimes|in:all,activity,system,followers,videoLike,videoShare,comments,commentLike,commentShare,starterKits',
        ]);
        $pid = $request->user()->profile_id;
        $type = data_get($validated, 'type', 'all');

        match ($type) {
            'all' => Notification::whereUserId($pid)->update(['read_at' => now()]),
            'activity' => Notification::whereUserId($pid)->whereIn('type', Notification::activityTypes())->update(['read_at' => now()]),
            'followers' => Notification::whereUserId($pid)->whereIn('type', Notification::followerTypes())->update(['read_at' => now()]),
            'system' => Notification::whereUserId($pid)->whereIn('type', Notification::systemTypes())->update(['read_at' => now()]),
            'videoLike' => Notification::whereUserId($pid)->whereIn('type', Notification::videoLikeTypes())->update(['read_at' => now()]),
            'videoShare' => Notification::whereUserId($pid)->whereIn('type', Notification::videoShareTypes())->update(['read_at' => now()]),
            'comments' => Notification::whereUserId($pid)->whereIn('type', Notification::commentsTypes())->update(['read_at' => now()]),
            'commentLike' => Notification::whereUserId($pid)->whereIn('type', Notification::commentLikeTypes())->update(['read_at' => now()]),
            'commentShare' => Notification::whereUserId($pid)->whereIn('type', Notification::commentShareTypes())->update(['read_at' => now()]),
            'starterKits' => Notification::whereUserId($pid)->whereIn('type', Notification::starterKitTypes())->update(['read_at' => now()]),
            default => Notification::whereUserId($pid)->update(['read_at' => now()]),
        };
        NotificationService::clearUnreadCount($pid);

        return $this->success();
    }

    public function getSystemNotification(Request $request, $id)
    {
        $systemMessage = SystemMessage::active()->published()->where('key_id', $id)->firstOrFail();
        $cached = app(SystemMessageService::class)->getFull($systemMessage->id);

        return response()->json(['data' => $cached]);
    }

    public function accountBlock(Request $request, $id)
    {
        $pid = $request->user()->profile_id;
        abort_if((int) $pid === (int) $id, 403, 'You cannot block yourself');

        $profile = Profile::findOrFail($id);

        $count = UserFilter::where('profile_id', $pid)->count();

        abort_if($count > 1000, 422, 'You cannot block any more accounts');

        app(UserActivityService::class)->markActive($request->user());

        $actor = $request->user()->profile;

        $res = DB::transaction(function () use ($pid, $profile, $actor, $request) {
            $filter = UserFilter::updateOrCreate([
                'profile_id' => $pid,
                'account_id' => $profile->id,
            ]);

            Follower::whereProfileId($pid)->whereFollowingId($profile->id)->delete();
            Follower::whereProfileId($profile->id)->whereFollowingId($pid)->delete();
            FollowRequest::whereProfileId($pid)->whereFollowingId($profile->id)->delete();
            FollowRequest::whereProfileId($profile->id)->whereFollowingId($pid)->delete();

            UserInterest::where('profile_id', $pid)->where('interest_type', 'creator')->where('interest_value', $profile->id)->delete();
            UserInterest::where('profile_id', $profile->id)->where('interest_type', 'creator')->where('interest_value', $pid)->delete();
            Notification::where('user_id', $pid)->where('profile_id', $profile->id)->delete();
            Notification::where('user_id', $profile->id)->where('profile_id', $pid)->delete();
            NotificationService::clearUnreadCount($pid);
            NotificationService::clearUnreadCount($profile->id);

            AccountSuggestionService::removeForUser($pid, $profile->id);
            AccountSuggestionService::invalidate($pid);

            if ($filter->wasRecentlyCreated && ! $profile->local && $profile->inbox_url) {
                DeliverBlockActivity::dispatch($actor, $profile, $filter->id)->onQueue('activitypub-out')->afterCommit();
            }

            Cache::forget(UserFilterService::ALL_CACHE_KEY.$pid);

            $res = (new ProfileResource($profile))->toArray($request);
            $res['is_blocking'] = true;

            return $res;
        });

        FollowerService::refreshAndSync($pid, $profile->id);

        ShareSheetService::forget($pid);
        ShareSheetService::forget($profile->id);

        app(CollabService::class)->severBetween($pid, $profile->id);

        return response()->json($res);
    }

    public function accountUnblock(Request $request, $id)
    {
        $pid = $request->user()->profile_id;
        abort_if((int) $pid === (int) $id, 403, 'You cannot unblock yourself');

        $profile = Profile::findOrFail($id);
        $actor = $request->user()->profile;

        $res = DB::transaction(function () use ($pid, $profile, $actor, $request) {
            $filter = UserFilter::whereProfileId($pid)
                ->whereAccountId($profile->id)
                ->first();

            if ($filter) {
                $filterId = $filter->id;
                $filter->delete();

                if (! $profile->local && $profile->inbox_url) {
                    DeliverUndoBlockActivity::dispatch($actor, $profile, $filterId)->onQueue('activitypub-out')->afterCommit();
                }
            }

            AccountSuggestionService::invalidate($pid);
            UserFilterService::getAll($pid, true);
            UserFilterService::getAll($profile->id, true);

            $res = (new ProfileResource($profile))->toArray($request);
            $res['is_blocking'] = false;

            return $res;
        });

        FollowerService::refreshAndSync($pid, $profile->id);

        ShareSheetService::forget($pid);
        ShareSheetService::forget($profile->id);

        return response()->json($res);
    }

    public function follow(Request $request, $id)
    {
        $pid = $request->user()->profile_id;

        if ($pid == $id) {
            return $this->error('You cannot follow your own account', 422);
        }

        $profile = Profile::active()->findOrFail($id);

        if ($request->user()->cannot('view', $profile)) {
            return $this->error('Account not found or is unavailable', 404);
        }

        app(UserActivityService::class)->markActive($request->user());

        $res = DB::transaction(function () use ($pid, $id, $profile) {
            if ($profile->local) {
                $res = Follower::updateOrCreate([
                    'profile_id' => $pid,
                    'following_id' => $id,
                ], [
                    'following_is_local' => (bool) $profile->local,
                ]);

                if ($res->wasRecentlyCreated) {
                    NotificationService::newFollower($id, $pid);

                    if (app(ConfigService::class)->pushNotifications()) {
                        if ($pid != $profile->id) {
                            SendPushNotificationJob::dispatch_newFollow(
                                profileId: $profile->id,
                                actorId: $pid,
                            );
                        }
                    }
                }
            } else {
                // Delete existing follow request to force a new one, to fix broken federation
                FollowRequest::whereProfileId($pid)->whereFollowingId($profile->id)->delete();

                $res = FollowRequest::firstOrCreate([
                    'profile_id' => $pid,
                    'following_id' => $profile->id,
                    'profile_is_local' => true,
                    'following_is_local' => false,
                    'following_state' => 0,
                ]);

                DeliverFollowRequest::dispatch($res)->onQueue('activitypub-out');
            }

            return AccountService::get($id);
        });

        ShareSheetService::forget($profile->id);

        return $this->data($res);
    }

    public function unfollow(Request $request, $id)
    {
        $pid = $request->user()->profile_id;

        if ($pid == $id) {
            return $this->error('You cannot unfollow your own account', 422);
        }

        $profile = Profile::findOrFail($id);

        $res = Follower::where([
            'profile_id' => $pid,
            'following_id' => $profile->id,
        ])->first();

        if (! $res) {
            return $this->data(AccountService::get($id));
        }

        $res = DB::transaction(function () use ($pid, $id, $profile, $res) {
            if ($profile->local) {
                $res->delete();
                NotificationService::unFollow($id, $pid);
            } else {
                $followRequest = FollowRequest::whereProfileId($pid)->whereFollowingId($profile->id)->first();
                if ($followRequest) {
                    DeliverUndoFollowRequestActivity::dispatch($followRequest)->onQueue('activitypub-out');
                } else {
                    DeliverUndoFollowActivity::dispatch($res)->onQueue('activitypub-out');
                }
                $res->delete();
            }

            return AccountService::get($id);
        });

        ShareSheetService::forget($profile->id);

        return $this->data($res);
    }

    public function undoFollowRequest(Request $request, $id)
    {
        $pid = $request->user()->profile_id;

        if ($pid == $id) {
            return $this->error('You cannot unfollow your own account', 422);
        }

        $profile = Profile::findOrFail($id);
        $followRequest = FollowRequest::whereProfileId($pid)->whereFollowingId($profile->id)->firstOrFail();

        $res = DB::transaction(function () use ($id, $profile, $followRequest) {
            if ($profile->local) {
                $followRequest->delete();

                return $this->data(AccountService::get($id));
            } else {
                $followRequest->update(['following_state' => 5]);
                DeliverUndoFollowRequestActivity::dispatch($followRequest)->onQueue('activitypub-out');
            }

            return AccountService::get($id);
        });

        ShareSheetService::forget($profile->id);

        return $this->data($res);
    }

    public function getRelationshipState(Request $request, $id)
    {
        $pid = $request->user()->profile_id;
        if ($id == $pid) {
            return $this->data([
                'following' => false,
                'blocking' => false,
            ]);
        }

        $account = AccountService::get($id, false);

        if (! $account) {
            return $this->error('Record not found');
        }

        $res = [
            'pending_follow_request' => false,
            'followed_by' => (bool) FollowerService::follows($id, $pid),
            'following' => (bool) FollowerService::follows($pid, $id),
            'blocking' => in_array($id, UserFilterService::getAll($pid)), // I blocked them
            'blocked_by' => in_array($pid, UserFilterService::getAll($id)), // They blocked me
        ];

        if (! $account['local']) {
            $res['pending_follow_request'] = FollowRequest::whereProfileId($pid)->whereFollowingId($id)->whereFollowingState(0)->exists();
        }

        return $this->data($res);
    }

    public function getSuggestedAccounts(Request $request)
    {
        $validated = $request->validate([
            'limit' => 'sometimes|integer|min:3|max:20',
        ]);

        $pid = (int) $request->user()->profile_id;
        $limit = data_get($validated, 'limit', 20);
        $accounts = AccountSuggestionService::get($pid, $limit);

        return $this->data($accounts);
    }

    public function hideSuggestion(Request $request)
    {
        $request->validate([
            'profile_id' => 'required|integer|exists:profiles,id',
        ]);

        $pid = (int) $request->user()->profile_id;
        $profileId = (int) $request->input('profile_id');

        if ($pid === $profileId) {
            return response()->json(['error' => 'Cannot hide your own account'], 422);
        }

        if (HiddenSuggestion::where('profile_id', $pid)->count() > 100) {
            return response()->json(['message' => 'You have reached the limit']);
        }

        AccountSuggestionService::hide($pid, $profileId);

        return response()->json(['message' => 'Suggestion hidden']);
    }

    public function unhideSuggestion(Request $request)
    {
        $request->validate([
            'profile_id' => 'required|integer|exists:profiles,id',
        ]);

        $pid = (int) $request->user()->profile_id;
        $profileId = (int) $request->input('profile_id');

        if ($pid === $profileId) {
            return response()->json(['error' => 'Cannot unhide your own account'], 422);
        }

        AccountSuggestionService::unhide($pid, $profileId);

        return response()->json(['message' => 'Suggestion unhidden']);
    }

    public function accountFollowers(SearchFollowersRequest $request, $id)
    {
        $authProfileId = $request->user()?->profile_id;

        if ($request->user() && $request->user()->cannot('viewAny', [Profile::class])) {
            return $this->error('Unavailable', 403);
        }

        $profile = Profile::active()->findOrFail($id);

        if ($profile->manuallyApprovesFollowers) {
            if ($id != $authProfileId) {
                if (! $authProfileId || ! app(FollowerService::class)->follows($authProfileId, $id)) {
                    return $this->data([]);
                }
            }
        }

        abort_if(! $request->user()->is_admin && UserFilterService::isBlocking($authProfileId, $profile->id), 404, 'Resource not available');

        $isOwner = $authProfileId && ((int) $authProfileId === (int) $profile->id || $request->user()->is_admin);
        $hasSearch = $request->filled('search');

        $query = Follower::where('followers.following_id', $id)
            ->join('profiles', 'followers.profile_id', '=', 'profiles.id')
            ->where('profiles.status', 1);

        if ($request->filled('search')) {
            $search = $request->validated()['search'];
            $query->where('profiles.username', 'like', $search.'%');
        }

        if ($authProfileId) {
            $query->leftJoin('followers as auth_following', function ($join) use ($authProfileId) {
                $join->on('auth_following.following_id', '=', 'followers.profile_id')
                    ->where('auth_following.profile_id', '=', $authProfileId);
            })
                ->addSelect([
                    'followers.*',
                    DB::raw('CASE WHEN auth_following.id IS NOT NULL THEN 1 ELSE 0 END as is_following'),
                ]);
        }

        $followers = $query
            ->orderByDesc('followers.id')
            ->cursorPaginate($isOwner ? 15 : ($hasSearch ? 10 : 30))
            ->withQueryString();

        if (! $isOwner) {
            $followers->setCollection($followers->getCollection());
            $followers = new \Illuminate\Pagination\CursorPaginator(
                $followers->items(),
                $followers->perPage(),
                $followers->cursor(),
                [
                    'path' => $followers->path(),
                    'cursorName' => $followers->getCursorName(),
                ]
            );
        }

        return FollowerResource::collection($followers);
    }

    public function accountFollowing(SearchFollowersRequest $request, $id)
    {
        $authProfileId = $request->user()?->profile_id;

        if ($request->user() && $request->user()->cannot('viewAny', [Profile::class])) {
            return $this->error('Unavailable', 403);
        }

        $profile = Profile::active()->findOrFail($id);

        if ($profile->manuallyApprovesFollowers) {
            if ($id != $authProfileId) {
                if (! $authProfileId || ! app(FollowerService::class)->follows($authProfileId, $id)) {
                    return $this->data([]);
                }
            }
        }

        abort_if(! $request->user()->is_admin && UserFilterService::isBlocking($authProfileId, $profile->id), 404, 'Resource not available');

        $isOwner = $authProfileId && ((int) $authProfileId === (int) $profile->id || $request->user()->is_admin);
        $hasSearch = $request->filled('search');

        $query = Follower::where('followers.profile_id', $id)
            ->join('profiles', 'followers.following_id', '=', 'profiles.id')
            ->where('profiles.status', 1);

        if ($request->filled('search')) {
            $search = $request->validated()['search'];

            $query->where('profiles.username', 'like', $search.'%');
        }

        if ($authProfileId) {
            $query->leftJoin('followers as auth_following', function ($join) use ($authProfileId) {
                $join->on('auth_following.following_id', '=', 'followers.following_id')
                    ->where('auth_following.profile_id', '=', $authProfileId);
            })
                ->addSelect([
                    'followers.*',
                    DB::raw('CASE WHEN auth_following.id IS NOT NULL THEN 1 ELSE 0 END as is_following'),
                ]);
        } else {
            $query->select('followers.*');
        }

        $followers = $query
            ->orderByDesc('followers.id')
            ->cursorPaginate($isOwner ? 15 : ($hasSearch ? 10 : 30))
            ->withQueryString();

        if (! $isOwner) {
            $followers->setCollection($followers->getCollection());
            $followers = new \Illuminate\Pagination\CursorPaginator(
                $followers->items(),
                $followers->perPage(),
                $followers->cursor(),
                [
                    'path' => $followers->path(),
                    'cursorName' => $followers->getCursorName(),
                ]
            );
        }

        return FollowingResource::collection($followers);
    }

    public function accountFriends(SearchFollowersRequest $request, $id)
    {
        $profile = Profile::active()->findOrFail($id);
        $authProfileId = $request->user()->profile_id;

        if ($authProfileId == $id) {
            return $this->error('Cannot get mutual following with yourself', 422);
        }

        if (! $request->user()->can_follow || $request->user()->cannot('viewAny', [Profile::class])) {
            return $this->data([]);
        }

        if ($profile->manuallyApprovesFollowers && $id != $authProfileId) {
            $isFollowing = Follower::where('profile_id', $authProfileId)
                ->where('following_id', $id)
                ->exists();

            if (! $isFollowing) {
                return $this->data([]);
            }
        }

        $query = Follower::select('f1.*')
            ->from('followers as f1')
            ->join('followers as f2', 'f1.following_id', '=', 'f2.following_id')
            // @phpstan-ignore argument.type
            ->where('f1.profile_id', $authProfileId)
            // @phpstan-ignore argument.type
            ->where('f2.profile_id', $id);

        $query->addSelect([
            DB::raw('1 as is_following'),
        ]);

        $mutualFollows = $query->orderByDesc('f1.id')->cursorPaginate(15);

        return FollowingResource::collection($mutualFollows);
    }

    public function accountSuggestedFollows(Request $request, $id)
    {
        $profile = Profile::active()->findOrFail($id);

        $authProfileId = $request->user()->profile_id;

        if ($authProfileId == $id) {
            return $this->data([]);
        }

        $limit = 15;

        $targetFollows = Profile::select([
            'profiles.id',
            DB::raw('COUNT(f_count.id) as followers_count'),
            DB::raw('1 as suggestion_type'),
            DB::raw('0 as is_following'),
        ])
            ->join('followers as f_target', 'f_target.following_id', '=', 'profiles.id')
            ->leftJoin('followers as f_count', 'f_count.following_id', '=', 'profiles.id')
            // @phpstan-ignore argument.type
            ->where('f_target.profile_id', $id)
            ->whereNotExists(function ($query) use ($authProfileId) {
                $query->select(DB::raw(1))
                    ->from('followers')
                    ->whereColumn('followers.following_id', 'profiles.id')
                    ->where('followers.profile_id', $authProfileId);
            })
            ->whereNotExists(function ($query) use ($authProfileId) {
                $query->select(DB::raw(1))
                    ->from('user_filters')
                    ->whereColumn('user_filters.account_id', 'profiles.id')
                    ->where('user_filters.profile_id', $authProfileId);
            })
            ->whereNotExists(function ($query) use ($authProfileId) {
                $query->select(DB::raw(1))
                    ->from('user_filters')
                    ->whereColumn('user_filters.profile_id', 'profiles.id')
                    ->where('user_filters.account_id', $authProfileId);
            })
            ->where('profiles.status', 1)
            ->where('profiles.id', '!=', $authProfileId)
            ->groupBy('profiles.id')
            ->orderByDesc('followers_count')
            ->limit($limit)
            ->get();

        $suggestions = $targetFollows;

        if ($suggestions->count() < $limit) {
            $needed = $limit - $suggestions->count();

            $followersOfTarget = Profile::select([
                'profiles.id',
                DB::raw('COUNT(f_count.id) as followers_count'),
                DB::raw('2 as suggestion_type'),
                DB::raw('0 as is_following'),
            ])
                ->join('followers as f_follower', 'f_follower.profile_id', '=', 'profiles.id')
                ->leftJoin('followers as f_count', 'f_count.following_id', '=', 'profiles.id')
                // @phpstan-ignore argument.type
                ->where('f_follower.following_id', $id)
                ->whereNotExists(function ($query) use ($authProfileId) {
                    $query->select(DB::raw(1))
                        ->from('followers')
                        ->whereColumn('followers.following_id', 'profiles.id')
                        ->where('followers.profile_id', $authProfileId);
                })
                ->whereNotExists(function ($query) use ($authProfileId) {
                    $query->select(DB::raw(1))
                        ->from('user_filters')
                        ->whereColumn('user_filters.account_id', 'profiles.id')
                        ->where('user_filters.profile_id', $authProfileId);
                })
                ->whereNotExists(function ($query) use ($authProfileId) {
                    $query->select(DB::raw(1))
                        ->from('user_filters')
                        ->whereColumn('user_filters.profile_id', 'profiles.id')
                        ->where('user_filters.account_id', $authProfileId);
                })
                ->where('profiles.id', '!=', $authProfileId)
                ->whereNotIn('profiles.id', $suggestions->pluck('id'))
                ->groupBy('profiles.id')
                ->orderByDesc('followers_count')
                ->limit($needed)
                ->get();

            $suggestions = $suggestions->concat($followersOfTarget);
        }

        if ($suggestions->count() < $limit) {
            $needed = $limit - $suggestions->count();

            $popularAccounts = Profile::select([
                'profiles.id',
                DB::raw('COUNT(f_count.id) as followers_count'),
                DB::raw('3 as suggestion_type'),
                DB::raw('0 as is_following'),
            ])
                ->leftJoin('followers as f_count', 'f_count.following_id', '=', 'profiles.id')
                ->whereNotExists(function ($query) use ($authProfileId) {
                    $query->select(DB::raw(1))
                        ->from('followers')
                        ->whereColumn('followers.following_id', 'profiles.id')
                        ->where('followers.profile_id', $authProfileId);
                })
                ->whereNotExists(function ($query) use ($authProfileId) {
                    $query->select(DB::raw(1))
                        ->from('user_filters')
                        ->whereColumn('user_filters.account_id', 'profiles.id')
                        ->where('user_filters.profile_id', $authProfileId);
                })
                ->whereNotExists(function ($query) use ($authProfileId) {
                    $query->select(DB::raw(1))
                        ->from('user_filters')
                        ->whereColumn('user_filters.profile_id', 'profiles.id')
                        ->where('user_filters.account_id', $authProfileId);
                })
                ->where('profiles.id', '!=', $authProfileId)
                ->whereNotIn('profiles.id', $suggestions->pluck('id'))
                ->groupBy('profiles.id')
                ->orderByDesc('followers_count')
                ->limit($needed)
                ->get();

            $suggestions = $suggestions->concat($popularAccounts);
        }

        return AccountCompactResource::collection($suggestions);
    }

    public function accountVideoLikes(Request $request)
    {
        $validated = $request->validate([
            'cursor' => 'sometimes|string|max:2000',
            'limit' => 'sometimes|integer|min:1|max:20',
        ]);
        $user = $request->user();
        abort_unless($user->status === 1, 404);

        $preCursor = $validated['cursor'] ?? null;
        $limit = $validated['limit'] ?? 10;

        $ctx = hash('sha256', implode('|', [
            $user->id,
            'self-likes',
            'limit:'.$limit,
            'order:id_desc',
        ]));

        $decodedCursor = null;
        $hops = 0;
        $maxPages = $user->is_admin ? 100 : 10;
        $maxItems = $user->is_admin ? 300 : 120;

        if ($request->filled('cursor')) {
            ['cursor' => $decodedCursor, 'hops' => $hops] = CursorToken::decode($request->input('cursor'), $ctx);

            if ($hops >= $maxPages) {
                return $this->defaultCursorTokenResponse($request, $limit);
            }

            if (($hops * $limit) >= $maxItems) {
                return $this->defaultCursorTokenResponse($request, $limit);
            }
        }

        $pager = VideoLike::where('video_likes.profile_id', $user->profile_id)
            ->join('videos', 'videos.id', '=', 'video_likes.video_id')
            ->join('profiles', 'profiles.id', '=', 'videos.profile_id')
            ->where('videos.status', 2)
            ->where('profiles.status', 1)
            ->select('video_likes.*')
            ->orderByDesc('video_likes.id')
            ->cursorPaginate(
                perPage: $limit,
                columns: ['*'],
                cursorName: 'cursor',
                cursor: $decodedCursor
            );

        $nextLaravelCursor = $pager->nextCursor()?->encode();
        $nextCursorToken = CursorToken::encode($nextLaravelCursor, $ctx, $hops + 1);

        $tags = $pager->getCollection();

        return UserVideoLikeResource::collection($tags)->additional([
            'links' => [
                'first' => null,
                'last' => null,
                'prev' => null,
                'next' => null,
            ],
            'meta' => [
                'path' => $request->url(),
                'per_page' => $limit,
                'next_cursor' => $nextCursorToken,
                'prev_cursor' => $preCursor,
            ],
        ]);
    }

    public function defaultCursorTokenResponse(Request $request, int $limit)
    {
        return response()->json([
            'data' => [],
            'links' => [
                'first' => null,
                'last' => null,
                'prev' => null,
                'next' => null,
            ],
            'meta' => [
                'path' => $request->url(),
                'per_page' => $limit,
                'next_cursor' => null,
                'prev_cursor' => null,
            ],
        ]);
    }

    public function getProfileLinks(Request $request)
    {
        $profile = $request->user()->profile;
        $links = $profile->profileLinks()->orderBy('position')->get();
        $res = [
            'id' => (string) $profile->id,
            'min_threshold' => (int) LinkLimitService::getMinThreshold(),
            'total_allowed' => (int) LinkLimitService::getMaxLinks($profile),
            'available_slots' => (int) LinkLimitService::getRemainingSlots($profile),
            'can_add' => (bool) LinkLimitService::canAddLink($profile),
            'links' => $links->map(fn ($link) => [
                'id' => (string) $link->id,
                'url_pretty' => str_replace('https://', '', $link->url),
                'url' => $link->url,
                'created_at' => $link->created_at->format('c'),
            ]),
        ];

        return $this->data($res);
    }

    public function removeProfileLink(Request $request, $id)
    {
        $user = $request->user();
        $profile = $user->profile;
        $link = ProfileLink::whereProfileId($profile->id)->findOrFail($id);
        $oldLinks = $profile->links;

        $link->delete();

        $remainingLinks = ProfileLink::whereProfileId($profile->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        foreach ($remainingLinks as $index => $remainingLink) {
            $remainingLink->position = $index;
            $remainingLink->save();
        }

        $profile->syncLinksJson();
        $profile->refresh();
        $links = $profile->profileLinks()->orderBy('position')->get();

        app(UserAuditLogService::class)->logAccountDeleteProfileLink($user, ['old' => $oldLinks, 'new' => $profile->links]);
        app(StudioService::class)->forgetSummary($profile->id);

        return $this->data([
            'id' => (string) $profile->id,
            'message' => 'Successfully deleted',
            'min_threshold' => (int) LinkLimitService::getMinThreshold(),
            'total_allowed' => (int) LinkLimitService::getMaxLinks($profile),
            'available_slots' => (int) LinkLimitService::getRemainingSlots($profile),
            'can_add' => (bool) LinkLimitService::canAddLink($profile),
            'links' => $links,
        ]);
    }

    public function getPushNotificationStatus(Request $request)
    {
        $allowed = app(ConfigService::class)->pushNotifications();
        $user = $request->user();
        app(UserActivityService::class)->markActive($user);

        $res = [
            'allowed' => (bool) $allowed,
            'enabled' => (bool) $user->push_token,
            'platform' => $user->push_token_platform,
        ];

        return $this->data($res);
    }

    public function enablePushNotifications(UpdatePushNotificationRequest $request)
    {
        $allowed = app(ConfigService::class)->pushNotifications();

        if (! $allowed) {
            return $this->error('Push Notifications are not enabled on this server', 422);
        }

        $validated = $request->validate([
            'token' => 'required|string|starts_with:ExponentPushToken[',
            'platform' => 'required|string|in:android,ios',
        ]);
        $user = $request->user();

        if ($user->status != 1 || ! $user->email_verified_at) {
            return $this->error('You do not have permission for this.', 422);
        }

        $user->update([
            'push_token' => $validated['token'],
            'push_token_verified_at' => now(),
            'push_token_platform' => $validated['platform'],
        ]);

        app(PushTokenCacheService::class)->add((string) $user->profile_id, $validated['token']);

        app(UserAuditLogService::class)->logAccountEnablePushNotifications($user, $validated['platform']);

        return $this->success();
    }

    public function disablePushNotifications(Request $request)
    {
        $allowed = app(ConfigService::class)->pushNotifications();

        if (! $allowed) {
            return $this->error('Push Notifications are not enabled on this server', 422);
        }

        $user = $request->user();

        if ($user->status != 1 || ! $user->email_verified_at) {
            return $this->error('You do not have permission for this.', 422);
        }

        if ($user->push_token) {
            app(UserAuditLogService::class)->logAccountDisabledPushNotifications($user, $user->push_token_platform);

            $user->update(['push_token' => null, 'push_token_verified_at' => null, 'push_token_platform' => null]);

            app(PushTokenCacheService::class)->remove((string) $user->profile_id);
        }

        return $this->success();
    }

    public function getContentSettings(Request $request)
    {
        $user = $request->user();

        $totalVideos = Video::where('profile_id', $user->profile_id)->published()->count();
        $totalEmbeds = Video::where('profile_id', $user->profile_id)->published()->embeddable()->count();

        $res = [
            'hide_ai' => $user->hide_ai,
            'can_embed' => $user->can_embed,
            'total_videos' => $totalVideos,
            'total_embeds' => $totalEmbeds,
        ];

        return $this->data($res);
    }

    public function updateContentSettings(Request $request)
    {
        $validated = $request->validate([
            'hide_ai' => 'required|boolean',
        ]);

        $user = $request->user();
        $newValue = $request->boolean('hide_ai');
        $oldValue = (bool) $user->hide_ai;

        if ($oldValue === $newValue) {
            return $this->data([
                'hide_ai' => $newValue,
            ]);
        }

        $changes = [
            'old' => ['hide_ai' => $oldValue],
            'new' => ['hide_ai' => $newValue],
        ];

        app(UserAuditLogService::class)->logAccountContentSettingsUpdate($user, $changes);

        $user->update(['hide_ai' => $newValue]);
        $user->profile->update(['hide_ai' => $newValue]);

        return $this->data([
            'hide_ai' => $newValue,
        ]);
    }

    public function updateEmbedSettings(Request $request)
    {
        $validated = $request->validate([
            'action' => 'required|string|in:disable_all,enable_all',
        ]);

        $user = $request->user();

        abort_if(! $user->can_embed, 403, '<p class="font-bold text-red-500">You have been restricted from the embed feature.</p><br/>If you think this was a mistake, please contact the admins.');

        $action = $validated['action'];

        if ($action === 'disable_all') {
            Video::where('profile_id', $user->profile_id)->published()->update(['can_embed' => false]);
        } else {
            Video::where('profile_id', $user->profile_id)->published()->update(['can_embed' => true]);
        }

        $totalVideos = Video::where('profile_id', $user->profile_id)->published()->count();
        $totalEmbeds = Video::where('profile_id', $user->profile_id)->published()->embeddable()->count();

        $res = [
            'hide_ai' => $user->hide_ai,
            'can_embed' => $user->can_embed,
            'total_videos' => $totalVideos,
            'total_embeds' => $totalEmbeds,
        ];

        return $this->data($res);
    }

    public function profileLinkStore(Request $request)
    {
        $user = $request->user();
        $profile = $user->profile;

        if (! LinkLimitService::canAddLink($profile)) {
            return $this->error('You have reached your maximum link limit', 422);
        }

        $validator = Validator::make($request->all(), [
            'url' => 'required|active_url:https|max:120',
        ]);

        if ($validator->fails()) {
            return $this->error('Invalid URL provided', 422);
        }

        $validation = BlockedDomainService::validateUrl($request->url);
        if (! $validation['valid']) {
            return $this->error('Invalid URL provided', 422);
        }

        $existingLink = $profile->profileLinks()
            ->where('url', $request->url)
            ->first();

        if ($existingLink) {
            return $this->error('You have already added this link to your profile', 422);
        }

        $oldLinks = $profile->links;

        $maxPosition = $profile->profileLinks()->max('position') ?? -1;

        $profile->profileLinks()->create([
            'url' => $request->url,
            'position' => $maxPosition + 1,
        ]);

        $profile->syncLinksJson();
        $profile->refresh();

        $links = $profile->profileLinks()->orderBy('position')->get();

        app(UserAuditLogService::class)->logAccountAddProfileLink($user, ['old' => $oldLinks, 'new' => $profile->links]);

        app(StudioService::class)->forgetSummary($profile->id);

        $res = [
            'id' => (string) $profile->id,
            'min_threshold' => (int) LinkLimitService::getMinThreshold(),
            'total_allowed' => (int) LinkLimitService::getMaxLinks($profile),
            'available_slots' => (int) LinkLimitService::getRemainingSlots($profile),
            'can_add' => (bool) LinkLimitService::canAddLink($profile),
            'links' => $links,
        ];

        return $this->data($res);
    }

    public function getDmStatus(Request $request)
    {
        $profile = $request->user()->profile;

        return $this->data(['state' => $profile->dm_privacy]);
    }

    public function getStarterKitsStatus(Request $request)
    {
        $profile = $request->user()->profile;

        $state = match ($profile->starter_kit_state ?? 5) {
            0 => 'STATUS_DISABLED',
            1 => 'STATUS_FOLLOWING_ONLY',
            2 => 'STATUS_FOLLOWING_WITH_APPROVAL',
            3 => 'STATUS_LOCAL_ONLY',
            4 => 'STATUS_LOCAL_WITH_APPROVAL',
            5 => 'STATUS_PERMISSION_REQUIRED',
            6 => 'STATUS_AUTO_ALLOW_EVERYONE',
            default => 'STATUS_DISABLED',
        };

        return $this->data(['state' => $state, 'state_int' => $profile->starter_kit_state ?? 5]);
    }

    public function updateDmStatus(Request $request)
    {
        $validated = $request->validate([
            'state' => 'required|string|in:off,following,everyone',
        ]);

        $state = $request->input('state');
        $user = $request->user();
        $profile = $user->profile;

        app(UserAuditLogService::class)->logAccountDmSettings($user, ['old' => $profile->dm_privacy, 'new' => $validated['state']]);

        $profile->update(['dm_privacy' => $validated['state']]);

        return $this->data(['state' => $state]);
    }

    public function updateStarterKitsStatus(Request $request)
    {
        $validated = $request->validate([
            'state' => 'required|int|in:0,1,2,5,6',
        ]);

        $state = $request->input('state');
        $user = $request->user();
        $profile = $user->profile;

        app(UserAuditLogService::class)->logAccountStarterKitSettings($user, ['old' => $profile->starter_kit_state, 'new' => $validated['state']]);

        $profile->update(['starter_kit_state' => $validated['state']]);

        return $this->data(['state_int' => $state]);
    }

    public function accountPlaylists(Request $request, $id)
    {
        $viewerId = optional($request->user())->profile_id;

        $playlists = Playlist::published()
            ->where('profile_id', $id)
            ->visibleOnProfile((int) $id, $viewerId ? (int) $viewerId : null)
            ->cursorPaginate(10);

        return PlaylistResource::collection($playlists);
    }
}
