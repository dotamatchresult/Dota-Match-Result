<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Logging that can never throw.
 *
 * The logger itself can fail (for example when log files are owned by
 * another user and the handler throws UnexpectedValueException). Use this
 * from code paths that must keep running, such as matches:check, and call
 * it outside of try blocks so a logging failure is never mistaken for the
 * failure being handled.
 */
class SafeLog
{
    public static function error(string $message, array $context = []): void
    {
        static::write('error', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        static::write('warning', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        static::write('info', $message, $context);
    }

    /**
     * Remove secrets (API keys, tokens) from text that may end up in logs or the DB.
     */
    public static function sanitize(?string $text, int $limit = 500): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = preg_replace('/((?:api_?key|key|token|access_token)=)[^&\s"\']+/i', '$1[redacted]', $text) ?? '';

        return mb_substr($text, 0, $limit);
    }

    protected static function write(string $level, string $message, array $context): void
    {
        try {
            Log::{$level}($message, $context);
        } catch (\Throwable) {
            // The logger is broken; there is nowhere left to report this.
        }
    }
}
