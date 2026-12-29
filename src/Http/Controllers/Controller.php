<?php

namespace Pvngu\Chat\Http\Controllers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Pvngu\Chat\ChatManager;
use Pvngu\Chat\Contracts\ChatUserProvider;
use Pvngu\Chat\Http\Resources\MessageResource;
use Pvngu\Chat\Models\Conversation;
use Pvngu\Chat\Models\Message;
use Pvngu\Chat\Support\ChatConfig;

abstract class Controller
{
    public function __construct(
        protected readonly ChatManager $chat,
        protected readonly ChatUserProvider $users,
    ) {}

    /** A conversation as $user sees it, ready for ConversationResource / ChannelResource. */
    protected function forViewer(Model $user, int $conversationId): Conversation
    {
        return Conversation::query()
            ->withViewerState($user)
            ->with(Conversation::presentationRelations())
            ->findOrFail($conversationId);
    }

    /**
     * A page of messages, latest first: page 1 holds the latest ones. Each page lists its messages oldest first, so
     * messages sent within the same second (timestamps have one-second precision) keep their order. `before` (the id
     * of the oldest message loaded) asks for the ones before it instead of a page number, so messages sent or deleted
     * meanwhile don't shift them.
     *
     * @param  HasMany<Message, covariant Model>  $messages
     */
    protected function messagePage(Request $request, HasMany $messages): AnonymousResourceCollection
    {
        $request->validate(['before' => ['nullable', 'string', 'regex:/^'.ChatConfig::ID.'$/D']]);
        $before = $request->query('before');

        $page = $messages
            ->when($before !== null, fn ($query) => $query->where($query->qualifyColumn('id'), '<', $before))
            ->with(Message::presentationRelations())
            ->orderByDesc('id')
            ->simplePaginate((int) config('laravel-chat.pagination.messages', 50), page: $before !== null ? 1 : null)
            ->withQueryString();
        $page->setCollection($page->getCollection()->reverse()->values());

        return MessageResource::collection($page);
    }

    /** The person behind a public id, provided $viewer may see them (same tenant). */
    protected function findPerson(Model $viewer, string $publicId, string $field): Model
    {
        $person = $this->users->find($publicId);

        if (! $person || $this->users->tenant($person) !== $this->users->tenant($viewer)) {
            throw ValidationException::withMessages([$field => "There's nobody with the id $publicId."]);
        }

        return $person;
    }
}
