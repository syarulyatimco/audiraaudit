<?php

namespace App\Services\Reader;

use RuntimeException;

/** A save or checkout that would overwrite someone else's work (HTTP 409). */
class CheckoutConflict extends RuntimeException
{
    /** @param  array<string, mixed>  $context */
    public function __construct(public readonly string $reason, string $message, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
