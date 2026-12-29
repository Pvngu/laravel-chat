<?php

namespace Pvngu\Chat\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Pvngu\Chat\Events\AccessChanged;
use Pvngu\Chat\Events\ConversationJoined;
use Pvngu\Chat\Facades\Chat;
use Pvngu\Chat\Models\Attachment;
use Pvngu\Chat\Models\Conversation;
use Pvngu\Chat\Models\Message;
use Pvngu\Chat\Tests\Fixtures\User;
use Pvngu\Chat\Tests\TestCase;

// What broke, or got lost, when the chat was used hard: long lists, deletes while paging, forwarded files, odd input
class ReliabilityTest extends TestCase
{
    private User $ann;

    private User $john;

    private string $files;

    protected function setUp(): void
    {
        parent::setUp();
        // A real folder: a faked disk makes its own links, instead of the package's signed ones
        $this->files = storage_path('framework/testing/chat-reliability');
        config([
            'filesystems.disks.chat' => ['driver' => 'local', 'root' => $this->files, 'serve' => false],
            'laravel-chat.attachments.disk' => 'chat',
        ]);
        $this->ann = $this->person('Ann Smith');
        $this->john = $this->person('John Doe');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->files);
        parent::tearDown();
    }

    // ── Paging ──────────────────────────────────────────────────────────────

    public function test_older_messages_follow_the_oldest_one_loaded_even_when_some_were_deleted_meanwhile(): void
    {
        config(['laravel-chat.pagination.messages' => 3]);
        $chat = $this->directBetween($this->ann, $this->john);
        $sent = collect(range(1, 9))->map(fn (int $n) => Chat::send($chat, $this->john, "m$n"));
        $url = "/api/chat/conversations/{$chat->id}/messages";

        $this->actingAs($this->ann)->getJson($url)->assertJsonPath('data.*.text', ['m7', 'm8', 'm9']);
        // Two of those go: page 2 by number would now start at m4 and skip m5 and m6
        Chat::delete($sent[7]);
        Chat::delete($sent[8]);

        $older = $this->getJson("$url?page=2&before={$sent[6]->id}")->assertOk();
        $older->assertJsonPath('data.*.text', ['m4', 'm5', 'm6']);
        $this->assertNotNull($older->json('links.next'));
        $last = $this->getJson("$url?page=3&before={$sent[3]->id}")->assertJsonPath('data.*.text', ['m1', 'm2', 'm3']);
        $this->assertNull($last->json('links.next'));
        $this->getJson("$url?page=2")->assertJsonPath('data.*.text', ['m2', 'm3', 'm4']); // by number, as before
    }

    public function test_a_threads_older_replies_page_the_same_way(): void
    {
        config(['laravel-chat.pagination.messages' => 2]);
        $chat = $this->directBetween($this->ann, $this->john);
        $thread = Chat::send($chat, $this->john, 'root');
        $replies = collect(range(1, 5))->map(fn (int $n) => Chat::send($chat, $this->ann, "r$n", thread: $thread));
        Chat::delete($replies[4]);

        $this->actingAs($this->ann)->getJson("/api/chat/messages/{$thread->id}/replies?page=2&before={$replies[3]->id}")
            ->assertOk()
            ->assertJsonPath('data.*.text', ['r2', 'r3']);
    }

    // ── Threads ─────────────────────────────────────────────────────────────

    public function test_a_reply_adds_to_its_threads_count_and_a_deleted_one_counts_again(): void
    {
        $chat = Chat::direct($this->ann, $this->john);
        $root = Chat::send($chat, $this->ann, 'Ready?');
        // Someone else's reply, sent at the same moment: counted already, but not to be seen from here yet
        Message::query()->whereKey($root->id)->update(['reply_count' => 1]);

        $reply = Chat::send($chat, $this->john, 'Yes', thread: $root);
        $this->assertSame(2, $root->fresh()->reply_count);
        $this->assertSame(2, $root->reply_count);

        Chat::delete($reply);
        $this->assertSame(0, $root->fresh()->reply_count);
        $this->assertNull($root->fresh()->last_reply_at);
    }

    // ── People who left ─────────────────────────────────────────────────────

    public function test_messages_name_their_sender_after_they_left_the_chat(): void
    {
        $channel = Chat::channel($this->ann, 'general');
        Chat::addParticipant($channel, $this->john);
        Chat::send($channel, $this->john, 'Bye!');
        Chat::removeMember($channel, $this->john);

        $url = "/api/chat/channels/{$channel->id}";
        $this->actingAs($this->ann)->getJson($url)->assertJsonPath('data.members.*.name', ['Ann Smith']);
        $this->getJson("$url/messages")
            ->assertJsonPath('data.0.sender.name', 'John Doe')
            ->assertJsonPath('data.0.sender.id', (string) $this->john->id)
            ->assertJsonMissingPath('data.0.sender.email');

        $this->john->delete(); // no account, no name
        $this->getJson("$url/messages")->assertJsonPath('data.0.sender', null);
    }

    // ── Forwarding ──────────────────────────────────────────────────────────

    public function test_forwarding_a_message_brings_its_files(): void
    {
        $from = $this->directBetween($this->ann, $this->john);
        $to = Chat::group($this->ann, [$this->john, $this->person('Sara Lee')], 'Front desk');
        $photo = Chat::send($from, $this->john, '', [
            UploadedFile::fake()->image('xray.png'), UploadedFile::fake()->create('notes.pdf', 3),
        ]);

        $forwarded = $this->actingAs($this->ann)
            ->postJson("/api/chat/conversations/{$to->id}/messages", ['body' => '', 'forwardedFromId' => (string) $photo->id])
            ->assertCreated()
            ->assertJsonPath('data.attachments.*.name', ['xray.png', 'notes.pdf'])
            ->assertJsonPath('data.isForwarded', true);

        // Copies: deleting the original leaves them
        Chat::delete($photo);
        $this->get($forwarded->json('data.attachments.0.url'))->assertOk();
        $paths = Attachment::query()->pluck('path');
        $this->assertCount(4, $paths->unique());
        $paths->each(fn (string $path) => Storage::disk('chat')->assertExists($path));
    }

    public function test_forwarding_someone_elses_private_files_is_still_refused(): void
    {
        $private = $this->directBetween($this->john, $this->person('Sara Lee'));
        $photo = Chat::send($private, $this->john, '', [UploadedFile::fake()->image('xray.png')]);
        $mine = $this->directBetween($this->ann, $this->john);

        $this->actingAs($this->ann)
            ->postJson("/api/chat/conversations/{$mine->id}/messages", ['body' => '', 'forwardedFromId' => (string) $photo->id])
            ->assertJsonValidationErrors('forwardedFromId');
        $this->assertSame(1, Attachment::query()->count());
    }

    public function test_a_reply_quotes_the_names_of_files_sent_without_text(): void
    {
        $chat = $this->directBetween($this->ann, $this->john);
        $photo = Chat::send($chat, $this->john, '', [UploadedFile::fake()->image('xray.png')]);

        $reply = $this->actingAs($this->ann)
            ->postJson("/api/chat/conversations/{$chat->id}/messages", ['body' => 'Which tooth?', 'replyToId' => (string) $photo->id])
            ->assertCreated()
            ->assertJsonPath('data.replyTo.text', '📎 xray.png');

        Chat::delete($photo); // a deleted original isn't repeated
        $this->getJson("/api/chat/conversations/{$chat->id}/messages")
            ->assertJsonPath('data.0.id', $reply->json('data.id'))
            ->assertJsonPath('data.0.replyTo.text', '');
    }

    public function test_a_very_long_file_name_is_shortened_and_keeps_its_extension(): void
    {
        $chat = $this->directBetween($this->ann, $this->john);
        $message = Chat::send($chat, $this->ann, '', [UploadedFile::fake()->create(str_repeat('é', 300).'.pdf', 1)]);

        $name = $message->attachments()->value('name');
        $this->assertSame(255, mb_strlen($name));
        $this->assertStringEndsWith('é.pdf', $name);
    }

    // ── Ids and input ───────────────────────────────────────────────────────

    public function test_ids_too_long_for_the_database_are_not_found_or_refused(): void
    {
        $chat = $this->directBetween($this->ann, $this->john);
        $huge = str_repeat('9', 30);
        $this->actingAs($this->ann);

        $this->getJson("/api/chat/conversations/$huge/messages")->assertNotFound();
        $this->getJson("/api/chat/messages/$huge/replies")->assertNotFound();
        $this->getJson("/api/chat/conversations/{$chat->id}/messages?before=$huge")->assertJsonValidationErrors('before');
        $this->getJson("/api/chat/conversations/{$chat->id}/files?before=$huge")->assertJsonValidationErrors('before');
        foreach (['replyToId', 'forwardedFromId'] as $field) {
            $this->postJson("/api/chat/conversations/{$chat->id}/messages", ['body' => 'hi', $field => $huge])
                ->assertJsonValidationErrors($field);
        }
        $this->getJson('/api/chat/conversations?search[]=ann')->assertOk()->assertJsonCount(1, 'data');
    }

    // ── Long lists ──────────────────────────────────────────────────────────

    public function test_a_message_brings_a_chat_too_far_down_the_list_into_the_sidebar(): void
    {
        config(['laravel-chat.pagination.conversations' => 4]);
        Carbon::setTestNow('2026-03-10 09:00:00');
        $buried = $this->directBetween($this->ann, $this->john);
        Chat::send($buried, $this->john, 'an old one');
        foreach (range(1, 4) as $n) {
            Carbon::setTestNow(now()->addMinute());
            $newer = $this->directBetween($this->ann, $this->person("Person $n"));
            Chat::send($newer, $this->ann, 'hi');
        }
        Carbon::setTestNow(now()->addMinute());
        $joined = [];
        Event::listen(function (ConversationJoined $event) use (&$joined) {
            $joined[] = [$event->conversation->id, $event->user->name, $event->socket];
        });

        Chat::send($buried, $this->john, 'news'); // John has only this one: it's at the top of his list
        $this->assertSame([[$buried->id, 'Ann Smith', null]], $joined);

        Chat::send($buried, $this->john, 'more'); // at the top of Ann's by now
        $this->assertCount(1, $joined);
    }

    public function test_looking_for_buried_chats_takes_one_query_however_many_members(): void
    {
        $count = function (int $members): int {
            $group = Chat::group($this->ann, collect(range(1, $members))->map(fn (int $n) => $this->person("P$members $n")), 'Team');
            $connection = Conversation::query()->getConnection();
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            Chat::send($group, $this->ann, 'hi');

            return count($connection->getQueryLog());
        };

        $this->assertSame($count(2), $count(12));
    }

    // ── Access ──────────────────────────────────────────────────────────────

    public function test_it_tells_someones_open_pages_that_their_access_changed(): void
    {
        Event::fake([AccessChanged::class]);
        Chat::accessChanged($this->ann);

        Event::assertDispatched(AccessChanged::class, function (AccessChanged $event) {
            return $event->broadcastAs() === 'access.changed'
                && (string) $event->broadcastOn()[0] === "private-chat.user.{$this->ann->id}"
                && $event->broadcastWith() === [];
        });
    }

    // ── Indexes ─────────────────────────────────────────────────────────────

    public function test_every_foreign_key_has_an_index(): void
    {
        $tables = array_filter(Schema::getTableListing(schemaQualified: false), fn (string $table) => str_starts_with($table, 'chat_'));
        $this->assertGreaterThan(8, count($tables));

        foreach ($tables as $table) {
            $indexed = array_map(fn (array $index) => $index['columns'][0], Schema::getIndexes($table));
            foreach (Schema::getForeignKeys($table) as $key) {
                $this->assertContains($key['columns'][0], $indexed, "$table.{$key['columns'][0]}");
            }
        }
    }
}
