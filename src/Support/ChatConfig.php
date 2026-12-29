<?php

namespace Pvngu\Chat\Support;

use Illuminate\Database\Eloquent\Model;

final class ChatConfig
{
    // What a chat id looks like: digits, few enough to fit a bigint (PostgreSQL fails on a longer one, instead of
    // finding nothing)
    public const ID = '[0-9]{1,18}';

    public static function isId(string $value): bool
    {
        return preg_match('/^'.self::ID.'$/D', $value) === 1;
    }

    /** @return class-string<Model> */
    public static function userModel(): string
    {
        return config('laravel-chat.user_model') ?? config('auth.providers.users.model');
    }

    public static function table(string $name): string
    {
        return config('laravel-chat.table_prefix', 'chat_').$name;
    }

    public static function broadcasts(): bool
    {
        return (bool) config('laravel-chat.broadcasting.enabled', true);
    }

    public static function channel(string $name): string
    {
        return config('laravel-chat.broadcasting.channel_prefix', 'chat').'.'.$name;
    }
}
