<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * webhook من Clerk ما مرق توقيعه: المستخدمين ما عم يتزامنوا.
 *
 * للـ report() بس، ما بينرمى - الرد على Clerk بيضل 400.
 */
class ClerkWebhookRejected extends RuntimeException
{
    public function __construct(string $reason, int $secretsTried)
    {
        parent::__construct("Clerk webhook signature rejected: {$reason} (secrets tried: {$secretsTried}).");
    }
}
