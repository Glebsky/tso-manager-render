<?php

declare(strict_types=1);

namespace App\Services\Market\Sync;

use App\Exceptions\AuthChallengeException;
use App\Exceptions\GameServerErrorException;
use App\Exceptions\GameServerMaintenanceException;
use App\Exceptions\SessionBusyException;
use App\Exceptions\SessionExpiredException;
use App\Exceptions\UnconfirmedServerResponseException;
use App\Models\Account;
use App\Services\Game\Session\GameSessionRecovery;
use App\Services\TsoAmfService;
use App\Services\TsoAuthService;
use Exception;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Service responsible for fetching raw AMF market data and executing Python parser.
 */
readonly class MarketOfferFetcher
{
    public function __construct(
        private TsoAuthService $authService,
        private TsoAmfService $amfService,
        private GameSessionRecovery $sessionRecovery,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function fetch(Account $account, callable $logCallback): array
    {
        $identityRecovered = false;
        $hasResetSession = $this->ensureAuthenticatedWithRecovery($account, $logCallback, $identityRecovered);

        $maxRetries = 3;
        $retryDelay = 3;
        $parsed = null;
        $errorCode = 0;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $attemptIdentity = $this->sessionRecovery->currentIdentity($account);
            try {
                $logCallback('INFO', __('logs.market.fetch_attempt', ['attempt' => $attempt, 'max' => $maxRetries]));
                $rawAmf = $this->amfService->getMarketOffers($account);
                $parsed = $this->parseMarketPayload($rawAmf);

                // session-readiness: an unconfirmed or malformed response is not an empty market.
                if (array_key_exists('server_response_confirmed', $parsed) && $parsed['server_response_confirmed'] !== true) {
                    throw UnconfirmedServerResponseException::unconfirmed('Market');
                }

                $rawCode = $parsed['errorCode'] ?? null;
                if ($rawCode === null && ! array_key_exists('offers', $parsed)) {
                    throw UnconfirmedServerResponseException::unconfirmed('Market');
                }
                if ($rawCode !== null && ! is_int($rawCode) && ! (is_string($rawCode) && ctype_digit($rawCode))) {
                    throw UnconfirmedServerResponseException::malformedErrorCode('Market');
                }

                $errorCode = (int) ($rawCode ?? 0);

                if ($errorCode === 1012) {
                    // Superseded game session, same policy as GameSessionGuard:
                    // take it over like a fresh client, then one forced login.
                    if (! $identityRecovered && $attempt < $maxRetries) {
                        $identityRecovered = true;
                        $logCallback('WARNING', __('logs.market.zone_loading_retry', ['delay' => 0]));
                        $this->sessionRecovery->renewGameIdentity($account, $attemptIdentity);
                        $this->sessionRecovery->enterHomeZone($account);

                        continue;
                    }
                    if (! $hasResetSession && $attempt < $maxRetries) {
                        $logCallback('WARNING', __('logs.market.session_expired_retry', ['code' => $errorCode]));
                        $this->reloginOnce($account, $identityRecovered);
                        $hasResetSession = true;

                        continue;
                    }
                    $logCallback('WARNING', __('logs.market.zone_loading_retry', ['delay' => $retryDelay]));
                    Sleep::for($retryDelay)->seconds();

                    continue;
                }

                if ($errorCode === 1005) {
                    if ($hasResetSession) {
                        throw new RuntimeException(__('ui.sync.session_intercepted_market', ['code' => $errorCode]));
                    }
                    $logCallback('WARNING', __('logs.market.session_expired_retry', ['code' => $errorCode]));
                    $this->reloginOnce($account, $identityRecovered);
                    $hasResetSession = true;

                    continue;
                }

                break;
            } catch (Exception $attemptEx) {
                $logCallback('WARNING', __('logs.market.attempt_failed', ['attempt' => $attempt, 'max' => $maxRetries, 'error' => $attemptEx->getMessage()]));
                if ($attempt === $maxRetries
                    || $attemptEx instanceof AuthChallengeException
                    || $attemptEx instanceof GameServerMaintenanceException
                    || $this->authService->isCaptchaOr2faError($attemptEx->getMessage())
                ) {
                    throw $attemptEx;
                }

                // FR-009: the AMF layer no longer re-logs in by itself; this is
                // the single place where market sync does it, at most once.
                if ($this->canAttemptRelogin($attemptEx) && ! $hasResetSession) {
                    $logCallback('WARNING', $attemptEx instanceof SessionExpiredException
                        ? __('logs.market.session_expired_retry', ['code' => 'session'])
                        : __('logs.market.session_recovery_retry', ['error' => $attemptEx->getMessage()])
                    );
                    $this->reloginOnce($account, $identityRecovered);
                    $hasResetSession = true;

                    continue;
                }

                Sleep::for($retryDelay)->seconds();
            }
        }

        if ($errorCode !== 0) {
            throw new RuntimeException("Server returned error code {$errorCode} during market sync.");
        }

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * Authenticate before fetching market offers; when verification or transport
     * fails during sync, reset the stale session and create a fresh one once.
     *
     * @throws Exception
     */
    private function ensureAuthenticatedWithRecovery(Account $account, callable $logCallback, bool &$identityRecovered): bool
    {
        try {
            $this->authService->ensureAuthenticated($account);

            return false;
        } catch (Exception $e) {
            if (! $this->canAttemptRelogin($e)) {
                throw $e;
            }

            $logCallback('WARNING', __('logs.market.session_recovery_retry', ['error' => $e->getMessage()]));
            $this->reloginOnce($account, $identityRecovered);

            return true;
        }
    }

    /**
     * Determine whether an error permits resetting the session and logging in again.
     */
    private function canAttemptRelogin(Exception $e): bool
    {
        if ($e instanceof AuthChallengeException
            || $e instanceof SessionBusyException
            || $e instanceof GameServerMaintenanceException
            || $e instanceof UnconfirmedServerResponseException
        ) {
            return false;
        }

        return ! $this->authService->isCaptchaOr2faError($e->getMessage());
    }

    /**
     * The single forced login of a market sync: the same primitive every other
     * caller uses (drop web + shared game session, log in, confirm zone entry).
     *
     * @throws Exception
     */
    private function reloginOnce(Account $account, bool &$identityRecovered): void
    {
        $this->sessionRecovery->reauthenticate($account);
        $zoneIdentity = $this->sessionRecovery->currentIdentity($account);

        try {
            $this->sessionRecovery->enterHomeZone($account);
        } catch (GameServerErrorException $error) {
            if ((int) $error->getCode() !== 1012 || $identityRecovered) {
                throw $error;
            }

            $identityRecovered = true;
            $this->sessionRecovery->renewGameIdentity($account, $zoneIdentity);
            $this->sessionRecovery->enterHomeZone($account);
        }
    }

    /**
     * Parse raw AMF market payload via Python decoder.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    protected function parseMarketPayload(string $rawAmf): array
    {
        $scriptPath = storage_path('app/parse_market.py');
        if (! file_exists($scriptPath)) {
            throw new RuntimeException('parse_market.py not found in storage/app/');
        }

        $tmpFile = storage_path('app/temp_market_'.uniqid('', true).'.amf');
        file_put_contents($tmpFile, $rawAmf);

        try {
            $pythonBin = $this->findPython();
            $command = escapeshellarg($pythonBin).' -W ignore '.escapeshellarg($scriptPath).' '.escapeshellarg($tmpFile);

            $output = [];
            $exitCode = 0;

            exec($command.' 2>&1', $output, $exitCode);
            $outputStr = trim(implode("\n", $output));

            if ($exitCode !== 0) {
                throw new RuntimeException("parse_market.py failed: {$outputStr}");
            }

            $parsed = json_decode($outputStr, true, 512, JSON_THROW_ON_ERROR);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $firstBrace = strpos($outputStr, '{');
                $firstBracket = strpos($outputStr, '[');
                $start = false;
                if ($firstBrace !== false && $firstBracket !== false) {
                    $start = min($firstBrace, $firstBracket);
                } elseif ($firstBrace !== false) {
                    $start = $firstBrace;
                } elseif ($firstBracket !== false) {
                    $start = $firstBracket;
                }

                if ($start !== false) {
                    $lastBrace = strrpos($outputStr, '}');
                    $lastBracket = strrpos($outputStr, ']');
                    $end = max($lastBrace !== false ? $lastBrace : -1, $lastBracket !== false ? $lastBracket : -1);

                    if ($end > $start) {
                        $jsonSub = substr($outputStr, $start, $end - $start + 1);
                        $parsed = json_decode($jsonSub, true, 512, JSON_THROW_ON_ERROR);
                    }
                }
            }

            if (! is_array($parsed)) {
                throw new RuntimeException('Failed to decode JSON from parser: '.json_last_error_msg().'. Raw output: '.substr($outputStr, 0, 500));
            }

            return $parsed;
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * @throws Exception
     */
    private function findPython(): string
    {
        foreach (['python', 'python3', 'py'] as $bin) {
            $out = [];
            $code = 0;
            exec(escapeshellarg($bin).' --version 2>&1', $out, $code);
            if ($code === 0) {
                return $bin;
            }
        }
        throw new RuntimeException('Python not found in system PATH.');
    }
}
