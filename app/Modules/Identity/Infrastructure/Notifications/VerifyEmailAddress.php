<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Laravel's verification email, sent from the queue once the registration
 * has committed. Sent inline, a mail provider that is down or slow turned
 * every signup into a 500 for an account that had in fact been created; now
 * the signup succeeds and the email is retried like any job.
 */
final class VerifyEmailAddress extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }
}
