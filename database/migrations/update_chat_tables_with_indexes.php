<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Indexes on the columns that point at messages and conversations. MySQL makes one for every foreign key; PostgreSQL
// and SQLite don't, and would read the whole table for each message's files, a thread's followers, and every delete.
return new class extends Migration
{
    private const COLUMNS = [
        'messages' => 'reply_to_id',
        'attachments' => 'message_id',
        'mentions' => 'conversation_id',
        'reminders' => 'message_id',
        'saved_messages' => 'message_id',
        'thread_followers' => 'thread_id',
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $name => $column) {
            $table = config('laravel-chat.table_prefix', 'chat_').$name;
            if (! $this->startsAnIndex($table, $column)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column));
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $name => $column) {
            $table = config('laravel-chat.table_prefix', 'chat_').$name;
            // Only the ones made here: MySQL's own go with their foreign keys
            if (Schema::hasIndex($table, "{$table}_{$column}_index")) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex([$column]));
            }
        }
    }

    private function startsAnIndex(string $table, string $column): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => $index['columns'][0] === $column);
    }
};
