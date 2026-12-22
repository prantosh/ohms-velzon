<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chatbot on/off switch. mode: off (default, bot never replies) | test (only
 * the listed numbers get replies) | live (everyone).
 */
class ChatbotSettings
{
    public const MODES = ['off', 'test', 'live'];

    public static function get(string $key, ?string $default = null): ?string
    {
        if (!Schema::hasTable('chatbot_settings')) {
            return $default;
        }

        $v = DB::table('chatbot_settings')->where('setting_key', $key)->value('setting_value');

        return $v ?? $default;
    }

    public static function set(string $key, ?string $value): void
    {
        DB::table('chatbot_settings')->updateOrInsert(
            ['setting_key' => $key],
            ['setting_value' => $value, 'updated_at' => now()]
        );
    }

    public static function mode(): string
    {
        $mode = self::get('mode', 'off');

        return in_array($mode, self::MODES, true) ? $mode : 'off';
    }

    /** @return string[] 10-digit numbers */
    public static function testNumbers(): array
    {
        return array_values(array_filter(array_map(
            fn ($n) => preg_replace('/\D/', '', $n),
            preg_split('/[\s,;]+/', (string) self::get('test_numbers', ''))
        ), fn ($n) => strlen($n) === 10));
    }

    /** @return string[] 10-digit numbers the bot must ignore */
    public static function blockedNumbers(): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($n) => preg_replace('/\D/', '', $n),
            preg_split('/[\s,;]+/', (string) self::get('blocked_numbers', ''))
        ), fn ($n) => strlen($n) === 10)));
    }

    public static function isBlocked(string $mobile10): bool
    {
        return in_array($mobile10, self::blockedNumbers(), true);
    }

    public static function block(string $mobile10): void
    {
        self::set('blocked_numbers', implode(',', array_unique(array_merge(self::blockedNumbers(), [$mobile10]))));
    }

    public static function unblock(string $mobile10): void
    {
        self::set('blocked_numbers', implode(',', array_diff(self::blockedNumbers(), [$mobile10])));
    }

    public static function allowedFor(string $mobile10): bool
    {
        return match (self::mode()) {
            'live' => true,
            'test' => in_array($mobile10, self::testNumbers(), true),
            default => false,
        };
    }
}
