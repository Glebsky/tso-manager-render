<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when CMD_ZONE_LOGIN(1002) did not confirm a populated home island yet.
 */
final class HomeZoneNotReadyException extends RuntimeException
{
    public static function invalidResponse(): self
    {
        return new self('Cannot confirm home zone login: invalid response');
    }

    public static function emptyZone(): self
    {
        return new self('Cannot confirm home zone login: empty zone');
    }
}
