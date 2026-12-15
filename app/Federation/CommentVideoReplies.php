<?php

namespace App\Federation;

use App\Models\Video;
use App\Services\CommentVideoReplyService;

class CommentVideoReplies
{
    public static function contextTerms(): array
    {
        return [
            'loops' => Coauthors::NS,
            'commentReply' => 'loops:commentReply',
            'stickerPosition' => 'loops:stickerPosition',
        ];
    }

    public static function extendContext($context): array
    {
        $context = is_array($context) ? $context : [$context];

        foreach ($context as $i => $entry) {
            if (is_array($entry) && ! array_is_list($entry)) {
                $context[$i] = array_merge($entry, self::contextTerms());

                return $context;
            }
        }

        $context[] = self::contextTerms();

        return $context;
    }

    public static function applyToNote(array $object, Video $video): array
    {
        $payload = app(CommentVideoReplyService::class)->federationPayload($video);

        if (! $payload) {
            return $object;
        }

        $object['commentReply'] = $payload['object'];

        if ($payload['mention']) {
            $tags = $object['tag'] ?? [];
            $hasMention = collect($tags)->contains(fn ($tag) => ($tag['type'] ?? null) === 'Mention' && ($tag['href'] ?? null) === $payload['mention']['href']);

            if (! $hasMention) {
                $tags[] = $payload['mention'];
            }

            $object['tag'] = array_values($tags);

            $field = (int) $video->visibility === Audience::VISIBILITY_FOLLOWERS_ONLY ? 'to' : 'cc';
            $object[$field] = array_values(array_unique(array_merge($object[$field] ?? [], [$payload['mention']['href']])));
        }

        return $object;
    }
}
