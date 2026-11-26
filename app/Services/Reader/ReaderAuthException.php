<?php

namespace App\Services\Reader;

use RuntimeException;

/** Token-exchange failure carrying an OAuth-style error code (authorization_pending, access_denied, …). */
class ReaderAuthException extends RuntimeException
{
    public function __construct(public readonly string $error)
    {
        parent::__construct($error);
    }
}
