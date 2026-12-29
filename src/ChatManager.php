<?php

namespace Pvngu\Chat;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Pvngu\Chat\Casts\UtcDatetime;
use Pvngu\Chat\Contracts\ChatPresence;
use Pvngu\Chat\Contracts\ChatUserProvider;
use Pvngu\Chat\Events\AccessChanged;
use Pvngu\Chat\Events\ConversationJoined;
use Pvngu\Chat\Events\ConversationUpdated;
use Pvngu\Chat\Events\MessageDeleted;
use Pvngu\Chat\Events\MessageSent;
use Pvngu\Chat\Events\MessageUpdated;
use Pvngu\Chat\Events\ReminderDue;
use Pvngu\Chat\Jobs\SendReminder;
use Pvngu\Chat\Models\Attachment;
use Pvngu\Chat\Models\Conversation;
use Pvngu\Chat\Models\ConversationType;
use Pvngu\Chat\Models\Mention;
use Pvngu\Chat\Models\Message;
use Pvngu\Chat\Models\Participant;
use Pvngu\Chat\Models\Reminder;
use Pvngu\Chat\Models\SavedMessage;
use Pvngu\Chat\Models\ThreadFollower;
use Pvngu\Chat\Support\ChatConfig;
use Pvngu\Chat\Support\Features;
use RuntimeException;
use Throwable;

/**
 * Everything the chat does, for the HTTP API and for your own code (e.g. Chat::send() for a system message).
 * It doesn't check permissions; the API's policies do that before calling it.
 */
class ChatManager
{
    public function __construct(
        private readonly ChatUserProvider $users,
        private readonly ChatPresence $presence,
    ) {}

    public function users(): ChatUserProvider
    {
        return $this->users;
    }

    // The presence channel of $user's tenant: chat.presence.{a hash of the tenant}
    public function presenceChannel(Model $user): string
    {
        return ChatConfig::channel('presence.'.substr(sha1('laravel-chat|'.$this->users->tenant($user)), 0, 16));
    }

    // ── Starting conversations ──────────────────────────────────────────────

