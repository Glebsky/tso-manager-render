<?php

declare(strict_types=1);

namespace App\Services\Game\Zone;

use App\Exceptions\GameServerErrorException;
use App\Exceptions\HomeZoneNotReadyException;
use App\Services\GameErrorResolver;

/**
 * Canonical home-zone response check shared by normal reads, recovery, and sync.
 */
final class HomeZoneResponseValidator
{
    /**
     * Confirm the game server acknowledged the zone call with errorCode === 0.
     *
     * @param  array<string, mixed>  $zone
     */
    public static function assertValidHeader(array $zone): void
    {
        $rawCode = $zone['errorCode'] ?? null;
        if ((! is_int($rawCode) && ! (is_string($rawCode) && ctype_digit($rawCode)))
            || (array_key_exists('server_response_confirmed', $zone) && $zone['server_response_confirmed'] !== true)) {
            throw HomeZoneNotReadyException::invalidResponse();
        }

        $errorCode = (int) $rawCode;
        if ($errorCode !== 0) {
            throw new GameServerErrorException($errorCode, GameErrorResolver::getMessage($errorCode));
        }
    }

    /**
     * Confirm the parsed zone snapshot actually contains the home island buildings.
     *
     * @param  array<string, mixed>  $zone
     * @return array<string, mixed>
     */
    public static function assertNonEmptyBuildings(array $zone): array
    {
        if (! is_array($zone['buildings'] ?? null) || $zone['buildings'] === []) {
            throw HomeZoneNotReadyException::emptyZone();
        }

        return $zone;
    }

    /**
     * Confirm both valid header and non-empty island snapshot.
     *
     * @param  array<string, mixed>  $zone
     * @return array<string, mixed>
     */
    public static function assertReady(array $zone): array
    {
        self::assertValidHeader($zone);

        return self::assertNonEmptyBuildings($zone);
    }
}
