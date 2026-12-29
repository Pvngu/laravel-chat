<?php

namespace Pvngu\Chat\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Pvngu\Chat\Http\Resources\Concerns\PresentsPeople;
use Pvngu\Chat\Models\Attachment;
use Pvngu\Chat\Models\Mention;
use Pvngu\Chat\Models\Message;
use Pvngu\Chat\Models\Reaction;

/**
 * A message in vue-chat's Message shape. Load Message::presentationRelations() first.
 *
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    use PresentsPeople;

    public function toArray(Request $request): array
    {
        $replyTo = $this->replyTo;

        return [
            'id' => (string) $this->id,
            'senderId' => $this->personId($this->sender, $this->sender_id),
            // Named here too: whoever left the chat isn't among its people anymore
            'sender' => $this->sender ? Arr::only($this->person($this->sender, $this->sender_id), ['id', 'name', 'avatarUrl']) : null,
            'text' => $this->body,
            'sentAt' => $this->created_at->toIso8601ZuluString(),
            'isEdited' => $this->edited_at !== null,
            'isForwarded' => $this->forwarded_from_id !== null,
            'isPinned' => $this->pinned_at !== null,
            'reactions' => $this->reactions
                ->groupBy('emoji')
                ->map(fn ($reactions, $emoji) => [
                    'emoji' => (string) $emoji,
                    'count' => $reactions->count(),
                    'participantIds' => $reactions->map(fn (Reaction $r) => $this->personId($r->user, $r->user_id))->values(),
                ])
                ->values(),
            'attachments' => $this->attachments->map(fn (Attachment $attachment) => [
                'id' => (string) $attachment->id,
                'name' => $attachment->name,
                'size' => $attachment->size,
                'type' => (string) $attachment->mime_type,
                'url' => $attachment->url(),
                'isImage' => $attachment->isImage(),
            ])->values(),
            'gif' => $this->gif ? [
                'provider' => (string) ($this->gif['provider'] ?? ''),
                'id' => (string) ($this->gif['id'] ?? ''),
                'title' => (string) ($this->gif['title'] ?? ''),
                'width' => (int) ($this->gif['width'] ?? 0),
                'height' => (int) ($this->gif['height'] ?? 0),
                'video' => $this->gif['video'] ?? null,
                'image' => (string) ($this->gif['image'] ?? ''),
                'still' => (string) ($this->gif['still'] ?? ''),
            ] : null,
            // People mentioned with `<@id>` in the text, so it can show their current names (`<!everyone>` and `<!here>`
            // need no lookup)
            // A membership change instead of text: the sender did it to `user` (the sender too for joined and left)
            'event' => $this->event ? [
                'type' => $this->event,
                'user' => $this->person($this->eventUser, $this->event_user_id),
            ] : null,
            'mentions' => $this->personMentions
                ->map(fn (Mention $mention) => [
                    'id' => $this->personId($mention->user, $mention->user_id),
                    'name' => $this->person($mention->user, $mention->user_id)['name'],
                ])
                ->values(),
            // A reply's thread, or a thread's replies so far
            'threadId' => $this->thread_id !== null ? (string) $this->thread_id : null,
            'replyCount' => (int) $this->reply_count,
            'lastReplyAt' => $this->last_reply_at?->toIso8601ZuluString(),
            // A reply also sent to its chat, with the message whose thread it's in
            'alsoInChat' => (bool) $this->also_in_chat,
            'threadRoot' => $this->also_in_chat && $this->thread ? [
                'messageId' => (string) $this->thread->id,
                'senderName' => $this->person($this->thread->sender, $this->thread->sender_id)['name'],
                'text' => match (true) {
                    $this->thread->trashed() => '',
                    $this->thread->body === '' && $this->thread->gif !== null => 'GIF',
                    default => $this->thread->displayText(),
                },
            ] : null,
            'replyTo' => $replyTo ? [
                'messageId' => (string) $replyTo->id,
                'senderName' => $this->person($replyTo->sender, $replyTo->sender_id)['name'],
                // A deleted original's text isn't repeated in replies
                'text' => $replyTo->trashed() ? '' : $replyTo->previewText(),
            ] : null,
        ];
    }
}
