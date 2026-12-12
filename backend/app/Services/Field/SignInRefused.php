<?php

namespace App\Services\Field;

use RuntimeException;

/** Why an instructor's sign-in was refused, with its HTTP status and API error code. */
class SignInRefused extends RuntimeException
{
    public function __construct(public readonly string $error, public readonly int $status, public readonly ?int $retryAfter = null)
    {
        parent::__construct($error);
    }

    public function message(): string
    {
        return match ($this->error) {
            'locked' => 'Too many wrong attempts. Try again in '.max(1, (int) ceil(($this->retryAfter ?? 60) / 60)).' minutes, or ask Operations to unlock your account.',
            'authenticator_not_set_up' => 'Your account isn’t set up yet. Use the setup link Operations gave you.',
            'account_suspended' => 'Your account is suspended. Contact Operations.',
            default => 'That email, password and code don’t match.',
        };
    }
}
