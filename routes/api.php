<?php

use App\Http\Controllers\AccountDataController;
use App\Http\Controllers\AccountSettingsController;
use App\Http\Controllers\ActorController;
use App\Http\Controllers\AdminCuratedApplicationController;
use App\Http\Controllers\AdminCuratedSettingsController;
use App\Http\Controllers\AdminInviteController;
use App\Http\Controllers\AdminRelayController;
use App\Http\Controllers\AdminSettingsController;
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AccountMigrationController;
use App\Http\Controllers\Api\AdminAccessRuleController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminDashboardController;
use App\Http\Controllers\Api\AdminMigrationController;
use App\Http\Controllers\Api\AdminUsernameController;
use App\Http\Controllers\Api\AppController;
use App\Http\Controllers\Api\CollabController;
use App\Http\Controllers\Api\CommentVideoReplyController;
use App\Http\Controllers\Api\ConversationLookupController;
use App\Http\Controllers\Api\DmConversationController;
use App\Http\Controllers\Api\DmGroupController;
use App\Http\Controllers\Api\DmMessageController;
use App\Http\Controllers\Api\DuetController;
use App\Http\Controllers\Api\ExploreController;
use App\Http\Controllers\Api\FeedController;
use App\Http\Controllers\Api\ForYouFeedController;
use App\Http\Controllers\Api\KlipyController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\StarterKitController;
use App\Http\Controllers\Api\StudioAnalyticsController;
use App\Http\Controllers\Api\StudioController;
use App\Http\Controllers\Api\UsernameController;
use App\Http\Controllers\Api\UserPreferencesController;
use App\Http\Controllers\Api\VideoController;
use App\Http\Controllers\Api\VideoPlaylistController;
use App\Http\Controllers\Api\VideoScheduleController;
use App\Http\Controllers\Api\VideoSoundController;
use App\Http\Controllers\Api\WebPublicController;
use App\Http\Controllers\AppleAuthController;
use App\Http\Controllers\AtomFeedController;
use App\Http\Controllers\Auth\AccountSwitcherController;
use App\Http\Controllers\Auth\ForcePasswordChangeController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClientConfigController;
use App\Http\Controllers\CuratedOnboardingController;
use App\Http\Controllers\EmailChangeController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\InstanceActorController;
use App\Http\Controllers\IntentsController;
use App\Http\Controllers\Live\LiveChannelController;
use App\Http\Controllers\Live\LiveChatController;
use App\Http\Controllers\Live\LiveDiscoveryController;
use App\Http\Controllers\Live\MediaMtxWebhookController;
use App\Http\Controllers\MigrationObjectController;
use App\Http\Controllers\NodeInfoController;
use App\Http\Controllers\ObjectController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PlaylistController;
use App\Http\Controllers\PrivateMediaTokenController;
use App\Http\Controllers\SharedInboxController;
use App\Http\Controllers\UserRegisterVerifyController;
use App\Http\Controllers\VideoBookmarkController;
use App\Http\Controllers\WebfingerController;
use App\Http\Middleware\AdminOnlyAccess;
use App\Http\Middleware\AuthorizedFetch;
use App\Http\Middleware\FederationEnabled;
use App\Http\Middleware\MigrationSignedFetch;
use App\Http\Middleware\OptionalAuth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

// Health check endpoints
Route::get('/ping', [HealthController::class, 'ping'])->name('health.ping');
Route::get('/health', [HealthController::class, 'health'])->name('health.check');

// Atom
Route::get('/feeds/{profileId}.atom', [AtomFeedController::class, 'show'])->name('user.atom');

// NodeInfo endpoints
Route::group(['prefix' => 'nodeinfo'], function () {
    Route::get('2.0', [NodeInfoController::class, 'nodeInfo20'])
        ->name('nodeinfo.2.0')->middleware([FederationEnabled::class]);

    Route::get('2.1', [NodeInfoController::class, 'nodeInfo21'])
        ->name('nodeinfo.2.1')->middleware([FederationEnabled::class]);

    Route::any('{any}', function () {
        return response()->json(['message' => 'Not Found.'], 404);
    })->where('any', '.*');
});

Route::get('/api/client-config/1.0', [ClientConfigController::class, 'show'])->name('client-config.1.0');

Route::group(['prefix' => '.well-known'], function () {
    Route::get('host-meta', function () {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<XRD xmlns="http://docs.oasis-open.org/ns/xri/xrd-1.0">
    <Link rel="lrdd" type="application/xrd+xml" template="'.url('/.well-known/webfinger').'?resource={uri}"/>
</XRD>';

        return response($xml, 200)->header('Content-Type', 'application/xrd+xml');
    })->name('host-meta')->middleware([FederationEnabled::class]);
    Route::get('nodeinfo', [NodeInfoController::class, 'discovery'])->middleware([FederationEnabled::class]);
    Route::get('activitypub-client-config', [ClientConfigController::class, 'discovery'])->name('client-config.discovery');
    Route::get('webfinger', [WebfingerController::class, 'handle'])
        ->name('webfinger')->middleware([FederationEnabled::class]);

    Route::any('{any}', function () {
        return response()->json(['message' => 'Not Found.'], 404);
    })->where('any', '.*');
});

Route::post('/auth/start', [WebPublicController::class, 'authStartFallback']);

Route::prefix('api/v1/auth')
    ->middleware(['web'])
    ->group(function () {
        Route::post('force-password-change', [ForcePasswordChangeController::class, 'change'])
            ->middleware('throttle:10,1')
            ->name('auth.force-password.change');

        Route::post('force-password-change/cancel', [ForcePasswordChangeController::class, 'cancel'])
            ->middleware('throttle:20,1')
            ->name('auth.force-password.cancel');
    });

Route::middleware(['auth:web,api'])
    ->prefix('api/v1/klipy')
    ->whereIn('type', ['gifs', 'stickers', 'memes', 'clips'])
    ->group(function () {
        Route::get('{type}/trending', [KlipyController::class, 'trending'])->name('klipy.trending');
        Route::get('{type}/search', [KlipyController::class, 'search'])->middleware('throttle:klipy')->name('klipy.search');
    });

Route::middleware(['auth:web,api'])
    ->prefix('api/v1/auth/accounts')
    ->name('auth.accounts.')
    ->group(function () {
        Route::get('/', [AccountSwitcherController::class, 'index'])
            ->name('index');

        Route::post('/switch', [AccountSwitcherController::class, 'switch'])
            ->middleware('throttle:20,1')
            ->name('switch');

        Route::post('/remove', [AccountSwitcherController::class, 'remove'])
            ->middleware('throttle:20,1')
            ->name('remove');

        Route::post('/logout-all', [AccountSwitcherController::class, 'logoutAll'])
            ->name('logout-all');
    });

Route::prefix('api/live/mediamtx')
    ->middleware('throttle:600,1')
    ->group(function () {
        Route::post('auth', [MediaMtxWebhookController::class, 'auth']);
        Route::post('ready', [MediaMtxWebhookController::class, 'ready']);
        Route::post('notready', [MediaMtxWebhookController::class, 'notReady']);
    });

Broadcast::routes(['middleware' => ['auth:web,api'], 'prefix' => 'api']);

Route::prefix('api/v1/live')->middleware('auth:web,api')->group(function () {
    Route::get('channel', [LiveChannelController::class, 'show']);
    Route::post('channel', [LiveChannelController::class, 'update']);
    Route::post('channel/rotate-key', [LiveChannelController::class, 'rotateKey']);
    Route::post('channel/end', [LiveChannelController::class, 'end']);
});

Route::prefix('api/v1/live')->middleware('auth:web,api')->group(function () {
    Route::get('active', [LiveDiscoveryController::class, 'active'])
        ->middleware('throttle:120,1');
    Route::get('{publicId}', [LiveChatController::class, 'show']);
    Route::post('{publicId}/heartbeat', [LiveChatController::class, 'heartbeat'])
        ->middleware('throttle:120,1');

    Route::middleware('auth:web,api')->middleware('auth:web,api')->group(function () {
        Route::post('{publicId}/chat', [LiveChatController::class, 'store'])
            ->middleware('throttle:60,1');
        Route::delete('{publicId}/chat/{seq}', [LiveChatController::class, 'destroy']);
        Route::post('{publicId}/ban', [LiveChatController::class, 'ban']);
    });
});

