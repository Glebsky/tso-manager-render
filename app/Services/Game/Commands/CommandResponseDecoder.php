<?php

declare(strict_types=1);

namespace App\Services\Game\Commands;

use App\Services\ZoneParserService;
use Throwable;

/** A decoded AMF envelope is not necessarily a server acknowledgement. */
final readonly class CommandResponseDecoder
{
    public function __construct(private ZoneParserService $parser) {}

    public function errorCode(string $raw): ?int
    {
        try {
            $data = $this->parser->parse($raw);

            return ($data['server_response_confirmed'] ?? false) === true
                && isset($data['errorCode']) && is_int($data['errorCode'])
                    ? $data['errorCode'] : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Decode an action response errorCode without masking parse failures as 0.
     * Rejects explicit `server_response_confirmed === false` while allowing
     * simplified test doubles that omit the key.
     */
    public function decodedErrorCode(string $raw): ?int
    {
        try {
            $data = $this->parser->parse($raw);
            if (array_key_exists('server_response_confirmed', $data) && $data['server_response_confirmed'] !== true) {
                return null;
            }

            $rawCode = $data['errorCode'] ?? null;
            if (is_int($rawCode)) {
                return $rawCode;
            }
            if (is_string($rawCode) && ctype_digit($rawCode)) {
                return (int) $rawCode;
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }
}
