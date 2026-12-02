<?php

namespace App\Services\Newsletter;

use RuntimeException;
use Throwable;

/**
 * A user-facing image library failure; $status is the HTTP status to answer with.
 */
class MediaException extends RuntimeException
{
    public function __construct(public int $status, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