    /** The direct conversation between two people, started when they don't have one yet. */
    public function direct(Model $user, Model $other): Conversation
    {
        if ($existing = $this->findDirect($user, $other)) {
            return $existing;
        }

        $tenant = $this->users->tenant($user);
        $directKey = $this->directKey($user, $other);

        try {
            return DB::transaction(function () use ($user, $other, $tenant, $directKey) {
                $conversation = Conversation::query()->create([
                    'type' => ConversationType::Direct,
                    'is_private' => true,
                    'tenant' => $tenant,
                    'direct_key' => $directKey,
                    'created_by' => $user->getKey(),
                ]);
                $this->addParticipant($conversation, $user, Participant::ADMIN, notify: false);
                $this->addParticipant($conversation, $other);

                return $conversation;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The other person started it at the same moment. Inside an outer transaction (start()) a repeatable-read
            // snapshot (MySQL) may not show their row yet: rethrown, so start() runs again in a new transaction
            return $this->findDirect($user, $other) ?? throw $exception;
        }
    }

    /** The direct conversation between two people (archived or not), without starting one. */
    public function findDirect(Model $user, Model $other): ?Conversation
    {
        return Conversation::query()
            ->where('tenant', $this->users->tenant($user))
            ->where('direct_key', $this->directKey($user, $other))
            ->first();
    }

    // The same for both people: their keys, sorted
    private function directKey(Model $user, Model $other): string
    {
        $keys = [(string) $user->getKey(), (string) $other->getKey()];
        sort($keys, SORT_STRING);

        return implode(':', $keys);
    }

    /** @param iterable<Model> $members */
    public function group(Model $creator, iterable $members, ?string $name = null): Conversation
    {
        return DB::transaction(function () use ($creator, $members, $name) {
            $conversation = Conversation::query()->create([
                'type' => ConversationType::Group,
                'name' => $name ?: null,
                'is_private' => true,
                'tenant' => $this->users->tenant($creator),
                'created_by' => $creator->getKey(),
            ]);
            $this->addParticipant($conversation, $creator, Participant::ADMIN, notify: false);
            foreach ($members as $member) {
                $this->addParticipant($conversation, $member);
            }

            return $conversation;
        });
    }

    /**
     * A conversation started with its first message, saved together: the direct message between $sender and one person
     * (the one they have, if any, which gets the message) or a new group. Everyone else hears about it once, with the
     * message already in it (ConversationJoined, then MessageSent, after the commit), and so do $sender's other tabs
     * and devices when it's new. $authorize runs before anything is stored; throwing there undoes it all.
     *
     * @param  iterable<Model>  $people  everyone but $sender
     * @param  array<int, UploadedFile>  $files
     * @param  (Closure(Conversation): void)|null  $authorize
     * @return array{0: Conversation, 1: Message}
     */
    public function start(
        Model $sender,
        iterable $people,
        bool $direct,
        ?string $name,
        string $body,
        array $files = [],
        ?array $gif = null,
        ?Closure $authorize = null,
    ): array {
        $people = collect($people)->values();
        $attempt = fn () => DB::transaction(function () use ($sender, $people, $direct, $name, $body, $files, $gif, $authorize) {
            $conversation = $direct && $people->count() === 1
                ? $this->direct($sender, $people->first())
                : $this->group($sender, $people, $name);
            if ($authorize) {
                $authorize($conversation);
            }
            // Your other tabs and devices (the one sending it is skipped through X-Socket-ID)
            if ($conversation->wasRecentlyCreated) {
                event(new ConversationJoined($conversation, $sender));
            }

            return [$conversation, $this->send($conversation, $sender, $body, $files, gif: $gif)];
        });

        try {
            return $attempt();
        } catch (UniqueConstraintViolationException) {
            return $attempt(); // they started the same direct message at the same moment: it gets the message
        }
    }

    public function channel(Model $creator, string $name, bool $isPrivate = false, ?string $description = null): Conversation
    {
        return DB::transaction(function () use ($creator, $name, $isPrivate, $description) {
            $conversation = Conversation::query()->create([
                'type' => ConversationType::Channel,
                'name' => $name,
                'description' => $description,
                'is_private' => $isPrivate,
                'tenant' => $this->users->tenant($creator),
                'created_by' => $creator->getKey(),
            ]);
            $this->addParticipant($conversation, $creator, Participant::ADMIN, notify: false);

            return $conversation;
        });
    }

    // ── Members ─────────────────────────────────────────────────────────────

    /**
     * Adds someone; nothing changes when they're already in. Earlier messages count as read for them. They're told
     * in real time (ConversationJoined) unless $notify is false.
     */
    public function addParticipant(Conversation $conversation, Model $user, string $role = 'member', bool $notify = true): Participant
    {
        // The creator coming back is an admin again
        if ($conversation->isCreator($user)) {
            $role = Participant::ADMIN;
        }
        $participant = Participant::query()->firstOrCreate(
            ['conversation_id' => $conversation->id, 'user_id' => $user->getKey()],
            ['role' => $role, 'last_read_message_id' => $conversation->messages()->max('id')],
        );
        $conversation->unsetRelation('participants');

        if ($participant->wasRecentlyCreated && $notify) {
            ConversationJoined::dispatch($conversation, $user);
        }

        return $participant;
    }

    public function removeParticipant(Conversation $conversation, Model $user): void
    {
        $conversation->participants()->where('user_id', $user->getKey())->delete();
        $conversation->unsetRelation('participants');
    }

    /**
     * Adds someone to a group or channel and says so in the chat: "joined" when they add themselves ($by is them or
     * null), otherwise "$by added them". Nothing happens when they're already in.
     */
    public function addMember(Conversation $conversation, Model $user, ?Model $by = null): Participant
    {
        $participant = $this->addParticipant($conversation, $user);

        if ($participant->wasRecentlyCreated) {
            $joined = $by === null || $by->is($user);
            $this->recordMembership($conversation, $by ?? $user, $joined ? Message::EVENT_JOINED : Message::EVENT_ADDED, $user);
        }

        return $participant;
    }

    /**
     * Takes someone out of a group or channel and says so in the chat: "left" when they leave ($by is them or null),
     * otherwise "$by removed them". Nothing happens when they aren't in.
     */
    public function removeMember(Conversation $conversation, Model $user, ?Model $by = null, ?Model $successor = null): void
    {
        $this->changingMembers($conversation, function () use ($conversation, $user, $by, $successor) {
            $this->takeOut($conversation, $user, $by, $successor);
        });
    }

    // One membership change of a chat at a time: two admins leaving at once would each see the other as the admin left
    private function changingMembers(Conversation $conversation, Closure $change): void
    {
        DB::transaction(function () use ($conversation, $change) {
            Conversation::query()->whereKey($conversation->getKey())->lockForUpdate()->first();
            $change();
        });
    }

    private function takeOut(Conversation $conversation, Model $user, ?Model $by, ?Model $successor): void
    {
        $participant = $conversation->participants()->where('user_id', $user->getKey())->first();
        if ($participant === null) {
            return;
        }

        // The last admin going: someone else takes over, the one they chose or whoever has been in it longest
        $others = $conversation->participants()->where('user_id', '!=', $user->getKey());
        if ($participant->isAdmin() && ! (clone $others)->where('role', Participant::ADMIN)->exists()) {
            $next = $successor ? (clone $others)->where('user_id', $successor->getKey())->first() : null;
            $next ??= (clone $others)->with('user')->first();
            if ($next !== null) {
                $next->forceFill(['role' => Participant::ADMIN])->save();
                if ($next->user) {
                    $this->recordMembership($conversation, $user, Message::EVENT_PROMOTED, $next->user);
                }
            }
        }

        $left = $by === null || $by->is($user);
        $this->recordMembership($conversation, $by ?? $user, $left ? Message::EVENT_LEFT : Message::EVENT_REMOVED, $user);
        $this->removeParticipant($conversation, $user);
    }

    /**
     * Makes someone in a group or channel an admin, or a member again, and says so in the chat. A chat keeps at least
     * one admin: demoting the last one does nothing (the API refuses it).
     */
    public function setRole(Conversation $conversation, Model $user, string $role, ?Model $by = null): void
    {
        $this->changingMembers($conversation, function () use ($conversation, $user, $role, $by) {
            $participant = $conversation->participants()->where('user_id', $user->getKey())->first();
            if ($participant === null || $participant->role === $role) {
                return;
            }
            if ($role !== Participant::ADMIN && $this->isLastAdmin($conversation, $user)) {
                return;
            }

            $participant->forceFill(['role' => $role])->save();
            $conversation->unsetRelation('participants');
            $event = $role === Participant::ADMIN ? Message::EVENT_PROMOTED : Message::EVENT_DEMOTED;
            $this->recordMembership($conversation, $by ?? $user, $event, $user);
        });
    }

    /**
     * What $user can see changed outside the chat: tell their open pages, which would otherwise keep getting messages
     * until they're reloaded. Call it when you disable an account or take away someone's access to the chat.
     */
    public function accessChanged(Model $user): void
    {
        AccessChanged::dispatch($user);
    }

    // Whether $user is the only admin left
    public function isLastAdmin(Conversation $conversation, Model $user): bool
    {
        $admins = $conversation->participants()->where('role', Participant::ADMIN)->pluck('user_id');

        return $admins->count() === 1 && (string) $admins->first() === (string) $user->getKey();
    }

    // ── Messages ────────────────────────────────────────────────────────────

    /**
     * Sends a message, storing any uploaded files on the configured disk. Posting in a public channel joins it. With
     * $thread it's a reply in that message's thread: it stays out of the chat itself (and its unread count), and
     * whoever started the thread, replied or is mentioned follows it. With $alsoInChat it shows in the chat too. A
     * forwarded message brings copies of its files, unless you give it others.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function send(
        Conversation $conversation,
        Model $sender,
        string $body,
        array $files = [],
        ?Message $replyTo = null,
        ?Message $forwardedFrom = null,
        ?array $gif = null, // see MessageResource for the shape; the request validates where its media comes from
        ?Message $thread = null,
        bool $alsoInChat = false,
    ): Message {
        $disk = config('laravel-chat.attachments.disk') ?? config('filesystems.default');
        $directory = trim((string) config('laravel-chat.attachments.directory', 'chat-attachments'), '/');
        $stored = [];
        $resurfaced = collect();

        try {
            $message = DB::transaction(function () use ($conversation, $sender, $body, $files, $replyTo, $forwardedFrom, $gif, $thread, $alsoInChat, $disk, $directory, &$stored, &$resurfaced) {
                $participant = $this->addParticipant($conversation, $sender, notify: false);
                // Posting in a public channel joins it
                if ($participant->wasRecentlyCreated) {
                    $this->recordMembership($conversation, $sender, Message::EVENT_JOINED, $sender);
                }

                /** @var Message $message */
                $message = $conversation->messages()->create([
                    'sender_id' => $sender->getKey(),
                    'body' => $body,
                    'gif' => $gif,
                    'reply_to_id' => $replyTo?->id,
                    'forwarded_from_id' => $forwardedFrom?->id,
                    'thread_id' => $thread?->id,
                    'also_in_chat' => $thread !== null && $alsoInChat,
                ]);

                $this->syncMentions($message);

                foreach ($files as $file) {
                    $path = $file->store("$directory/{$conversation->id}", $disk);
                    if ($path === false) {
                        throw new RuntimeException("Could not store the attachment {$file->getClientOriginalName()}.");
                    }
                    $stored[] = $path;
                    $message->attachments()->create([
                        'disk' => $disk,
                        'path' => $path,
                        'name' => $this->fileName($file->getClientOriginalName()),
                        'mime_type' => $file->getMimeType() ?: $file->getClientMimeType(),
                        'size' => $file->getSize(),
                    ]);
                }

                foreach ($files === [] && $forwardedFrom ? $forwardedFrom->attachments : [] as $original) {
                    $stored[] = $path = $this->copyFile($original, $disk, "$directory/{$conversation->id}");
                    $message->attachments()->create([
                        ...$original->only(['name', 'mime_type', 'size']), 'disk' => $disk, 'path' => $path,
                    ]);
                }

                if ($thread !== null) {
                    $this->threadReplied($thread, $message);
                    if (! $alsoInChat) {
                        return $message;
                    }
                }

                $resurfaced = $this->buriedFor($conversation);
                $conversation->forceFill(['last_message_at' => $message->created_at])->save();
                // Your own message isn't unread for you, and a new message brings an archived chat back
                $participant->forceFill(['last_read_message_id' => $message->id])->save();
                $archived = $conversation->participants()->whereNotNull('archived_at')->with('user')->get();
                if ($archived->isNotEmpty()) {
                    Participant::query()->whereKey($archived->modelKeys())->update(['archived_at' => null]);
                    $resurfaced = $resurfaced->concat($archived->map(fn (Participant $participant) => $participant->user)->filter());
                }

                return $message;
            });
        } catch (Throwable $exception) {
            foreach ($stored as $path) {
                Storage::disk($disk)->delete($path);
            }
            throw $exception;
        }

        // Back in their sidebar (it had left their lists, or was too far down to be loaded, so their browser doesn't
        // follow it), before the message.
        // The sender's own browser too: the tab that replied had the chat open without listing it, so it doesn't
        // follow it either until it hears this.
        foreach ($resurfaced as $user) {
            $joined = new ConversationJoined($conversation, $user);
            if ((string) $user->getKey() === (string) $sender->getKey()) {
                $joined->socket = null;
            }
            event($joined);
        }
        MessageSent::dispatch($message);
        if ($thread !== null) {
            MessageUpdated::dispatch($thread); // its reply count and last reply
        }

        return $message;
    }

    /**
     * The people this conversation is too far down the sidebar for: their browser loads the list a page at a time, and
     * only follows what it loaded. Counted from half a page, since chats may have left the list after it was loaded.
     * Channels are always all listed.
     *
     * @return Collection<int, Model>
     */
    private function buriedFor(Conversation $conversation): Collection
    {
        if ($conversation->isChannel()) {
            return collect();
        }
        $table = $conversation->getTable();
        $above = Participant::query()->from((new Participant)->getTable().' as listed')
            ->join("$table as above", 'above.id', '=', 'listed.conversation_id')
            ->whereColumn('listed.user_id', (new Participant)->qualifyColumn('user_id'))
            ->whereNull('listed.archived_at')
            ->where('above.type', '!=', ConversationType::Channel->value)
            ->whereRaw('coalesce(above.last_message_at, above.created_at) > ?', [
                $conversation->fromDateTime($conversation->last_message_at ?? $conversation->created_at),
            ])
            ->selectRaw('count(*)');

        return $conversation->participants()
            ->whereNull('archived_at') // those come back anyway
            ->where($above->toBase(), '>=', max(1, intdiv((int) config('laravel-chat.pagination.conversations', 30), 2)))
            ->with('user')
            ->get()
            ->map(fn (Participant $participant) => $participant->user)
            ->filter()
            ->values();
    }

    // Its own copy, so what happens to the original message's files doesn't reach the forwarded ones
    private function copyFile(Attachment $original, string $disk, string $directory): string
    {
        $extension = pathinfo($original->path, PATHINFO_EXTENSION);
        $path = $directory.'/'.Str::random(40).($extension === '' ? '' : ".$extension");
        $source = Storage::disk($original->disk);

        $copied = $original->disk === $disk
            ? $source->copy($original->path, $path)
            : ($stream = $source->readStream($original->path)) && Storage::disk($disk)->writeStream($path, $stream);
        if (! $copied) {
            throw new RuntimeException("Could not copy the attachment {$original->name}.");
        }

        return $path;
    }

    // As long as its column takes, its extension kept
    private function fileName(string $name): string
    {
        if (mb_strlen($name) <= 255) {
            return $name;
        }
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $ending = $extension === '' || mb_strlen($extension) > 20 ? '' : ".$extension";

        return mb_substr($name, 0, 255 - mb_strlen($ending)).$ending;
    }

    public function edit(Message $message, string $body): Message
    {
        $message->forceFill(['body' => $body, 'edited_at' => now()])->save();
        $this->syncMentions($message);
        MessageUpdated::dispatch($message);

        return $message;
    }

    // Soft delete: the row (and its files) stay, the message disappears from the chat
    public function delete(Message $message): void
    {
        $kind = $message->conversation->isChannel() ? 'channel' : 'conversation';
        $thread = DB::transaction(function () use ($message) {
            // A reply: its thread is counted again, once nobody else is changing it
            $thread = $message->thread_id !== null
                ? Message::withTrashed()->whereKey($message->thread_id)->lockForUpdate()->first()
                : null;
            $message->delete();
            $thread?->forceFill([
                'reply_count' => $thread->replies()->count(),
                'last_reply_at' => $thread->replies()->max('created_at'),
            ])->save();

            return $thread;
        });
        MessageDeleted::dispatch($message->conversation_id, $kind, (string) $message->id);

        if ($thread !== null && ! $thread->trashed()) {
            MessageUpdated::dispatch($thread);
        }
    }

    public function react(Message $message, Model $user, string $emoji): Message
    {
        $message->reactions()->firstOrCreate(['user_id' => $user->getKey(), 'emoji' => $emoji]);

        return $this->reactionsChanged($message);
    }

    public function unreact(Message $message, Model $user, string $emoji): Message
    {
        $message->reactions()->where('user_id', $user->getKey())->where('emoji', $emoji)->delete();

        return $this->reactionsChanged($message);
    }

    public function pin(Message $message, bool $pinned): Message
    {
        $message->forceFill(['pinned_at' => $pinned ? now() : null])->save();
        MessageUpdated::dispatch($message);

        return $message;
    }

    // ── Reminders ───────────────────────────────────────────────────────────

    // Remind them of a message at a time. One reminder per person and message: a new time replaces the old one.
    // A queued job, delayed until then, fires ReminderDue.
    public function remind(Model $user, Message $message, DateTimeInterface $at): Reminder
    {
        /** @var Reminder $reminder */
        $reminder = Reminder::query()->updateOrCreate(
            ['user_id' => $user->getKey(), 'message_id' => $message->id],
            ['remind_at' => $at, 'sent_at' => null],
        );
        SendReminder::dispatch($reminder->id)->delay($reminder->remind_at);

        return $reminder;
    }

    public function forgetReminder(Model $user, Message $message): void
    {
        Reminder::query()->where('user_id', $user->getKey())->where('message_id', $message->id)->delete();
    }

    // Fires ReminderDue when its time has come. A reminder whose message was deleted, or whose chat they can't see
    // anymore, is dropped instead. Returns whether it was sent.
    public function sendReminder(Reminder $reminder): bool
    {
        if ($reminder->sent_at !== null || $reminder->remind_at->isFuture()) {
            return false; // sent, or moved to a later time (its own job comes then)
        }

        $message = $reminder->message;
        $user = $reminder->user;
        if (! $message || ! $user || $message->trashed() || Gate::forUser($user)->denies('view', $message->conversation)) {
            $reminder->delete();

            return false;
        }

        // Claimed first, so a second worker (or chat:send-reminders) doesn't send it again
        $claimed = Reminder::query()->whereKey($reminder->id)->whereNull('sent_at')->update(['sent_at' => now()]);
        if ($claimed === 0) {
            return false;
        }

        ReminderDue::dispatch($reminder->refresh());

        return true;
    }

    // Every reminder that's due and not sent: the queued jobs send them on time; this catches up on any they missed
    public function sendDueReminders(): int
    {
        $sent = 0;
        Reminder::query()
            ->whereNull('sent_at')
            ->where('remind_at', '<=', now('UTC')) // kept as UTC (UtcDatetime)
            ->with(['message.conversation', 'user'])
            ->orderBy('id')
            ->each(function (Reminder $reminder) use (&$sent) {
                $sent += $this->sendReminder($reminder) ? 1 : 0;
            });

        return $sent;
    }

    // ── Threads ─────────────────────────────────────────────────────────────

    // Follow a thread (its replies show in your Threads, unread until you've seen them)
    public function followThread(Message $thread, int|string $userKey, ?int $readUpTo = null): ThreadFollower
    {
        /** @var ThreadFollower $follower */
        $follower = ThreadFollower::query()->firstOrCreate(['user_id' => $userKey, 'thread_id' => $thread->id]);
        if ($readUpTo !== null && $readUpTo > (int) $follower->last_read_reply_id) {
            $follower->forceFill(['last_read_reply_id' => $readUpTo])->save();
        }

        return $follower;
    }

    // You've seen every reply so far
    public function markThreadRead(Message $thread, Model $user): void
    {
        ThreadFollower::query()
            ->where('thread_id', $thread->id)
            ->where('user_id', $user->getKey())
            ->update(['last_read_reply_id' => $thread->replies()->max('id')]);
    }

    // A reply arrived: count it, and the people in the thread follow it (whoever started it, the replier, who it mentions)
    private function threadReplied(Message $thread, Message $reply): void
    {
        // Added to what the database has: a reply sent at the same moment can't be seen from here yet, so counting them
        // would miss it, and this copy of the message may be out of date
        $thread->newQuery()->whereKey($thread->getKey())->increment('reply_count', 1, ['last_reply_at' => $reply->created_at]);
        $thread->refresh();

        if ($thread->sender_id !== null) {
            $this->followThread($thread, $thread->sender_id);
        }
        $this->followThread($thread, $reply->sender_id, readUpTo: $reply->id);
        foreach ($reply->personMentions()->pluck('user_id') as $key) {
            $this->followThread($thread, $key);
        }
    }

    // ── Saved for later ─────────────────────────────────────────────────────

    public function saveMessage(Model $user, Message $message): SavedMessage
    {
        /** @var SavedMessage */
        return SavedMessage::query()->firstOrCreate(['user_id' => $user->getKey(), 'message_id' => $message->id]);
    }

    public function unsaveMessage(Model $user, Message $message): void
    {
        SavedMessage::query()->where('user_id', $user->getKey())->where('message_id', $message->id)->delete();
    }

    // ── Per-person state ────────────────────────────────────────────────────

    public function markRead(Conversation $conversation, Model $user): void
    {
        $conversation->participants()
            ->where('user_id', $user->getKey())
            ->update(['last_read_message_id' => $conversation->messages()->max('id')]);
    }

    /**
     * What the badges in $user's chat sidebar add up to, by vue-chat's rules (`unreadBadge`): how many chats show one
     * (unread mentions, or unread messages in a chat they hear everything from; never a muted chat) and how many
     * unread mentions those badges count. Like the sidebar, it leaves out archived conversations, channels they
     * haven't joined, and channels altogether when that feature is off. One query, however many chats.
     *
     * @return array{chats: int, mentions: int}
     */
    public function unread(Model $user): array
    {
        $conversation = new Conversation;
        $type = $conversation->qualifyColumn('type');

        $listed = Conversation::query()
            ->withViewerState($user)
            ->where($conversation->qualifyColumn('tenant'), $this->users->tenant($user))
            ->whereNotNull('viewer.id')
            // What GET conversations lists (not archived) and what GET channels lists (archived or not)
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query
                    ->whereIn($type, [ConversationType::Direct->value, ConversationType::Group->value])
                    ->whereNull('viewer.archived_at'))
                ->when(Features::enabled('channels'), fn ($query) => $query->orWhere($type, ConversationType::Channel->value)))
            // Muted, for good or for now: no badge at all
            ->where('viewer.notifications', '!=', 'none')
            ->where(fn ($query) => $query->whereNull('viewer.muted_until')->orWhere('viewer.muted_until', '<=', now('UTC')));

        $totals = $conversation->getConnection()->query()
            ->fromSub($listed, 'listed')
            ->selectRaw("count(case when mention_count > 0 or (viewer_notifications = 'all' and unread_count > 0) then 1 end) as chats")
            ->selectRaw('coalesce(sum(mention_count), 0) as mentions')
            ->first();

        return ['chats' => (int) $totals->chats, 'mentions' => (int) $totals->mentions];
    }

    /**
     * Change a conversation's or channel's details: `name`, `description`, and for channels `isPrivate`.
     *
     * @param  array{name?: ?string, description?: ?string, isPrivate?: bool}  $changes
     */
    public function update(Conversation $conversation, array $changes): Conversation
    {
        $attributes = array_filter([
            'name' => array_key_exists('name', $changes) ? $changes['name'] : false,
            'description' => array_key_exists('description', $changes) ? $changes['description'] : false,
            'is_private' => $conversation->isChannel() && array_key_exists('isPrivate', $changes) ? (bool) $changes['isPrivate'] : false,
        ], fn ($value) => $value !== false);

        $conversation->fill($attributes);
        if ($conversation->isDirty()) {
            $conversation->save();
            ConversationUpdated::dispatch($conversation);
        }

        return $conversation;
    }

    /**
     * How a person hears about new messages in a conversation: 'all', 'mentions' or 'none', and optionally nothing
     * at all until a time (a temporary mute).
     */
    public function setNotifications(Conversation $conversation, Model $user, string $level, ?DateTimeInterface $mutedUntil = null): void
    {
        $conversation->participants()
            ->where('user_id', $user->getKey())
            // Without the model, so as its cast would: UTC
            ->update(['notifications' => $level, 'muted_until' => $mutedUntil ? UtcDatetime::toStored($mutedUntil) : null]);
    }

    /**
     * The people to notify about a message (by push, email, …): its conversation's members except the sender, as
     * their notification settings ask. Use it from a MessageSent listener.
     *
     * @return Collection<int, Model>
     */
    public function recipients(Message $message): Collection
    {
        if ($message->isEvent()) {
            return collect(); // "joined", "left"… aren't worth a notification
        }

        $mentioned = $message->mentions()->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        // A reply in a thread: only the people following it, and anyone it mentions (unless it was sent to the chat too)
        $following = $message->thread_id === null || $message->also_in_chat ? null : ThreadFollower::query()
            ->where('thread_id', $message->thread_id)
            ->pluck('user_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        return $message->conversation->participants()->with('user')->get()
            ->filter(fn (Participant $participant) => (string) $participant->user_id !== (string) $message->sender_id)
            ->filter(fn (Participant $participant) => $following === null
                || in_array((string) $participant->user_id, [...$following, ...$mentioned], true))
            ->filter(fn (Participant $participant) => $participant->wantsNotification(in_array((string) $participant->user_id, $mentioned, true)))
            ->map(fn (Participant $participant) => $participant->user)
            ->filter()
            ->values();
    }

    /** @param  'pinned'|'favorited'|'archived'  $flag */
    public function setFlag(Conversation $conversation, Model $user, string $flag, bool $on): void
    {
        $conversation->participants()
            ->where('user_id', $user->getKey())
            ->update([$flag.'_at' => $on ? now() : null]);
    }

    /**
     * Which of these people (user keys) are online, not away, for `@here`.
     *
     * @param  array<int, int|string>  $keys
     * @return array<int, int|string>
     */
    private function onlineAmong(array $keys, Message $message): array
    {
        $sender = $message->sender;
        if ($keys === [] || $sender === null) {
            return [];
        }
        $people = ChatConfig::userModel()::query()->whereKey($keys)->get();
        $statuses = $this->presence->statuses($sender, $people->map(fn (Model $person) => $this->users->publicId($person))->all());

        return $people
            ->filter(fn (Model $person) => ($statuses[$this->users->publicId($person)] ?? null) === ChatPresence::ONLINE)
            ->map(fn (Model $person) => $person->getKey())
            ->values()
            ->all();
    }

    // A line in the chat for a membership change. It doesn't move the chat up the sidebar or count as unread.
    private function recordMembership(Conversation $conversation, Model $actor, string $event, Model $user): void
    {
        /** @var Message $message */
        $message = $conversation->messages()->create([
            'sender_id' => $actor->getKey(),
            'body' => '',
            'event' => $event,
            'event_user_id' => $user->getKey(),
        ]);
        // Everyone sees the line, including whoever made the change: their request doesn't return it
        $sent = new MessageSent($message);
        $sent->socket = null;
        event($sent);
    }

    private function reactionsChanged(Message $message): Message
    {
        $message->unsetRelation('reactions');
        MessageUpdated::dispatch($message);

        return $message;
    }

    // Record who the text mentions: people with `<@id>` (in the conversation's tenant, up to 50 per message), and the
    // other members with `<!everyone>`, or those online now with `<!here>`. Someone named and included by a group
    // mention counts once, as named.
    private function syncMentions(Message $message): void
    {
        if (! Features::enabled('mentions')) {
            return;
        }
        preg_match_all(Message::MENTION_PATTERN, $message->body, $named);
        preg_match_all(Message::GROUP_MENTION_PATTERN, $message->body, $groups);
        $tenant = $message->conversation()->value('tenant');

        $mentioned = []; // user key => via
        collect(array_slice(array_unique($named[1]), 0, 50))
            ->map(fn (string $publicId) => $this->users->find($publicId))
            ->filter(fn (?Model $user) => $user !== null && $this->users->tenant($user) === $tenant)
            ->each(function (Model $user) use (&$mentioned) {
                $mentioned[(string) $user->getKey()] = [$user->getKey(), Mention::VIA_PERSON];
            });

        if ($groups[1] !== []) {
            $via = in_array('everyone', $groups[1], true) ? Mention::VIA_EVERYONE : Mention::VIA_HERE;
            $members = $message->conversation->participants()
                ->where('user_id', '!=', $message->sender_id)
                ->pluck('user_id')
                ->all();
            foreach ($via === Mention::VIA_HERE ? $this->onlineAmong($members, $message) : $members as $key) {
                $mentioned[(string) $key] ??= [$key, $via];
            }
        }

        $message->mentions()->delete();
        foreach (array_chunk(array_values($mentioned), 500) as $chunk) {
            Mention::query()->insert(array_map(fn (array $mention) => [
                'message_id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'user_id' => $mention[0],
                'via' => $mention[1],
            ], $chunk));
        }
        $message->unsetRelation('mentions');
        $message->unsetRelation('personMentions');
    }
}
