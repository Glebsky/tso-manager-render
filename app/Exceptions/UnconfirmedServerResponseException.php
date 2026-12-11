<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The game server answered without confirming the response (or with a
 * malformed header). This is a not-ready/garbled reply, not a broken session,
 * so it must be retried without a forced re-login.
 */
final class UnconfirmedServerResponseException extends RuntimeException
{
    public static function unconfirmed(string $what): self
    {
        return new self("{$what} response unconfirmed by server.");
    }

    public static function malformedErrorCode(string $what): self
    {
        return new self("{$what} response returned malformed error code.");
    }
}
