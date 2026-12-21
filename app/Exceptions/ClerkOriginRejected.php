<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * توكن سليم وموقّع صح، بس دومينه مش موجود بـ CLERK_ALLOWED_ORIGINS.
 *
 * غالباً إعداد ناقص عالسيرفر: كل مستخدمين هالدومين بياخدوا 401 بدون أي أثر.
 * للـ report() بس، ما بينرمى.
 */
class ClerkOriginRejected extends RuntimeException
{
    public function __construct(public readonly string $origin)
    {
        parent::__construct("Valid Clerk token rejected: origin {$origin} is not in CLERK_ALLOWED_ORIGINS.");
    }
}
