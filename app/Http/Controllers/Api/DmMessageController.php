<?php

namespace App\Http\Controllers\Api;

use App\Federation\Audience;
use App\Http\Controllers\Api\Traits\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDmMediaRequest;
use App\Http\Resources\DmMessageResource;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\DmMedia;
use App\Models\Message;
use App\Models\Profile;
use App\Models\Video;
use App\Services\DirectMessageService;
use App\Services\FollowerService;
use App\Services\KlipyMediaSelector;
use App\Services\ShareSheetService;
use Illuminate\Http\Request;

class DmMessageController extends Controller
{
    use ApiHelpers;

    public function __construct(
        protected DirectMessageService $service
    ) {
        $this->middleware('auth');
    }

    public function index(Request $request, int $conversationId)
    {
        abort_unless($request->user()->can_dm == true, 403, 'You do not have permission for this action');

        $request->validate([
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);

        ConversationParticipant::where('conversation_id', $conversationId)
            ->where('profile_id', $request->user()->profile_id)
            ->where('state', '!=', ConversationParticipant::STATE_LEFT)
            ->firstOrFail();

        $messages = Message::with(['sender', 'video'])
            ->where('conversation_id', $conversationId)
            ->orderByDesc('id')
            ->cursorPaginate($request->integer('limit', 15));

        return DmMessageResource::collection($messages);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->can_dm == true, 403, 'You do not have permission for this action');

        $data = $request->validate([
            'conversation_id' => 'required_without:recipient_id|nullable|integer',
            'recipient_id' => 'required_without:conversation_id|nullable|integer|exists:profiles,id',
            'type' => 'required|in:text,loop_share',
            'body' => 'required_if:type,text|nullable|string|max:500',
            'video_id' => 'required_if:type,loop_share|nullable|integer|exists:videos,id',
        ]);

        if (isset($data['video_id'])) {
            $video = Video::published()->find($data['video_id']);

            abort_if(! $video || $request->user()->cannot('view', $video), 404, 'Video not found or is unavailable');
            abort_if($video->visibility >= Audience::VISIBILITY_FOLLOWERS_ONLY, 403, 'This video cannot be shared');
        }

        $minAccountAgeDays = (int) config('loops.dm.compose.min_account_age_days');
        $minFollowers = (int) config('loops.dm.compose.min_followers');

        $sender = Profile::findOrFail($request->user()->profile_id);

        abort_if($sender->dm_privacy == 'off', 422, 'You have disabled direct messages, you cannot send one until you change your DM privacy settings.');

        $restricted = $sender->created_at->gt(now()->subDays($minAccountAgeDays)) || (int) $sender->followers < $minFollowers;
        if ($restricted && isset($data['recipient_id'])) {
            $exempt = app(FollowerService::class)->follows($data['recipient_id'], $sender->id) && app(FollowerService::class)->follows($sender->id, $data['recipient_id']);
            abort_unless($exempt, 403, 'You do not have permission for this action');
        }

        if (filled($data['conversation_id'] ?? null)) {
            $conversation = $this->resolveConversation($sender, (int) $data['conversation_id']);

            $message = $this->service->sendMessage($sender, $conversation, $data);
        } else {
            $recipient = Profile::findOrFail($data['recipient_id']);

            $message = $this->service->send($sender, $recipient, $data);
            ShareSheetService::forgetConversations($recipient->id);
        }

        ShareSheetService::forgetConversations($sender->id);

        return new DmMessageResource($message);
    }

    public function destroy(Request $request, int $id)
    {
        $message = Message::with('conversation.participants')
            ->where('id', $id)
            ->where('profile_id', $request->user()->profile_id)
            ->firstOrFail();

        $participants = $message->conversation
            ? $message->conversation->participants
                ->pluck('profile_id')
                ->filter()
                ->unique()
                ->values()
                ->all()
            : [];

        $this->service->deleteMessage($message);

        foreach ($participants as $part) {
            try {
                ShareSheetService::forgetConversations((int) $part);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json(['deleted' => true]);
    }

    public function storeMedia(StoreDmMediaRequest $request)
    {
        abort_unless($request->user()->can_dm == true, 403, 'You do not have permission for this action');

        $data = $request->validated();

        $sender = Profile::findOrFail($request->user()->profile_id);

        abort_if($sender->dm_privacy == 'off', 422, 'You have disabled direct messages, you cannot send one until you change your DM privacy settings.');

        $body = $data['body'] ?? null;
        $item = $data['item'];
        $klipyId = (string) data_get($item, 'id', data_get($item, 'slug'));

        $picked = app(KlipyMediaSelector::class)->pick($item, $data['type']);

        $payload = [
            'type' => Message::TYPE_MEDIA,
            'body' => $body,
            'media' => [[
                'profile_id' => $sender->id,
                'type' => $data['type'] === 'gifs'
                    ? DmMedia::TYPE_GIF
                    : DmMedia::typeFromMime($picked['mime_type']),
                'mime_type' => $picked['mime_type'],
                'remote_url' => $picked['url'],
                'preview_remote_url' => data_get($item, 'preview.url'),
                'width' => $picked['width'],
                'height' => $picked['height'],
                'description' => data_get($item, 'title'),
                'provider' => DmMedia::PROVIDER_KLIPY,
                'external_id' => $klipyId,
            ]],
        ];

        if (filled($data['conversation_id'] ?? null)) {
            $conversation = $this->resolveConversation($sender, (int) $data['conversation_id']);

            $message = $this->service->sendMessage($sender, $conversation, $payload);
        } else {
            $recipient = Profile::findOrFail($data['recipient_id']);

            $message = $this->service->send($sender, $recipient, $payload);
            ShareSheetService::forgetConversations($recipient->id);
        }

        ShareSheetService::forgetConversations($sender->id);

        return new DmMessageResource($message);
    }

    protected function resolveConversation(Profile $sender, int|string $conversationId): Conversation
    {
        $participant = ConversationParticipant::with('conversation.participants.profile')
            ->where('conversation_id', $conversationId)
            ->where('profile_id', $sender->id)
            ->firstOrFail();

        return $participant->conversation;
    }
}
