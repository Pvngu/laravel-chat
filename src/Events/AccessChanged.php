<?php

namespace Pvngu\Chat\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Eloquent\Model;
use Pvngu\Chat\Contracts\ChatUserProvider;
use Pvngu\Chat\Support\ChatConfig;

/**
 * What someone can see changed outside the chat (Chat::accessChanged): their account was disabled, or they lost the
 * chat or some of its conversations. A socket stays on the channels it joined, so their open pages hear this and load
 * the chat again: what the server refuses now goes away, and its channels are left.
 */
class AccessChanged extends ChatEvent
{
    public string $publicId;

    // The id and not the person, who may be gone when the queue gets to it
    public function __construct(Model $user)
    {
        parent::__construct();
        $this->publicId = app(ChatUserProvider::class)->publicId($user);
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel(ChatConfig::channel('user.'.$this->publicId))];
    }

    public function broadcastAs(): string
    {
        return 'access.changed';
    }

    /** @return array<string, never> */
    public function broadcastWith(): array
    {
        return [];
    }
}
