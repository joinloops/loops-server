<?php

namespace App\Http\Controllers;

use App\Models\AdminSetting;
use App\Models\User;
use App\Services\AccessRuleService;
use App\Services\AccountDeletionService;
use App\Services\AccountService;
use App\Services\AppleAuthService;
use App\Services\StarterKitService;
use Dedoc\Scramble\Attributes\ExcludeAllRoutesFromDocs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

#[ExcludeAllRoutesFromDocs]
class AppleAuthController extends Controller
{
    public function handle(Request $request)
    {
        abort_unless(config('services.apple.bundle_id') && config('services.apple.team_id') && config('services.apple.key_id'), 404);

        $request->validate([
            'identity_token' => 'required|string',
            'user_id' => 'required|string',
        ]);

        $payload = $this->verifyAppleToken($request->identity_token);

        if (! $payload || $payload['sub'] !== $request->user_id) {
            return response()->json(['error' => 'Invalid token'], 401);
        }

        $appleId = $payload['sub'];
        $email = $this->verifiedEmail($payload);

        $user = User::where('apple_id', $appleId)->first();

        abort_if($user && $user->status === 6, 403, 'Your account has been suspended');

        if (! $user && $email) {
            $user = User::where('email', $email)->first();

            abort_if($user && $user->status === 6, 403, 'Your account has been suspended');

            if ($user && ($user->apple_id || ! $user->email_verified_at)) {
                return response()->json(['error' => 'An account with this email already exists. Please sign in with your username and password instead.'], 403);
            }
        }

        if ($user && $user->has_2fa) {
            return response()->json(['error' => 'This account uses two-factor authentication. Please sign in with your username and password instead.'], 403);
        }

        abort_if($user && app(AccountDeletionService::class)->isLocked($user), 403, 'This account has been deleted');

        $denial = app(AccessRuleService::class)->denial(
            $request->ip(),
            $user ? AccessRuleService::CONTEXT_LOGIN : AccessRuleService::CONTEXT_REGISTER,
            $user ? $user->email : $email
        );

        if ($denial) {
            return response()->json(['error' => $denial['message']], 403);
        }

        if ($user && ! $user->apple_id) {
            $user->update(['apple_id' => $appleId]);
        }

        if ($user && in_array($user->status, [7, 8])) {
            $this->onboardDeactivatedAccount($user);
        }

        if (! $user && AdminSetting::where('key', 'general.openRegistration')->whereRaw("JSON_EXTRACT(value, '$') = false")->exists()) {
            return response()->json(['error' => 'Registration is closed, please try again later'], 401);
        }

        if (! $user && ! $email) {
            return response()->json(['error' => 'Your Apple ID did not share a verified email address'], 422);
        }

        do {
            $username = 'appleuser'.strtolower(Str::random(12));
        } while (User::where('username', $username)->exists());

        if (! $user) {
            $user = User::create([
                'username' => $username,
                'apple_id' => $appleId,
                'email' => $email,
                'name' => $this->formatName($request->full_name) ?? $username,
                'password' => 'app_placeholder_'.Str::random(30),
                'register_ip' => request()->ip(),
                'last_ip' => request()->ip(),
                'email_verified_at' => now(),
                'register_source' => 'SignInWithApple',
            ]);
        }

        if (! $user->apple_refresh_token && $request->authorization_code) {
            $user->update([
                'apple_refresh_token' => $this->exchangeForRefreshToken($request->authorization_code),
            ]);
        }

        return response()->json([
            'token' => $user->createToken('Loops for iOS')->accessToken,
            'user' => $user,
        ]);
    }

    private function verifiedEmail(array $payload): ?string
    {
        $email = $payload['email'] ?? null;

        if (! is_string($email) || $email === '') {
            return null;
        }

        return filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) ? $email : null;
    }

    private function onboardDeactivatedAccount($user)
    {
        DB::transaction(function () use ($user) {
            $user->update(['status' => 1, 'delete_after' => null]);
            $user->profile->update(['status' => 1]);
            $user->videos()->whereIn('status', [7, 8])->update(['status' => 2]);
            $user->videos()->whereIn('status', [9])->update(['status' => 1]);
            $user->comments()->whereIn('status', ['account_pending_deletion', 'account_disabled'])->update(['status' => 'active']);
            $user->commentReplies()->whereIn('status', ['account_pending_deletion', 'account_disabled'])->update(['status' => 'active']);
            $user->actorNotifications()->whereIn('actor_state', [7, 8])->update(['actor_state' => 1]);
            $user->starterKits()->update(['status' => DB::raw('previous_status')]);
        });
        app(StarterKitService::class)->flushStatsAndPopular();
        AccountService::del($user->profile_id);
        AccountService::get($user->profile_id);
    }

    private function verifyAppleToken(string $token): ?array
    {
        try {
            $jwksResponse = app(AppleAuthService::class)->getApplePublicKeys();
            $keys = \Firebase\JWT\JWK::parseKeySet($jwksResponse, 'RS256');
            $claims = \Firebase\JWT\JWT::decode($token, $keys);
        } catch (\Exception $e) {
            return null;
        }

        if ($claims->iss !== 'https://appleid.apple.com') {
            return null;
        }
        if ($claims->aud !== config('services.apple.bundle_id')) {
            return null;
        }

        return (array) $claims;
    }

    private function formatName(?array $fullName): ?string
    {
        if (! $fullName) {
            return null;
        }

        return trim(($fullName['givenName'] ?? '').' '.($fullName['familyName'] ?? ''));
    }

    private function exchangeForRefreshToken(string $authorizationCode): ?string
    {
        $response = Http::asForm()->post('https://appleid.apple.com/auth/token', [
            'client_id' => config('services.apple.bundle_id'),
            'client_secret' => app(AppleAuthService::class)->generateClientSecret(),
            'code' => $authorizationCode,
            'grant_type' => 'authorization_code',
        ]);

        return $response->json('refresh_token');
    }
}
