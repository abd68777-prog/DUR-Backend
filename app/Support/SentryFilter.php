<?php

namespace App\Support;

use PDOException;
use Sentry\Event;
use Sentry\EventHint;
use Throwable;

/**
 * آخر محطة قبل ما ينبعت أي خطأ لـ Sentry. نفس القواعد بيستعملها
 * TelegramErrorNotifier.
 *
 * static method مش closure: config/sentry.php لازم يضل قابل للـ config:cache.
 */
class SentryFilter
{
    public static function beforeSend(Event $event, ?EventHint $hint = null): ?Event
    {
        // MySQL واقف: الـ queue worker بيرمي نفس الخطأ كل كم ثانية وبيخلّص حصة
        // Sentry الشهرية بساعات. الداشبورد بينبّه عليها من /api/v1/health،
        // والخطأ بيضل بـ laravel.log.
        if (self::isDatabaseUnreachable($hint?->exception)) {
            return null;
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::withoutQueryValues($exception->getValue()));

            // قيم باراميترات الدوال ممكن تحوي توكن أو إيميل.
            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setVars([]);
            }
        }

        return $event;
    }

    public static function isDatabaseUnreachable(?Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof PDOException && str_contains($e->getMessage(), '[2002]')) {
                return true;
            }
        }

        return false;
    }

    /**
     * رسالة QueryException فيها الـ SQL مع قيمه، ورسالة MySQL نفسها ممكن تحوي
     * القيمة المكررة - والاتنين ممكن يكونوا إيميل مستخدم.
     */
    public static function withoutQueryValues(string $message): string
    {
        if (! str_contains($message, 'SQLSTATE[')) {
            return $message;
        }

        return preg_replace(
            ['/ \(Connection: .*$/s', "/(entry|value:?) '.*?'(?= for )/s"],
            ['', "$1 '[removed]'"],
            $message
        ) ?? 'Database error (message removed).';
    }
}