Route::prefix('api')->group(function () {
    Route::get('/v1/web/vmh', [WebPublicController::class, 'viteManifestHash']);
    Route::post('/v1/apps', [AuthController::class, 'registerApp'])->middleware('throttle:20,1,apps');
    Route::get('/v1/config', [WebPublicController::class, 'appConfiguration'])->middleware([OptionalAuth::class, 'throttle:api']);

    Route::get('/v1/web/report-rules', [WebPublicController::class, 'reportTypes']);

    Route::get('/v1/platform/contact', [WebPublicController::class, 'getContactInfo']);
    Route::get('/v1/page/content', [WebPublicController::class, 'getPageContent']);

    Route::get('/v1/accounts/suggested', [AccountController::class, 'getSuggestedAccounts'])->middleware('auth:web,api');
    Route::post('/v1/accounts/suggested/hide', [AccountController::class, 'hideSuggestion'])->middleware('auth:web,api');
    Route::post('/v1/accounts/suggested/unhide', [AccountController::class, 'unhideSuggestion'])->middleware('auth:web,api');

    Route::post('/v1/invite/verify', [AdminInviteController::class, 'verifyInvite']);
    Route::post('/v1/invite/check-username', [AdminInviteController::class, 'checkUsername']);
    Route::post('/v1/invite/register', [AdminInviteController::class, 'register'])->middleware('throttle:3,15');
    Route::post('/v1/invite/verify-age', [AdminInviteController::class, 'verifyAge']);

    // Auth
    Route::post('/v1/auth/2fa/verify', [AuthController::class, 'verifyTwoFactor'])->middleware('throttle:5,1');
    Route::post('/v1/auth/register/email', [UserRegisterVerifyController::class, 'sendEmailVerification'])->middleware('throttle:10,1,register-email');
    Route::post('/v1/auth/register/email/resend', [UserRegisterVerifyController::class, 'resendEmailVerification'])->middleware('throttle:10,1,register-email');
    Route::post('/v1/auth/register/email/verify', [UserRegisterVerifyController::class, 'verifyEmailVerification'])->middleware('throttle:20,1,register-verify');
    Route::post('/v1/auth/register/username', [UserRegisterVerifyController::class, 'claimUsername']);
    Route::post('/v1/auth/register/verify-age', [UserRegisterVerifyController::class, 'verifyAge']);
    Route::post('/v1/auth/verify/email', [EmailVerificationController::class, 'initiate'])->middleware('throttle:10,1');
    Route::post('/v1/auth/verify/email/confirm', [EmailVerificationController::class, 'confirm'])->middleware('throttle:10,1');
    Route::post('/v1/auth/verify/email/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:10,1');
    Route::post('/v1/auth/apple', [AppleAuthController::class, 'handle'])->middleware('throttle:20,1,apple');

    // Studio
    Route::get('/v1/studio/posts', [StudioController::class, 'getPosts'])->middleware('auth:web,api');
    Route::get('/v1/studio/playlist-posts', [StudioController::class, 'getAvailableVideosForPlaylists'])->middleware('auth:web,api');
    Route::post('/v1/studio/upload', [VideoController::class, 'store'])->middleware('auth:web,api');
    Route::post('/v1/studio/duet/upload', [DuetController::class, 'store'])->middleware('auth:web,api');
    Route::get('/v1/studio/playlists/limits', [PlaylistController::class, 'getLimits'])->middleware('auth:web,api');
    Route::post('/v1/studio/playlists/profile-reorder', [PlaylistController::class, 'reorderPlaylistOrder'])->middleware('auth:web,api');
    Route::apiResource('/v1/studio/playlists', PlaylistController::class)->middleware('auth:web,api');
    Route::get('/v1/studio/playlists/{playlist}/videos', [PlaylistController::class, 'videos'])->middleware('auth:web,api');
    Route::post('/v1/studio/playlists/{playlist}/videos', [PlaylistController::class, 'addVideo'])->middleware('auth:web,api');
    Route::post('/v1/studio/playlists/{playlist}/videos/{video}/delete', [PlaylistController::class, 'removeVideo'])->middleware('auth:web,api');
    Route::delete('/v1/studio/playlists/{playlist}/videos/{video}', [PlaylistController::class, 'removeVideo'])->middleware('auth:web,api');
    Route::put('/v1/studio/playlists/{playlist}/reorder', [PlaylistController::class, 'reorder'])->middleware('auth:web,api');
    Route::get('/v1/studio/analytics/views', [StudioAnalyticsController::class, 'videoViews'])->middleware('auth:web,api');
    Route::get('/v1/studio/analytics/comments', [StudioAnalyticsController::class, 'comments'])->middleware('auth:web,api');
    Route::get('/v1/studio/analytics/followers', [StudioAnalyticsController::class, 'newFollowers'])->middleware('auth:web,api');
    Route::get('/v1/studio/analytics/likes', [StudioAnalyticsController::class, 'likes'])->middleware('auth:web,api');
    Route::get('/v1/studio/analytics/shares', [StudioAnalyticsController::class, 'shares'])->middleware('auth:web,api');
    Route::get('/v1/studio/analytics/links', [StudioAnalyticsController::class, 'profileLinks'])->middleware('auth:web,api');
    Route::get('/v1/studio/analytics/summary', [StudioAnalyticsController::class, 'summary'])->middleware('auth:web,api');
    Route::get('/v1/studio/scheduled', [VideoScheduleController::class, 'index'])->middleware('auth:web,api');
    Route::get('/v1/studio/scheduled/count', [VideoScheduleController::class, 'pendingCount'])->middleware('auth:web,api');
    Route::post('/v1/video/schedule/{id}', [VideoScheduleController::class, 'update'])->middleware('auth:web,api');
    Route::delete('/v1/video/schedule/{id}', [VideoScheduleController::class, 'destroy'])->middleware('auth:web,api');
    Route::post('/v1/video/publish/{id}', [VideoScheduleController::class, 'publishNow'])->middleware('auth:web,api');
    Route::post('/v1/studio/posts/{id}/thumbnail', [VideoController::class, 'updateThumbnail'])->middleware('auth:web,api');

    // Search
    Route::get('/v1/search', [SearchController::class, 'search'])->middleware(['auth:web,api', 'throttle:searchV1']);
    Route::post('/v1/search/remote', [SearchController::class, 'remoteLookup'])->middleware(['auth:web,api', 'throttle:searchV1Remote']);
    Route::post('/v1/search/users', [SearchController::class, 'getUsers'])->middleware(['auth:web,api', 'throttle:autocomplete']);
    Route::post('/v1/intents/follow/account', [IntentsController::class, 'getFollowAccount'])->middleware(['auth:web,api', 'throttle:followIntents']);
    Route::get('/v1/search/remote/status', [SearchController::class, 'remoteVideoStatus'])->middleware(['auth:web,api', 'throttle:searchV1Status']);

    // Feeds
    Route::get('/v0/user/self', [AccountController::class, 'selfAccountInfoV0Deprecated'])->middleware('auth:web,api');
    Route::get('/v0/feed/for-you', [FeedController::class, 'getForYouFeedDeprecated'])->middleware('auth:web,api');
    Route::get('/web/feed', [WebPublicController::class, 'getFeed'])->middleware('throttle:api');

    // Web Accounts
    Route::get('/v1/web/account/followers/{id}', [WebPublicController::class, 'accountFollowers'])->middleware('throttle:api');
    Route::get('/v1/web/account/following/{id}', [WebPublicController::class, 'accountFollowing'])->middleware('throttle:api');

    // Accounts
    Route::get('/v1/account/info/self', [AccountController::class, 'selfAccountInfo'])->middleware('auth:web,api');
    Route::get('/v1/account/info/{id}', [AccountController::class, 'getAccountInfo'])->middleware(['auth:web,api', 'throttle:api']);
    Route::get('/v1/account/state/{id}', [AccountController::class, 'getRelationshipState'])->middleware(['auth:web,api', 'throttle:api']);
    Route::get('/v1/account/username/{id}', [WebPublicController::class, 'getAccountInfoByUsername'])->middleware('throttle:profile-username');
    Route::post('/v1/account/block/{id}', [AccountController::class, 'accountBlock'])->middleware('auth:web,api');
    Route::post('/v1/account/unblock/{id}', [AccountController::class, 'accountUnblock'])->middleware('auth:web,api');
    Route::get('/v1/account/followers/{id}', [AccountController::class, 'accountFollowers'])->middleware('auth:web,api');
    Route::get('/v1/account/following/{id}', [AccountController::class, 'accountFollowing'])->middleware('auth:web,api');
    Route::get('/v1/account/friends/{id}', [AccountController::class, 'accountFriends'])->middleware('auth:web,api');
    Route::get('/v1/account/suggested/{id}', [AccountController::class, 'accountSuggestedFollows'])->middleware('auth:web,api');
    Route::post('/v1/account/follow/{id}', [AccountController::class, 'follow'])->middleware('auth:web,api');
    Route::post('/v1/account/unfollow/{id}', [AccountController::class, 'unfollow'])->middleware('auth:web,api');
    Route::post('/v1/account/undo-follow-request/{id}', [AccountController::class, 'undoFollowRequest'])->middleware('auth:web,api');
    Route::get('/v1/account/playlists/{id}', [WebPublicController::class, 'accountPlaylists'])->middleware([OptionalAuth::class]);
    Route::get('/v1/account/videos/likes', [AccountController::class, 'accountVideoLikes'])->middleware('auth:web,api');

    // Playlists
    Route::get('/v1/playlists/{id}/videos', [VideoPlaylistController::class, 'videos'])->middleware([OptionalAuth::class]);
    Route::get('/v1/playlists/{id}', [VideoPlaylistController::class, 'show'])->middleware([OptionalAuth::class]);

    // Bookmarks
    Route::get('/v1/account/favourites', [VideoBookmarkController::class, 'bookmarks'])->middleware('auth:web,api');

    // Notifications
    Route::get('/v1/notifications/system/{id}', [WebPublicController::class, 'getPublicSystemNotification'])->middleware('throttle:api');
    Route::get('/v1/account/notifications/system/{id}', [AccountController::class, 'getSystemNotification'])->middleware('auth:web,api');
    Route::get('/v1/account/notifications', [AccountController::class, 'notifications'])->middleware('auth:web,api');
    Route::get('/v1/account/notifications/count', [AccountController::class, 'notificationUnreadCount'])->middleware('auth:web,api');
    Route::post('/v1/account/notifications/mark-all-read', [AccountController::class, 'markAllNotificationsAsRead'])->middleware('auth:web,api');
    Route::post('/v1/account/notifications/{id}/read', [AccountController::class, 'markNotificationAsRead'])->middleware('auth:web,api');

    // Settings
    Route::get('/v1/account/settings/privacy', [SettingsController::class, 'getPrivacy'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/privacy', [SettingsController::class, 'updatePrivacy'])->middleware('auth:web,api');
    Route::get('/v1/account/settings/birthdate', [SettingsController::class, 'checkBirthdate'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/birthdate', [SettingsController::class, 'setBirthdate'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/bio', [SettingsController::class, 'storeBio'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/profile-bio', [SettingsController::class, 'storeProfileBio'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/update-avatar', [SettingsController::class, 'updateAvatar'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/delete-avatar', [SettingsController::class, 'deleteAvatar'])->middleware('auth:web,api');
    Route::get('/v1/account/settings/security-config', [SettingsController::class, 'securityConfig'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/update-password', [SettingsController::class, 'updatePassword'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/disable-2fa', [SettingsController::class, 'disableTwoFactor'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/setup-2fa', [SettingsController::class, 'setupTwoFactor'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/confirm-2fa', [SettingsController::class, 'confirmTwoFactor'])->middleware('auth:web,api');
    Route::get('/v1/account/settings/total-blocked-accounts', [SettingsController::class, 'totalBlockedAccounts'])->middleware('auth:web,api');
    Route::get('/v1/account/settings/blocked-accounts', [SettingsController::class, 'blockedAccounts'])->middleware('auth:web,api');
    Route::post('/v1/account/settings/blocked-account-search', [SettingsController::class, 'blockedAccountSearch'])->middleware(['auth:web,api', 'throttle:autocomplete']);
    Route::get('/v1/account/settings/email', [EmailChangeController::class, 'getEmailSettings'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/email/update', [EmailChangeController::class, 'changeEmail'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/email/cancel', [EmailChangeController::class, 'cancelEmailChange'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/email/verify', [EmailChangeController::class, 'verifyEmailChange'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/email/resend', [EmailChangeController::class, 'resendEmailChange'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/account/disable', [SettingsController::class, 'confirmDisableAccount'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/account/delete', [SettingsController::class, 'confirmDeleteAccount'])->middleware(['auth:web,api']);
    Route::get('/v1/account/settings/content', [AccountController::class, 'getContentSettings'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/content', [AccountController::class, 'updateContentSettings'])->middleware(['auth:web,api']);
    Route::get('/v1/account/settings/links', [AccountController::class, 'getProfileLinks'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/links/add', [AccountController::class, 'profileLinkStore'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/links/delete/{id}', [AccountController::class, 'removeProfileLink'])->middleware(['auth:web,api']);
    Route::get('/v1/account/settings/push-notifications/status', [AccountController::class, 'getPushNotificationStatus'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/push-notifications/enable', [AccountController::class, 'enablePushNotifications'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/push-notifications/disable', [AccountController::class, 'disablePushNotifications'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/content/embeds', [AccountController::class, 'updateEmbedSettings'])->middleware(['auth:web,api']);

    // App
    Route::post('/v1/app/logout', [AppController::class, 'handleLogout'])->middleware(['auth:web,api']);

    Route::get('/v1/account/settings/dm/status', [AccountController::class, 'getDmStatus'])->middleware(['auth:web,api']);
    Route::get('/v1/account/settings/collab/status', [CollabController::class, 'getSettings'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/collab/update', [CollabController::class, 'updateSettings'])->middleware(['auth:web,api']);

    Route::prefix('v1/collabs')->middleware(['auth:web,api'])->group(function () {
        Route::get('requests', [CollabController::class, 'requests']);
        Route::get('requests/{id}', [CollabController::class, 'show']);
        Route::post('requests/{id}/accept', [CollabController::class, 'accept'])->middleware('throttle:60,1');
        Route::post('requests/{id}/decline', [CollabController::class, 'decline'])->middleware('throttle:60,1');
        Route::post('requests/{id}/leave', [CollabController::class, 'leave'])->middleware('throttle:60,1');
        Route::get('search', [CollabController::class, 'search'])->middleware('throttle:autocomplete');
        Route::post('video/{videoId}/remove', [CollabController::class, 'removeFromVideo'])->middleware('throttle:60,1');
        Route::post('video/{videoId}/discard', [CollabController::class, 'discard'])->middleware('throttle:30,1');
        Route::get('trusted', [CollabController::class, 'trusted']);
        Route::post('trusted/{profileId}', [CollabController::class, 'trust'])->middleware('throttle:60,1');
        Route::post('trusted/{profileId}/delete', [CollabController::class, 'untrust'])->middleware('throttle:60,1');
    });

    Route::get('/v1/account/settings/starter-kits/status', [AccountController::class, 'getStarterKitsStatus'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/dm/update', [AccountController::class, 'updateDmStatus'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/starter-kits/update', [AccountController::class, 'updateStarterKitsStatus'])->middleware(['auth:web,api']);
    Route::get('/v1/account/settings/username', [UsernameController::class, 'show'])->middleware(['auth:web,api']);
    Route::post('/v1/account/settings/username/check', [UsernameController::class, 'check'])->middleware(['auth:web,api', 'throttle:30,1']);
    Route::post('/v1/account/settings/username/update', [UsernameController::class, 'update'])->middleware(['auth:web,api', 'throttle:10,1']);
    Route::post('/v1/starter-kits/compose/search/accounts', [StarterKitController::class, 'accountSearch'])->middleware(['auth:web,api']);
    Route::post('/v1/starter-kits/compose/search/hashtags', [StarterKitController::class, 'hashtagSearch'])->middleware(['auth:web,api']);
    Route::post('/v1/starter-kits/edit/search/accounts/{id}', [StarterKitController::class, 'editKitAccountSearch'])->middleware(['auth:web,api']);

    Route::post('/v1/starter-kits/create', [StarterKitController::class, 'store'])->middleware(['auth:web,api']);
    Route::get('/v1/starter-kits/hashtag/popular', [WebPublicController::class, 'getStarterKitPopularHashtags']);
    Route::get('/v1/starter-kits/hashtag/kits', [WebPublicController::class, 'getKitsByHashtag']);
    Route::get('/v1/starter-kits/my-kits', [StarterKitController::class, 'getMyKits'])->middleware(['auth:web,api']);
    Route::get('/v1/starter-kits/joined-kits', [StarterKitController::class, 'getJoinedKits'])->middleware(['auth:web,api']);
    Route::post('/v1/starter-kits/details/{id}/use', [StarterKitController::class, 'use'])->middleware(['auth:web,api']);
    Route::post('/v1/starter-kits/details/{id}/reuse', [StarterKitController::class, 'reuse'])->middleware(['auth:web,api']);
    Route::get('/v1/starter-kits/details/{id}/used', [StarterKitController::class, 'hasUsedKit'])->middleware(['auth:web,api']);
    Route::get('/v1/starter-kits/details/{id}/accounts', [StarterKitController::class, 'showKitAccounts'])->middleware(['auth:web,api']);
    Route::delete('/v1/starter-kits/details/{id}/accounts/{accountId}', [StarterKitController::class, 'removeAccount'])->middleware(['auth:web,api']);
    Route::get('/v1/starter-kits/details/{id}/membership', [StarterKitController::class, 'checkKitMembership'])->middleware(['auth:web,api']);
    Route::post('/v1/starter-kits/details/{id}/membership/revoke', [StarterKitController::class, 'revokeKitMembership'])->middleware(['auth:web,api']);
    Route::post('/v1/starter-kits/details/{id}/membership', [StarterKitController::class, 'handleKitMembership'])->middleware(['auth:web,api']);
    Route::post('/v1/starter-kits/details/{id}', [StarterKitController::class, 'update'])->middleware(['auth:web,api']);
    Route::get('/v1/starter-kits/details/{id}/pending-changes', [StarterKitController::class, 'getKitPendingChanges'])->middleware(['auth:web,api']);
    Route::delete('/v1/starter-kits/details/{id}', [StarterKitController::class, 'destroy'])->middleware(['auth:web,api']);
    Route::get('/v1/starter-kits/details/{id}', [WebPublicController::class, 'showStarterKit'])->middleware([OptionalAuth::class, 'throttle:api']);
    Route::post('/v1/starter-kits/details/{id}/accounts/add', [StarterKitController::class, 'addAccount'])->middleware(['auth:web,api']);
    Route::get('/v1/starter-kits/config', [WebPublicController::class, 'getStarterKitsConfig']);
    Route::get('/v1/starter-kits/stats', [WebPublicController::class, 'getStarterKitStats']);
    Route::get('/v1/starter-kits/self/config', [StarterKitController::class, 'getSelfConfig']);
    Route::get('/v1/starter-kits/top-creators', [WebPublicController::class, 'getStarterKitTopCreators']);
    Route::get('/v1/starter-kits/popular', [WebPublicController::class, 'getStarterKitPopularKits']);
    Route::get('/v1/starter-kits/latest', [WebPublicController::class, 'getStarterKitLatestKits']);
    Route::get('/v1/starter-kits/browse', [WebPublicController::class, 'getStarterKitsBrowse']);
    Route::post('/v1/starter-kits/details/{id}/icon', [StarterKitController::class, 'uploadIcon'])->middleware(['auth:web,api']);
    Route::delete('/v1/starter-kits/details/{id}/icon', [StarterKitController::class, 'deleteIcon'])->middleware(['auth:web,api']);
    Route::post('/v1/starter-kits/details/{id}/header', [StarterKitController::class, 'uploadHeader'])->middleware(['auth:web,api']);
    Route::delete('/v1/starter-kits/details/{id}/header', [StarterKitController::class, 'deleteHeader'])->middleware(['auth:web,api']);

    // Account Data
    Route::get('/v1/account/data/insights', [AccountDataController::class, 'getDataInsights'])->middleware(['auth:web,api']);
    Route::get('/v1/account/data/settings', [AccountDataController::class, 'getDataSettings'])->middleware(['auth:web,api']);
    Route::put('/v1/account/data/settings', [AccountDataController::class, 'updateDataSettings'])->middleware(['auth:web,api']);
    Route::post('/v1/account/data/export/full', [AccountDataController::class, 'requestFullExport'])->name('export.full')->middleware(['auth:web,api']);
    Route::post('/v1/account/data/export/selective', [AccountDataController::class, 'requestSelectiveExport'])->name('export.selective')->middleware(['auth:web,api']);
    Route::get('/v1/account/data/export/history', [AccountDataController::class, 'getExportHistory'])->name('export.history')->middleware(['auth:web,api']);
    Route::get('/v1/account/data/export/{id}/download', [AccountDataController::class, 'downloadExport'])->name('export.download')->middleware(['auth:web,api']);
    Route::get('/v1/account/sharing/settings', [AccountSettingsController::class, 'getSharingSettings'])->middleware(['auth:web,api']);
    Route::post('/v1/account/sharing/settings', [AccountSettingsController::class, 'updateSharingSettings'])->middleware(['auth:web,api']);
    Route::get('/v1/account/migration', [AccountMigrationController::class, 'show'])->middleware(['auth:web,api']);
    Route::post('/v1/account/migration/aliases', [AccountMigrationController::class, 'addAlias'])->middleware(['auth:web,api', 'throttle:10,1']);
    Route::post('/v1/account/migration/aliases/remove', [AccountMigrationController::class, 'removeAlias'])->middleware(['auth:web,api', 'throttle:10,1']);
    Route::post('/v1/account/migration/start', [AccountMigrationController::class, 'start'])->middleware(['auth:web,api', 'throttle:5,1']);
    Route::post('/v1/account/migration/cancel', [AccountMigrationController::class, 'cancel'])->middleware(['auth:web,api', 'throttle:10,1']);
    Route::post('/v1/account/migration/finalize', [AccountMigrationController::class, 'finalize'])->middleware(['auth:web,api', 'throttle:10,1']);

    // Account Feeds
    Route::get('/v1/feed/account/self', [FeedController::class, 'selfAccountFeed'])->middleware('auth:web,api');
    Route::get('/v1/feed/account/{id}/cursor', [FeedController::class, 'getAccountFeedWithCursor'])->middleware(['auth:web,api', 'throttle:api']);
    Route::get('/v1/feed/account/{id}', [WebPublicController::class, 'getAccountFeed'])->middleware([OptionalAuth::class, 'throttle:api']);

    // Explore Feed
    Route::get('/v1/explore/tags', [ExploreController::class, 'getTrendingTags'])->middleware('throttle:api');
    Route::get('/v1/explore/tag-feed/{id}', [ExploreController::class, 'getTagFeed'])->middleware('throttle:api');

    Route::get('/v1/tags/video/{id}', [WebPublicController::class, 'getVideoTags'])->middleware('throttle:api');

    // Global Feeds
    // Note: the for-you feed will be deprecated in a future release, in favour of the local feed
    Route::get('/v1/feed/for-you', [FeedController::class, 'getForYouFeed'])->middleware('auth:web,api');
    Route::get('/v1/feed/local', [FeedController::class, 'getForYouFeed'])->middleware('auth:web,api');
    Route::get('/v1/feed/following', [FeedController::class, 'getFollowingFeed'])->middleware('auth:web,api');

    Route::get('/v0/feed/recommended', [ForYouFeedController::class, 'index'])->middleware('auth:web,api');
    Route::post('/v0/feed/recommended/impression', [ForYouFeedController::class, 'recordImpression'])->middleware('auth:web,api');
    Route::post('/v0/feed/recommended/feedback', [ForYouFeedController::class, 'recordFeedback'])->middleware('auth:web,api');
    Route::delete('/v0/feed/recommended/feedback/{videoId}', [ForYouFeedController::class, 'removeFeedback'])->middleware('auth:web,api');

    // Video Comments
    Route::post('/v1/comments/like/{vid}/{id}', [VideoController::class, 'storeCommentLike'])->middleware('auth:web,api');
    Route::post('/v1/comments/like/{vid}/{pid}/{id}', [VideoController::class, 'storeCommentReplyLike'])->middleware('auth:web,api');
    Route::post('/v1/comments/unlike/{vid}/{pid}/{id}', [VideoController::class, 'storeCommentReplyUnlike'])->middleware('auth:web,api');
    Route::post('/v1/comments/unlike/{vid}/{id}', [VideoController::class, 'storeCommentUnlike'])->middleware('auth:web,api');
    Route::post('/v1/comments/delete/{vid}/{id}', [VideoController::class, 'deleteComment'])->middleware('auth:web,api');
    Route::post('/v1/comments/delete/{vid}/{pid}/{id}', [VideoController::class, 'deleteCommentReply'])->middleware('auth:web,api');
    Route::post('/v1/comments/hide/{vid}/{id}', [VideoController::class, 'hideComment'])->middleware('auth:web,api');
    Route::post('/v1/comments/hide/{vid}/{pid}/{id}', [VideoController::class, 'hideCommentReply'])->middleware('auth:web,api');
    Route::post('/v1/comments/unhide/{vid}/{id}', [VideoController::class, 'unhideComment'])->middleware('auth:web,api');
    Route::get('/v1/comments/history/{vid}/{cid}', [VideoController::class, 'showCommentsHistory'])->middleware('auth:web,api');
    Route::get('/v1/comments/history/{vid}/{cid}/{id}', [VideoController::class, 'showCommentReplyHistory'])->middleware('auth:web,api');
    Route::post('/v1/video/comments/reply/edit/{id}', [VideoController::class, 'storeCommentReplyUpdate'])->middleware('auth:web,api');
    Route::post('/v1/video/comments/edit/{id}', [VideoController::class, 'storeCommentUpdate'])->middleware('auth:web,api');
    Route::post('/v1/video/comments/{id}', [VideoController::class, 'storeComment'])->middleware('auth:web,api');
    Route::post('/v1/video/comments/{id}/media', [VideoController::class, 'storeCommentMedia'])->middleware('auth:web,api');
    Route::get('/v1/video/comments/{id}', [WebPublicController::class, 'comments'])->middleware([OptionalAuth::class, 'throttle:api']);
    Route::get('/v1/video/comments/{vid}/hidden', [VideoController::class, 'showHiddenComments'])->middleware('auth:web,api');
    Route::get('/v1/video/comments/{vid}/replies', [WebPublicController::class, 'commentsThread'])->middleware([OptionalAuth::class, 'throttle:api']);
    Route::post('/v1/video/repost/{id}', [VideoController::class, 'repost'])->middleware('auth:web,api');
    Route::post('/v1/video/unrepost/{id}', [VideoController::class, 'unrepost'])->middleware('auth:web,api');
    Route::get('/v1/video/comments/{videoId}/comment/{commentId}', [WebPublicController::class, 'getCommentById'])->middleware([OptionalAuth::class, 'throttle:api']);
    Route::get('/v1/video/comments/{videoId}/comment/{commentId}/video-replies', [CommentVideoReplyController::class, 'index'])->middleware([OptionalAuth::class, 'throttle:api']);
    Route::get('/v1/video/comments/{videoId}/reply/{replyId}', [WebPublicController::class, 'getReplyById'])->middleware([OptionalAuth::class, 'throttle:api']);

    // Videos
    Route::post('/v1/video/edit/{id}', [VideoController::class, 'update'])->middleware('auth:web,api');
    Route::post('/v1/video/delete/{id}', [VideoController::class, 'destroy'])->middleware('auth:web,api');
    Route::post('/v1/video/like/{id}', [VideoController::class, 'like'])->middleware('auth:web,api');
    Route::post('/v1/video/unlike/{id}', [VideoController::class, 'unlike'])->middleware('auth:web,api');
    Route::post('/v1/video/bookmark/{id}', [VideoController::class, 'bookmark'])->middleware('auth:web,api');
    Route::post('/v1/video/unbookmark/{id}', [VideoController::class, 'unbookmark'])->middleware('auth:web,api');
    Route::get('/v1/video/history/{id}', [VideoController::class, 'showVideoHistory'])->middleware('throttle:api');
    Route::get('/v1/video/likes/{id}', [VideoController::class, 'showVideoLikes'])->middleware('auth:web,api');
    Route::get('/v1/video/shares/{id}', [VideoController::class, 'showVideoShares'])->middleware('auth:web,api');
    Route::get('/v1/video/{id}', [WebPublicController::class, 'showVideo'])->middleware([OptionalAuth::class, 'throttle:api']);

    // Sounds
    Route::get('/v1/sounds/details/{id}', [VideoSoundController::class, 'getSoundDetails'])->middleware('auth:web,api');
    Route::get('/v1/sounds/feed/{id}', [VideoSoundController::class, 'getSoundFeed'])->middleware('auth:web,api');

    // Autocomplete
    Route::get('/v1/autocomplete/tags', [VideoController::class, 'showAutocompleteTags'])->middleware(['auth:web,api', 'throttle:autocomplete']);
    Route::get('/v1/autocomplete/accounts', [VideoController::class, 'showAutocompleteAccounts'])->middleware(['auth:web,api', 'throttle:autocomplete']);

    // Languages
    Route::get('/v1/i18n/list', [WebPublicController::class, 'getLanguagesList']);

    // Reports
    Route::post('/v1/report', [ReportController::class, 'store'])->middleware(['auth:web,api', 'throttle:api']);

    // App Preferences
    Route::get('/v1/app/preferences', [UserPreferencesController::class, 'show'])->middleware(['auth:web,api']);
    Route::post('/v1/app/preferences', [UserPreferencesController::class, 'update'])->middleware(['auth:web,api']);

    Route::get('/v2026.3/pmt/{tokenId}', [PrivateMediaTokenController::class, 'show'])->name('media.private.show')->middleware(['auth:web,api']);

    // Curated Onboarding
    Route::get('/v1/onboarding/config', [CuratedOnboardingController::class, 'config']);
    Route::prefix('/v1/onboarding')->group(function () {
        Route::post('apply', [CuratedOnboardingController::class, 'apply'])->middleware(['throttle:curated-apply']);
        Route::post('verify-email', [CuratedOnboardingController::class, 'verifyEmail'])->middleware(['throttle:3,1']);
        Route::post('verify-invite', [CuratedOnboardingController::class, 'verifyInvite'])->middleware(['throttle:3,1']);
        Route::post('username-check', [CuratedOnboardingController::class, 'usernameCheck'])->middleware(['throttle:20,1']);
        Route::post('complete', [CuratedOnboardingController::class, 'completeOnboarding'])->middleware(['throttle:3,1']);
    });

    Route::prefix('v1/dm')->group(function () {
        Route::get('/suggested-recipients', [DmConversationController::class, 'suggested'])->middleware(['auth:web,api']);
        Route::get('/conversations', [DmConversationController::class, 'index'])->middleware(['auth:web,api']);
        Route::post('/conversations/lookup', [ConversationLookupController::class, 'lookupOrCreate'])->middleware(['auth:web,api']);
        Route::get('/conversations/{id}', [DmConversationController::class, 'show'])->middleware(['auth:web,api']);
        Route::post('/conversations/{id}/read', [DmConversationController::class, 'read'])->middleware(['auth:web,api']);
        Route::post('/conversations/{id}/accept', [DmConversationController::class, 'accept'])->middleware(['auth:web,api']);
        Route::post('/conversations/{id}/decline', [DmConversationController::class, 'decline'])->middleware(['auth:web,api']);
        Route::post('/conversations/{id}/mute', [DmConversationController::class, 'mute'])->middleware(['auth:web,api']);
        Route::post('/conversations/{id}/unmute', [DmConversationController::class, 'unmute'])->middleware(['auth:web,api']);
        Route::post('/conversations/{id}/hide', [DmConversationController::class, 'hide'])->middleware(['auth:web,api']);
        Route::post('/conversations/{id}/unhide', [DmConversationController::class, 'unhide'])->middleware(['auth:web,api']);
        Route::post('/search', [DmConversationController::class, 'search'])->middleware(['auth:web,api']);

        Route::get('/conversations/{id}/messages', [DmMessageController::class, 'index'])->middleware(['auth:web,api']);
        Route::post('/messages', [DmMessageController::class, 'store'])->middleware(['auth:web,api']);
        Route::post('/messages/media', [DmMessageController::class, 'storeMedia'])->middleware(['auth:web,api']);
        Route::delete('/messages/{id}', [DmMessageController::class, 'destroy'])->middleware(['auth:web,api']);

        Route::post('/groups', [DmGroupController::class, 'store'])->middleware(['auth:web,api']);
        Route::post('/conversations/{id}/participants', [DmGroupController::class, 'addParticipants'])->middleware(['auth:web,api']);
        Route::post('/conversations/{id}/leave', [DmGroupController::class, 'leave'])->middleware(['auth:web,api']);
    });

    // Admin
    Route::prefix('/v1/admin')->middleware(['auth:web,api', AdminOnlyAccess::class])->group(function () {

        Route::middleware(['auth:web,api'])->group(function () {
            Route::get('pages', [PageController::class, 'index']);
            Route::post('pages', [PageController::class, 'store']);
            Route::get('pages/{id}', [PageController::class, 'show']);
            Route::put('pages/{id}', [PageController::class, 'update']);
            Route::delete('pages/{id}', [PageController::class, 'destroy']);
        });

        Route::prefix('curated-applications')
            ->middleware(['auth:web,api', AdminOnlyAccess::class])
            ->group(function () {
                Route::get('/', [AdminCuratedApplicationController::class, 'index']);
                Route::get('stats', [AdminCuratedApplicationController::class, 'stats']);
                Route::get('{application}', [AdminCuratedApplicationController::class, 'show']);
                Route::post('{application}/delete', [AdminCuratedApplicationController::class, 'deleteApplication']);
                Route::post('{application}/delete-note/{noteId}', [AdminCuratedApplicationController::class, 'deleteNote']);
                Route::post('{application}/approve', [AdminCuratedApplicationController::class, 'approve']);
                Route::post('{application}/force-approve', [AdminCuratedApplicationController::class, 'forceApprove']);
                Route::post('{application}/reject', [AdminCuratedApplicationController::class, 'reject']);
                Route::post('{application}/notes', [AdminCuratedApplicationController::class, 'addNote']);
                Route::post('bulk-approve', [AdminCuratedApplicationController::class, 'bulkApprove']);
                Route::post('bulk-reject', [AdminCuratedApplicationController::class, 'bulkReject']);
            });

        Route::prefix('curated-onboarding/settings')
            ->middleware(['auth:web,api', AdminOnlyAccess::class])
            ->group(function () {
                Route::get('/', [AdminCuratedSettingsController::class, 'show']);
                Route::put('/', [AdminCuratedSettingsController::class, 'update']);

                Route::post('questions', [AdminCuratedSettingsController::class, 'addQuestion']);
                Route::put('questions/reorder', [AdminCuratedSettingsController::class, 'reorderQuestions']);
                Route::put('questions/{questionId}', [AdminCuratedSettingsController::class, 'updateQuestion']);
                Route::delete('questions/{questionId}', [AdminCuratedSettingsController::class, 'deleteQuestion']);
                Route::post('/rejection-reasons', [AdminCuratedSettingsController::class, 'addRejectionReason']);
                Route::put('/rejection-reasons/reorder', [AdminCuratedSettingsController::class, 'reorderRejectionReasons']);
                Route::put('/rejection-reasons/{reasonId}', [AdminCuratedSettingsController::class, 'updateRejectionReason']);
                Route::delete('/rejection-reasons/{reasonId}', [AdminCuratedSettingsController::class, 'deleteRejectionReason']);
            });
        Route::get('/dashboard/config', [AdminDashboardController::class, 'adminConfig']);
        Route::get('/dashboard/stats', [AdminDashboardController::class, 'index']);
        Route::get('/version-check', [AdminController::class, 'versionCheck'])->middleware('auth:web,api');
        Route::get('/reports-count', [AdminController::class, 'reportCount'])->middleware('auth:web,api');
        Route::get('/videos', [AdminController::class, 'videos'])->middleware('auth:web,api');
        Route::get('/comments', [AdminController::class, 'comments'])->middleware('auth:web,api');
        Route::get('/comment/{id}/replies', [AdminController::class, 'getCommentReplies'])->middleware('auth:web,api');
        Route::get('/comment/{id}', [AdminController::class, 'getComment'])->middleware('auth:web,api');
        Route::get('/replies', [AdminController::class, 'replies'])->middleware('auth:web,api');
        Route::post('/replies/{id}/delete', [AdminController::class, 'videoReplyDelete'])->middleware('auth:web,api');
        Route::post('/replies/{id}/hide', [AdminController::class, 'videoReplyHide'])->middleware('auth:web,api');
        Route::post('/replies/{id}/unhide', [AdminController::class, 'videoReplyUnhide'])->middleware('auth:web,api');
        Route::get('/videos/{id}/admin-auditlog', [AdminController::class, 'videoAuditLog'])->middleware('auth:web,api');
        Route::get('/videos/{id}/comments', [AdminController::class, 'videoCommentsShow'])->middleware('auth:web,api');
        Route::post('/comments/{id}/delete', [AdminController::class, 'videoCommentsDelete'])->middleware('auth:web,api');
        Route::post('/comments/{id}/hide', [AdminController::class, 'videoCommentsHide'])->middleware('auth:web,api');
        Route::post('/comments/{id}/unhide', [AdminController::class, 'videoCommentsUnhide'])->middleware('auth:web,api');
        Route::post('/videos/{id}/moderate', [AdminController::class, 'videoModerate'])->middleware('auth:web,api');
        Route::get('/video/{id}', [AdminController::class, 'videoShow'])->middleware('auth:web,api');
        Route::get('/profiles', [AdminController::class, 'profiles'])->middleware('auth:web,api');
        Route::post('/playlists/{id}/delete', [AdminController::class, 'playlistDelete'])->middleware('auth:web,api');
        Route::get('/playlists/{id}/videos', [AdminController::class, 'playlistShowVideos'])->middleware('auth:web,api');
        Route::get('/playlists/{id}', [AdminController::class, 'playlistShow'])->middleware('auth:web,api');
        Route::get('/playlists', [AdminController::class, 'playlists'])->middleware('auth:web,api');
        Route::get('/hashtags', [AdminController::class, 'hashtags'])->middleware('auth:web,api');
        Route::get('/hashtag/{id}', [AdminController::class, 'getHashtag'])->middleware('auth:web,api');
        Route::post('/hashtags/{id}/update', [AdminController::class, 'hashtagsUpdate'])->middleware('auth:web,api');
        Route::get('/reports', [AdminController::class, 'reports'])->middleware('auth:web,api');
        Route::get('/reports/{id}', [AdminController::class, 'reportShow'])->middleware('auth:web,api');
        Route::post('/reports/{id}/update-admin-notes', [AdminController::class, 'reportUpdateAdminNotes'])->middleware('auth:web,api');
        Route::post('/reports/{id}/mark-nsfw', [AdminController::class, 'reportUpdateMarkAsNsfw'])->middleware('auth:web,api');
        Route::post('/reports/{id}/comment-delete', [AdminController::class, 'reportDeleteComment'])->middleware('auth:web,api');
        Route::post('/reports/{id}/comment-reply-delete', [AdminController::class, 'reportDeleteCommentReply'])->middleware('auth:web,api');
        Route::post('/reports/{id}/dismiss', [AdminController::class, 'reportDismiss'])->middleware('auth:web,api');
        Route::post('/reports/{id}/dismiss-all-by-account', [AdminController::class, 'reportDismissAllByAccount'])->middleware('auth:web,api');
        Route::post('/reports/{id}/mark-as-ai', [AdminController::class, 'reportMarkAsAi'])->middleware('auth:web,api');
        Route::post('/reports/{id}/mark-as-ad', [AdminController::class, 'reportMarkAsAd'])->middleware('auth:web,api');
        Route::post('/reports/{id}/mark-as-ai-and-ad', [AdminController::class, 'reportMarkAsAiAndAd'])->middleware('auth:web,api');
        Route::post('/reports/{id}/video-delete', [AdminController::class, 'reportDeleteVideo'])->middleware('auth:web,api');
        Route::get('/conversations/{id}/messages', [AdminController::class, 'conversationMessages'])->middleware('auth:web,api');
        Route::get('/conversations/{id}', [AdminController::class, 'conversationShow'])->middleware('auth:web,api');
        Route::get('/profiles/{id}', [AdminController::class, 'profileShow'])->middleware('auth:web,api');
        Route::get('/profiles/{id}/videos', [AdminController::class, 'profileVideos'])->middleware('auth:web,api');
        Route::get('/profiles/{id}/conversations', [AdminController::class, 'profileConversations'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/mod-permissions', [AdminController::class, 'profileModPermissionUpdate'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/permissions', [AdminController::class, 'profilePermissionUpdate'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/admin_note', [AdminController::class, 'profileAdminNoteUpdate'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/suspend', [AdminController::class, 'profileSuspend'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/unsuspend', [AdminController::class, 'profileUnsuspend'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/delete', [AdminController::class, 'profileDelete'])->middleware(['auth:web,api', 'throttle:30,1']);
        Route::get('/profiles/{id}/admin-auditlog', [AdminController::class, 'profileAuditLog'])->middleware('auth:web,api');
        Route::get('/profiles/{id}/user-auditlog', [AdminController::class, 'profileUserAuditLog'])->middleware('auth:web,api');
        Route::get('/profiles/{id}/username-history', [AdminUsernameController::class, 'profileHistory'])->middleware('auth:web,api');
        Route::get('/usernames/lookup', [AdminUsernameController::class, 'lookup'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/toggle-email-verify', [AdminController::class, 'profileToggleEmailVerify'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/avatar-delete', [AdminController::class, 'profileDeleteAvatar'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/2fa-disable', [AdminController::class, 'profileDisableTwoFactorAuth'])->middleware('auth:web,api');
        Route::post('/profiles/{id}/send-email', [AdminController::class, 'profileAdminSendEmail'])->middleware(['auth:web,api', 'throttle:30,1']);
        Route::post('/profiles/{id}/reset-password', [AdminController::class, 'profileAdminResetPassword'])->middleware(['auth:web,api', 'throttle:10,1']);
        Route::post('/profiles/{id}/delete-all-comments', [AdminController::class, 'profileDeleteAllComments'])->middleware(['auth:web,api']);
        Route::post('/profiles/{id}/revoke-all-sessions', [AdminController::class, 'profileRevokeAllSessions'])->middleware(['auth:web,api']);
        Route::get('/settings', [AdminSettingsController::class, 'index'])->middleware('auth:web,api');
        Route::put('/settings', [AdminSettingsController::class, 'update'])->middleware('auth:web,api');
        Route::post('/settings/update-logo', [AdminSettingsController::class, 'updateLogo'])->middleware('auth:web,api');
        Route::post('/settings/delete-logo', [AdminSettingsController::class, 'deleteLogo'])->middleware('auth:web,api');
        Route::post('/settings/recheck-redis-bf-support', [AdminSettingsController::class, 'recheckRedisBloomFilterSupport'])->middleware('auth:web,api');

        Route::get('/relays', [AdminRelayController::class, 'index'])->middleware('auth:web,api');
        Route::post('/relays', [AdminRelayController::class, 'store'])->middleware('auth:web,api');
        Route::put('/relays/{relay}', [AdminRelayController::class, 'update'])->middleware('auth:web,api');
        Route::delete('/relays/{relay}', [AdminRelayController::class, 'destroy'])->middleware('auth:web,api');
        Route::post('/relays/{relay}/enable', [AdminRelayController::class, 'enable'])->middleware('auth:web,api');
        Route::post('/relays/{relay}/disable', [AdminRelayController::class, 'disable'])->middleware('auth:web,api');
        Route::get('/relays/stats', [AdminRelayController::class, 'stats'])->middleware('auth:web,api');

        Route::get('/instances', [AdminController::class, 'instances'])->middleware('auth:web,api');
        Route::get('/instances/stats', [AdminController::class, 'instanceStats'])->middleware('auth:web,api');
        Route::get('/instances/manage/stats', [AdminController::class, 'instanceAdvancedStats'])->middleware('auth:web,api');
        Route::post('/instances/manage/toggle-by-software', [AdminController::class, 'manageInstanceToggleBySoftware'])->middleware('auth:web,api');
        Route::post('/instances/manage/toggle-by-domains', [AdminController::class, 'manageInstanceToggleByDomains'])->middleware('auth:web,api');
        Route::post('/instances/create', [AdminController::class, 'instanceCreate'])->middleware('auth:web,api');
        Route::post('/instances/bulk-create', [AdminController::class, 'instanceBulkCreate'])->middleware('auth:web,api');
        Route::get('/instances/{id}', [AdminController::class, 'instanceShow'])->middleware('auth:web,api');
        Route::get('/instances/{id}/users', [AdminController::class, 'instanceShowUsers'])->middleware('auth:web,api');
        Route::get('/instances/{id}/videos', [AdminController::class, 'instanceShowVideos'])->middleware('auth:web,api');
        Route::get('/instances/{id}/comments', [AdminController::class, 'instanceShowComments'])->middleware('auth:web,api');
        Route::post('/instances/{id}/update-admin-notes', [AdminController::class, 'updateInstanceAdminNotes'])->middleware('auth:web,api');
        Route::post('/instances/{id}/settings', [AdminController::class, 'updateInstanceSettings'])->middleware('auth:web,api');
        Route::get('/instances/{id}/reports', [AdminController::class, 'showInstanceReports'])->middleware('auth:web,api');
        Route::post('/instances/{id}/refresh', [AdminController::class, 'updateInstanceRefreshData'])->middleware('auth:web,api');
        Route::post('/instances/{id}/suspend', [AdminController::class, 'instanceSuspend'])->middleware('auth:web,api');
        Route::post('/instances/{id}/activate', [AdminController::class, 'instanceActivate'])->middleware('auth:web,api');
        Route::get('/invites', [AdminController::class, 'getAdminInvites'])->middleware('auth:web,api');
        Route::post('/invites/create', [AdminController::class, 'storeAdminInvite'])->middleware('auth:web,api');
        Route::get('/invites/show/{id}', [AdminController::class, 'showAdminInvite'])->middleware('auth:web,api');
        Route::post('/invites/delete/{id}', [AdminController::class, 'deleteAdminInvite'])->middleware('auth:web,api');
        Route::post('/invites/update/{id}', [AdminController::class, 'updateAdminInvite'])->middleware('auth:web,api');
        Route::get('/starterkits', [AdminController::class, 'starterKits'])->middleware('auth:web,api');
        Route::get('/starterkits/{id}', [AdminController::class, 'starterKitsShow'])->middleware('auth:web,api');
        Route::get('/starterkits/{id}/history', [AdminController::class, 'starterKitHistory'])->middleware('auth:web,api');
        Route::post('/starterkits/{id}/update', [AdminController::class, 'starterKitsUpdate'])->middleware('auth:web,api');
        Route::post('/starterkits/{id}/moderate', [AdminController::class, 'starterKitsModerate'])->middleware('auth:web,api');
        Route::post('/starterkits/{id}/moderate-media', [AdminController::class, 'starterKitsModerateMedia'])->middleware('auth:web,api');
        Route::get('/starter-kits/pending-changes', [AdminController::class, 'starterKitsReview'])->middleware('auth:web,api');
        Route::get('/starter-kits/pending-changes/{changeset}', [AdminController::class, 'starterKitsReviewShow'])->middleware('auth:web,api');
        Route::post('/starter-kits/pending-changes/{changeset}/fields/{field}/approve', [AdminController::class, 'starterKitsReviewApproveField'])->middleware('auth:web,api');
        Route::post('/starter-kits/pending-changes/{changeset}/fields/{field}/reject', [AdminController::class, 'starterKitsReviewRejectField'])->middleware('auth:web,api');
        Route::get('/blocked-terms', [AdminController::class, 'blockedTerms']);
        Route::get('/blocked-terms/counts', [AdminController::class, 'blockedTermsCounts']);
        Route::get('/blocked-terms/export', [AdminController::class, 'blockedTermsExport']);
        Route::post('/blocked-terms', [AdminController::class, 'blockedTermsStore']);
        Route::put('/blocked-terms/{blockedTerm}', [AdminController::class, 'blockedTermsUpdate']);
        Route::post('/blocked-terms/delete-all', [AdminController::class, 'blockedTermsDeleteAll']);
        Route::delete('/blocked-terms/delete-term/{blockedTerm}', [AdminController::class, 'blockedTermsDestroy']);
        Route::post('/blocked-terms/bulk-import', [AdminController::class, 'blockedTermsBulkImport']);
        Route::post('/blocked-terms/test', [AdminController::class, 'blockedTermsTest']);
        Route::post('/blocked-terms/flush-cache', [AdminController::class, 'blockedTermsBulkFlushCache']);
        Route::get('/access-rules', [AdminAccessRuleController::class, 'index']);
        Route::get('/access-rules/counts', [AdminAccessRuleController::class, 'counts']);
        Route::get('/access-rules/suspended', [AdminAccessRuleController::class, 'suspended']);
        Route::post('/access-rules/preview', [AdminAccessRuleController::class, 'preview'])->middleware('throttle:90,1');
        Route::post('/access-rules/match-counts', [AdminAccessRuleController::class, 'matchCounts'])->middleware('throttle:60,1');
        Route::post('/access-rules/ban-preview', [AdminAccessRuleController::class, 'banPreview']);
        Route::post('/access-rules/ban-and-delete', [AdminAccessRuleController::class, 'banAndDelete'])->middleware('throttle:30,1');
        Route::post('/access-rules', [AdminAccessRuleController::class, 'store']);
        Route::put('/access-rules/{accessRule}', [AdminAccessRuleController::class, 'update'])->whereNumber('accessRule');
        Route::delete('/access-rules/{accessRule}', [AdminAccessRuleController::class, 'destroy'])->whereNumber('accessRule');
        Route::get('/access-rules/{accessRule}/matches', [AdminAccessRuleController::class, 'matches'])->whereNumber('accessRule');
        Route::post('/access-rules/{accessRule}/purge', [AdminAccessRuleController::class, 'purge'])->whereNumber('accessRule')->middleware('throttle:30,1');
        Route::get('/migrations', [AdminMigrationController::class, 'index']);
        Route::get('/migrations/stats', [AdminMigrationController::class, 'stats']);
        Route::get('/migrations/settings', [AdminMigrationController::class, 'getSettings']);
        Route::post('/migrations/settings', [AdminMigrationController::class, 'updateSettings']);
        Route::get('/migrations/{uuid}', [AdminMigrationController::class, 'show'])->whereUuid('uuid');
        Route::get('/migrations/{uuid}/items', [AdminMigrationController::class, 'items'])->whereUuid('uuid');
        Route::post('/migrations/{uuid}/cancel', [AdminMigrationController::class, 'cancel'])->whereUuid('uuid');
    });

    Route::any('{any}', [WebPublicController::class, 'apiCatchAll'])->where('any', '.*');
});

Route::prefix('/ap/migrations')->middleware([MigrationSignedFetch::class, 'throttle:240,1'])->group(function () {
    Route::get('{uuid}', [MigrationObjectController::class, 'show'])->whereUuid('uuid');
    Route::get('{uuid}/manifest', [MigrationObjectController::class, 'manifest'])->whereUuid('uuid');
    Route::get('{uuid}/map', [MigrationObjectController::class, 'map'])->whereUuid('uuid');
});

Route::prefix('/ap')->middleware([AuthorizedFetch::class])->group(function () {
    Route::get('actor', [InstanceActorController::class, 'show'])->middleware(FederationEnabled::class);
    Route::post('inbox', [SharedInboxController::class, 'sharedInbox']);
    Route::post('actor/inbox', [SharedInboxController::class, 'sharedInbox']);
    Route::get('actor/outbox', [InstanceActorController::class, 'outbox'])->middleware(FederationEnabled::class);
    Route::get('users/{actor}', [ActorController::class, 'show'])->middleware(AuthorizedFetch::class);
    Route::post('users/{actor}/inbox', [InboxController::class, 'userInbox']);
    Route::get('users/{actor}/outbox', [ActorController::class, 'outbox'])->middleware(AuthorizedFetch::class);
    Route::get('users/{actor}/followers', [ActorController::class, 'followers'])->middleware(AuthorizedFetch::class);
    Route::get('users/{actor}/following', [ActorController::class, 'following'])->middleware(AuthorizedFetch::class);
    Route::get('users/{actor}/video/{id}', [ObjectController::class, 'showVideoObject'])->middleware(AuthorizedFetch::class);
    Route::get('users/{actor}/video/{id}/likes', [ObjectController::class, 'showVideoObjectLikes'])->middleware(AuthorizedFetch::class);
    Route::get('users/{actor}/video/{id}/shares', [ObjectController::class, 'showVideoObjectShares'])->middleware(AuthorizedFetch::class);
    Route::get('users/{actor}/comment/{id}', [ObjectController::class, 'showCommentObject'])->middleware(AuthorizedFetch::class);
    Route::get('users/{actor}/reply/{id}', [ObjectController::class, 'showReplyObject'])->middleware(AuthorizedFetch::class);
    Route::get('kit/{id}', [ObjectController::class, 'showStarterKit'])->middleware(AuthorizedFetch::class);
    Route::get('kit/{kit}/items/{pid}', [ObjectController::class, 'showStarterKitAccountItem'])->middleware(AuthorizedFetch::class);
    Route::get('kit/{kit}/attestation/{id}', [ObjectController::class, 'showStarterKitAccountAttestation'])->middleware(AuthorizedFetch::class);
    Route::get('users/{profileId}/quote_authorizations/{authId}', [ObjectController::class, 'getQuoteAuthorization'])->middleware(AuthorizedFetch::class);
    Route::get('users/{profileId}/coauthor_authorizations/{collabId}', [ObjectController::class, 'getCoauthorAuthorization'])->middleware(AuthorizedFetch::class);
});
