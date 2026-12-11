<?php

declare(strict_types=1);

namespace App\Services\Amf\Transport;

use App\Exceptions\GameServerMaintenanceException;
use App\Exceptions\SessionBusyException;
use App\Exceptions\SessionExpiredException;
use App\Models\Account;
use App\Services\Amf\Amf3Encoder;
use App\Services\Amf\Vo\flex_messaging_messages_RemotingMessage;
use App\Services\TsoAuthService;
use App\Support\Http\TsoCurlHelper;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Random\RandomException;

class HttpTsoClient implements TsoClientInterface
{
    /** @var array<string, array{url: string, cookie_file: string, ds_id: string, auth_token: string, resolved_at: float}> */
    private array $clients = [];

    /**
     * Per-account fallback DSIds extracted during authentication.
     * Stored strictly per account ID to eliminate cross-account pollution.
     *
     * @var array<int, string>
     */
    private array $dsIds = [];

    public function __construct(
        private readonly TsoAuthService $authService,
    ) {}

    public function setDsId(string $dsId, ?int $accountId = null): void
    {
        if ($accountId !== null) {
            $this->dsIds[$accountId] = $dsId;
        } else {
            $this->dsIds[0] = $dsId;
        }
    }

    /**
     * Drop cached in-memory transport state for the current process.
     * Pass an account id to drop only that account's entries; omit it to drop everything.
     * Does NOT invalidate the shared cache across processes.
     */
    public function resetClients(?int $accountId = null): void
    {
        if ($accountId === null) {
            $this->clients = [];
            $this->dsIds = [];

            return;
        }

        $prefix = $accountId.':';

        foreach (array_keys($this->clients) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->clients[$key]);
            }
        }

        unset($this->dsIds[$accountId]);
    }

    /**
     * Invalidate the shared game session for an account across every process.
     * Bumps the generation counter so all workers and web processes will resolve
     * a fresh session on their next call.
     */
    public function invalidateSession(int $accountId): void
    {
        $this->resetClients($accountId);

        Cache::put(
            "tso:amf_gen:{$accountId}",
            $this->sessionGeneration($accountId) + 1,
            now()->addDay(),
        );

        Log::debug("[TsoAmf] Invalidated shared game session cache for account #{$accountId} (gen {$this->sessionGeneration($accountId)})");
    }

    private function sessionGeneration(int $accountId): int
    {
        return (int) Cache::remember("tso:amf_gen:{$accountId}", now()->addDay(), static fn (): int => 1);
    }

    private function sharedSessionKey(int $accountId, int $zoneId): string
    {
        return sprintf('tso:amf_session:%d:%d:%d', $accountId, $this->sessionGeneration($accountId), $zoneId);
    }

    private function sharedDsIdKey(int $accountId): string
    {
        return sprintf('tso:amf_dsid:%d:%d', $accountId, $this->sessionGeneration($accountId));
    }

    private function readSharedDsId(int $accountId, string $authToken): ?string
    {
        $record = Cache::get($this->sharedDsIdKey($accountId));

        if (! is_array($record)
            || ! is_string($record['ds_id'] ?? null)
            || ! is_string($record['auth_token'] ?? null)
            || $record['ds_id'] === ''
            || $record['ds_id'] === 'nil'
            || $record['auth_token'] !== $authToken
        ) {
            return null;
        }

        return $record['ds_id'];
    }

    private function writeSharedDsId(int $accountId, string $dsId, string $authToken): void
    {
        if ($dsId === '' || $dsId === 'nil') {
            return;
        }

        Cache::put(
            $this->sharedDsIdKey($accountId),
            [
                'ds_id' => $dsId,
                'auth_token' => $authToken,
            ],
            now()->addSeconds((int) config('game.session_ttl_seconds', 300)),
        );
    }

    /**
     * Read the game session shared by every process (scheduler, queue worker,
     * web requests). Records are bound to the web auth token they were created
     * with, so a re-login automatically invalidates them.
     *
     * @return array{url: string, cookie_file: string, ds_id: string, auth_token: string, resolved_at: float}|null
     */
    private function readSharedSession(int $accountId, int $zoneId, string $authToken): ?array
    {
        $record = Cache::get($this->sharedSessionKey($accountId, $zoneId));

        if (! is_array($record)
            || ! isset($record['url'], $record['cookie_file'], $record['ds_id'], $record['auth_token'], $record['resolved_at'])
            || ! is_string($record['url'])
            || ! is_string($record['cookie_file'])
            || ! is_string($record['ds_id'])
            || ! is_string($record['auth_token'])
            || ! is_numeric($record['resolved_at'])
            || $record['auth_token'] !== $authToken
        ) {
            return null;
        }

        return [
            'url' => $record['url'],
            'cookie_file' => $record['cookie_file'],
            'ds_id' => $record['ds_id'],
            'auth_token' => $record['auth_token'],
            'resolved_at' => (float) $record['resolved_at'],
        ];
    }

    /**
     * @param  array{url: string, cookie_file: string, ds_id: string, auth_token: string, resolved_at: float}  $session
     */
    private function writeSharedSession(int $accountId, int $zoneId, array $session): void
    {
        Cache::put(
            $this->sharedSessionKey($accountId, $zoneId),
            $session,
            now()->addSeconds((int) config('game.session_ttl_seconds', 300)),
        );
    }

    /**
     * The game server assigns the real DSId and echoes it back in the AMF
     * acknowledge headers. Reusing the value derived from the load-server hash
     * keeps pointing at a session the server has already superseded, which it
     * reports as error 1012.
     */
    private function extractDsIdFromResponse(string $response): ?string
    {
        if ($response === '') {
            return null;
        }

        $pattern = '/DSId.{0,12}?([0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12})/s';

        return preg_match($pattern, $response, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * The reference client treats an "ERROR" body from bb/authenticate as a dead
     * session (client/login.xaml.cs, FastAuth). 401/403 and 3xx redirects to the
     * login page mean the same thing.
     *
     * Everything else (500, 502, timeouts) is transient and must NOT trigger a
     * re-login: a re-login would create yet another game session.
     */
    private function isSessionRejected(int $status, string $body): bool
    {
        if (str_contains($body, 'ERROR')) {
            return true;
        }

        return in_array($status, [401, 403], true) || ($status >= 300 && $status < 400);
    }

    private function isMaintenanceResponse(int $status, string $body): bool
    {
        if ($status === 503) {
            return true;
        }

        $lower = strtolower($body);

        return str_contains($lower, 'maintenance') || str_contains($lower, 'wartung') || str_contains($lower, 'обслуживан');
    }

    /**
     * @throws Exception
     */
    public function resolveServerUrl(Account $account, int $targetZoneId = 0, ?string &$dsId = null): string
    {
        $lsUrl = (string) $account->bb_url;
        if (! TsoCurlHelper::isValidBbUrl($lsUrl)) {
            throw new \RuntimeException("Invalid or unsupported URL scheme or host for account bb_url: {$lsUrl}");
        }

        $dsoAuthUser = (string) $account->dso_auth_user;
        $dsoAuthToken = (string) $account->dso_auth_token;
        $cookieFile = $this->authService->getCookieFile($account);
        if ($cookieFile === '') {
            throw new \RuntimeException("Cookie file for account #{$account->id} cannot be empty.");
        }

        Log::debug("[TsoAmf] Resolving real AMF server: bbUrl={$lsUrl}, user={$dsoAuthUser}, targetZoneId={$targetZoneId}");

        $amfServerUrl = TsoCurlHelper::isUnifiedLoadServerUrl($lsUrl)
            ? $this->resolveUnifiedServerUrl($lsUrl, $targetZoneId, $dsoAuthUser, $dsoAuthToken, $cookieFile)
            : $this->resolveLegacyServerUrl($account, $lsUrl, $targetZoneId, $dsoAuthUser, $dsoAuthToken, $cookieFile);

        if (! str_starts_with($amfServerUrl, 'http')) {
            if (str_starts_with($amfServerUrl, '//')) {
                $amfServerUrl = 'https:'.$amfServerUrl;
            } else {
                $amfServerUrl = rtrim($lsUrl, '/').$amfServerUrl;
            }
        }

        Log::debug("[TsoAmf] Real AMF server resolved: {$amfServerUrl}");

        return $amfServerUrl;
    }

    private function loadServerMaxRetries(): int
    {
        $defaultMaxRetries = app()->runningInConsole() ? 20 : 6;
        $configuredMaxRetries = config('game.load_server_max_retries');

        return max(1, (int) ($configuredMaxRetries ?? $defaultMaxRetries));
    }

    private function retryDelaySeconds(?int $suggestedSeconds = null): int
    {
        $configuredDelay = config('game.load_server_retry_delay_seconds');
        if ($configuredDelay !== null) {
            return max(0, (int) $configuredDelay);
        }

        if ($suggestedSeconds !== null && $suggestedSeconds > 0) {
            return min(10, $suggestedSeconds);
        }

        return 2;
    }

    /**
     * Resolve GameServer AMF URL via CipSoft's Unified Load Server (POST .../zones/{zoneId}).
     *
     * @throws Exception
     */
    private function resolveUnifiedServerUrl(
        string $lsUrl,
        int $targetZoneId,
        string $dsoAuthUser,
        string $dsoAuthToken,
        string $cookieFile,
    ): string {
        $maxRetries = $this->loadServerMaxRetries();
        $requestUrl = rtrim($lsUrl, '/').'/zones/'.$targetZoneId;
        $postFields = http_build_query([
            'DSOAUTHUSER' => $dsoAuthUser,
            'DSOAUTHTOKEN' => $dsoAuthToken,
        ]);

        $lsStatus = 0;
        $lsRes = '';
        $decoded = null;
        $consecutiveTransportErrors = 0;

        for ($i = 0; $i < $maxRetries; $i++) {
            $ch = TsoCurlHelper::init($requestUrl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $postFields,
                CURLOPT_COOKIEFILE => $cookieFile,
                CURLOPT_COOKIEJAR => $cookieFile,
                CURLOPT_HTTPHEADER => array_merge(
                    ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
                    TsoCurlHelper::defaultFlashHeaders(),
                ),
            ]);

            $lsRes = (string) curl_exec($ch);
            $lsStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $decoded = json_decode($lsRes, true);
            $errorCode = is_array($decoded) && is_string($decoded['code'] ?? null) ? $decoded['code'] : null;
            $state = is_array($decoded) && is_string($decoded['state'] ?? null) ? $decoded['state'] : null;

            Log::debug("[TsoAmf] ULS load server attempt {$i}: HTTP {$lsStatus}, URL {$requestUrl}, response: ".substr($lsRes, 0, 300));

            if (in_array($lsStatus, [401, 403], true)
                || $errorCode === 'invalid_token'
                || ($lsStatus >= 300 && $lsStatus < 400)
            ) {
                throw new SessionExpiredException("Load Server returned status {$lsStatus}: session expired or invalid.");
            }

            if ($this->isMaintenanceResponse($lsStatus, $lsRes)
                || in_array($errorCode, ['maintenance', 'realm_unavailable'], true)
            ) {
                throw GameServerMaintenanceException::fromResponse($lsStatus, $lsRes);
            }

            if ($lsStatus === 200 && $state === 'assigned' && is_string($decoded['url'] ?? null) && trim($decoded['url']) !== '') {
                return str_replace(':123443', '', trim($decoded['url']));
            }

            if ($lsStatus === 0 || $lsStatus >= 500) {
                $consecutiveTransportErrors++;
                if ($consecutiveTransportErrors >= 2) {
                    $lsError = curl_error($ch);

                    throw new \RuntimeException(
                        "Load server unavailable (HTTP {$lsStatus}".($lsError !== '' ? ": {$lsError}" : '').').'
                    );
                }
            } elseif ($lsStatus >= 400 && $lsStatus !== 429) {
                throw new \RuntimeException("Load server rejected request (HTTP {$lsStatus}): ".substr($lsRes, 0, 200));
            } else {
                $consecutiveTransportErrors = 0;
            }

            if ($state !== 'queued' && $lsStatus !== 202) {
                Log::warning("[TsoAmf] Unexpected ULS status {$lsStatus}, response: ".substr($lsRes, 0, 200));
            }

            $suggestedRetry = is_array($decoded) && isset($decoded['retryAfter']) && is_numeric($decoded['retryAfter'])
                ? (int) $decoded['retryAfter']
                : null;
            $delay = $this->retryDelaySeconds($suggestedRetry);

            if ($i < $maxRetries - 1 && $delay > 0) {
                sleep($delay);
            }
        }

        if (is_array($decoded) && (
            ($decoded['state'] ?? null) === 'queued'
            || isset($decoded['queuePosition'], $decoded['queueLength'])
        )) {
            throw GameServerMaintenanceException::fromResponse($lsStatus, $lsRes);
        }

        throw new \RuntimeException("Timeout waiting for Load Server. Last status: {$lsStatus}, Resp: {$lsRes}");
    }

    /**
     * Resolve GameServer AMF URL via legacy Load Server (/authenticate + /Z{ms}).
     *
     * @throws Exception
     */
    private function resolveLegacyServerUrl(
        Account $account,
        string $lsUrl,
        int $targetZoneId,
        string $dsoAuthUser,
        string $dsoAuthToken,
        string $cookieFile,
    ): string {
        $authUrl = rtrim($lsUrl, '/').'/authenticate';
        $chAuth = TsoCurlHelper::init($authUrl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'DSOAUTHUSER' => $dsoAuthUser,
                'DSOAUTHTOKEN' => $dsoAuthToken,
            ]),
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_HTTPHEADER => array_merge(
                ['Content-Type: application/x-www-form-urlencoded'],
                TsoCurlHelper::defaultFlashHeaders(),
            ),
        ]);
        $authRes = (string) curl_exec($chAuth);
        $authStatus = (int) curl_getinfo($chAuth, CURLINFO_HTTP_CODE);

        Log::debug("[TsoAmf] Load server authentication: HTTP {$authStatus}, response: ".trim($authRes));

        if ($this->isSessionRejected($authStatus, $authRes)) {
            throw new SessionExpiredException(
                "Load server rejected the stored session for account #{$account->id} (HTTP {$authStatus})."
            );
        }

        if ($this->isMaintenanceResponse($authStatus, $authRes)) {
            throw GameServerMaintenanceException::fromResponse($authStatus, $authRes);
        }

        if ($authStatus === 0 || $authStatus >= 500) {
            $authError = curl_error($chAuth);

            throw new \RuntimeException(
                "Load server authentication unavailable (HTTP {$authStatus}".($authError !== '' ? ": {$authError}" : '').').'
            );
        }

        if ($authStatus !== 200) {
            Log::warning("[TsoAmf] Unexpected load server authentication status for account #{$account->id}: HTTP {$authStatus}");
        }

        $maxRetries = $this->loadServerMaxRetries();
        $retryDelaySeconds = $this->retryDelaySeconds();
        $lsStatus = 0;
        $lsRes = '';
        $amfServerUrl = '';
        $consecutiveTransportErrors = 0;

        for ($i = 0; $i < $maxRetries; $i++) {
            $requestUrl = rtrim($lsUrl, '/').'/Z'.(int) round(microtime(true) * 1000);
            $data = http_build_query([
                'zoneID' => $targetZoneId,
                'DSOAUTHTOKEN' => $dsoAuthToken,
                'DSOAUTHUSER' => $dsoAuthUser,
            ]);

            $ch = TsoCurlHelper::init($requestUrl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $data,
                CURLOPT_COOKIEFILE => $cookieFile,
                CURLOPT_COOKIEJAR => $cookieFile,
                CURLOPT_HTTPHEADER => array_merge(
                    ['Content-Type: application/x-www-form-urlencoded'],
                    TsoCurlHelper::defaultFlashHeaders(),
                ),
            ]);

            $lsRes = (string) curl_exec($ch);
            $lsStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            Log::debug("[TsoAmf] Load server attempt {$i}: HTTP {$lsStatus}, URL {$requestUrl}, response: ".substr($lsRes, 0, 300));

            if ($this->isMaintenanceResponse($lsStatus, $lsRes)) {
                throw GameServerMaintenanceException::fromResponse($lsStatus, $lsRes);
            }

            if (in_array($lsStatus, [401, 403], true) || ($lsStatus >= 300 && $lsStatus < 400)) {
                throw new SessionExpiredException("Load Server returned status {$lsStatus}: session expired or invalid.");
            }

            if ($lsStatus === 200) {
                $amfServerUrl = str_replace(':123443', '', trim($lsRes));
                break;
            }

            if ($lsStatus === 0 || $lsStatus >= 500) {
                $consecutiveTransportErrors++;
                if ($consecutiveTransportErrors >= 2) {
                    $lsError = curl_error($ch);

                    throw new \RuntimeException(
                        "Load server unavailable (HTTP {$lsStatus}".($lsError !== '' ? ": {$lsError}" : '').').'
                    );
                }
            } else {
                $consecutiveTransportErrors = 0;
            }

            if ($lsStatus !== 202) {
                Log::warning("[TsoAmf] Unexpected load server status {$lsStatus}, response: ".substr($lsRes, 0, 200));
            }

            if ($i < $maxRetries - 1 && $retryDelaySeconds > 0) {
                sleep($retryDelaySeconds);
            }
        }

        if ($amfServerUrl === '') {
            if ($lsStatus === 202 || str_contains($lsRes, 'queuePos') || str_contains($lsRes, 'queueSize')) {
                throw GameServerMaintenanceException::fromResponse($lsStatus, $lsRes);
            }

            throw new \RuntimeException("Timeout waiting for Load Server. Last status: {$lsStatus}, Resp: {$lsRes}");
        }

        return $amfServerUrl;
    }

    /**
     * @throws SessionBusyException when the per-account lock is held by another process (FR-008)
     * @throws RandomException
     * @throws Exception transport / session errors from dispatchCommand()
     */
    public function sendCommand(Account $account, mixed $dServerCall, string $destination = 'SMC', string $operation = 'ExecuteServerCall', ?string $source = 'com.bluebyte.game.servlet.EventHandler', ?int $targetZoneId = null): string
    {
        $accountId = $account->id;
        $waitSeconds = (int) config('game.session_lock_wait_seconds', 20);
        $lock = Cache::lock("tso:amf_lock:{$accountId}", (int) config('game.session_lock_ttl_seconds', 130));

        // INV-004: at most one AMF command in flight per account. If the lock
        // is not acquired the command is NOT sent — running it in parallel with
        // the lock holder is precisely what creates a competing game session
        // (error 1012). The caller retries later (FR-008).
        try {
            $lock->block($waitSeconds);
        } catch (LockTimeoutException) {
            Log::warning("[TsoAmf] Session lock for account #{$accountId} not acquired within {$waitSeconds}s; command [{$operation}] not sent");

            throw SessionBusyException::forAccount($accountId, 'amf', $waitSeconds);
        }

        try {
            return $this->dispatchCommand($account, $targetZoneId ?? 0, $dServerCall, $destination, $operation, $source);
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws RandomException
     * @throws Exception
     * @throws Exception
     * @throws Exception
     * @throws Exception
     * @throws Exception
     */
    private function dispatchCommand(Account $account, int $zoneId, mixed $dServerCall, string $destination, string $operation, ?string $source): string
    {
        $accountId = $account->id;
        $clientKey = $accountId.':'.$zoneId;
        $authToken = (string) $account->dso_auth_token;
        $ttl = (float) config('game.session_ttl_seconds', 300);

        $session = $this->clients[$clientKey] ?? null;

        if ($session !== null && ($session['auth_token'] !== $authToken || (microtime(true) - $session['resolved_at']) > $ttl)) {
            $session = null;
        }

        if ($session === null) {
            $session = $this->readSharedSession($accountId, $zoneId, $authToken);

            if ($session !== null) {
                Log::debug("[TsoAmf] Reusing shared game session for account #{$accountId} (zone {$zoneId}) with DSId {$session['ds_id']}");
            }
        }

        if ($session === null) {
            $dsId = 'nil';
            $amfServerUrl = $this->resolveServerUrl($account, $zoneId, $dsId);

            $resolvedDsId = ($dsId !== null && $dsId !== 'nil')
                ? $dsId
                : ($this->dsIds[$accountId] ?? $this->readSharedDsId($accountId, $authToken) ?? 'nil');
            $cookieFile = $this->authService->getCookieFile($account);
            if ($cookieFile === '' || $amfServerUrl === '') {
                throw new \RuntimeException('Invalid AMF server URL or cookie file.');
            }

            $session = [
                'url' => $amfServerUrl,
                'cookie_file' => $cookieFile,
                'ds_id' => $resolvedDsId,
                'auth_token' => $authToken,
                'resolved_at' => microtime(true),
            ];

            if ($resolvedDsId !== 'nil') {
                $this->dsIds[$accountId] = $resolvedDsId;
                $this->writeSharedDsId($accountId, $resolvedDsId, $authToken);
            }

            $this->writeSharedSession($accountId, $zoneId, $session);
        }

        $this->clients[$clientKey] = $session;
        $client = $session;
        $clientDsId = $client['ds_id'] !== '' ? $client['ds_id'] : 'nil';

        Log::debug("[TsoAmf] Sending command [{$operation}] for account #{$accountId} (zone {$zoneId}) with DSId {$clientDsId}");

        $message = new flex_messaging_messages_RemotingMessage;
        $message->destination = $destination;
        $message->operation = $operation;
        $message->source = $source;
        $message->messageId = sprintf(
            '%04X%04X-%04X-%04X-%04X-%04X%04X%04X',
            random_int(0, 65535), random_int(0, 65535),
            random_int(0, 65535), random_int(16384, 20479),
            random_int(32768, 49151),
            random_int(0, 65535), random_int(0, 65535), random_int(0, 65535)
        );
        $message->headers = (object) [
            'DSId' => $clientDsId,
            'DSEndpoint' => 'SMC-Endpoint',
        ];
        $message->body = [$dServerCall];

        $encoder = new Amf3Encoder;
        $encoder->encode([$message]);
        $amf3Body = $encoder->getOutput();

        $amf0Envelope = $this->wrapAmf0Remoting($amf3Body);

        $startTime = microtime(true);

        if ($client['url'] === '' || $client['cookie_file'] === '') {
            throw new \RuntimeException('Invalid client URL or cookie file.');
        }

        $ch = TsoCurlHelper::init($client['url'], [
            // A redirect cannot confirm a mutation and must never replay its POST.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEFILE => $client['cookie_file'],
            CURLOPT_COOKIEJAR => $client['cookie_file'],
            CURLOPT_HTTPHEADER => array_merge(
                [
                    'Content-Type: application/x-amf',
                    'Accept: */*',
                ],
                TsoCurlHelper::defaultFlashHeaders(),
                [
                    'x-flash-version: 11,4,402,287',
                ],
            ),
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $amf0Envelope,
        ]);

        $response = (string) curl_exec($ch);
        $durationMs = (int) round((microtime(true) - $startTime) * 1000);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($error) {
            Log::error("[TsoAmf] Command [{$operation}] for account #{$accountId} failed after {$durationMs}ms with cURL error: {$error}");
            throw new \RuntimeException('AMF cURL Error: '.$error);
        }
        if ($httpCode >= 300 && $httpCode < 400) {
            Log::warning("[TsoAmf] Command [{$operation}] for account #{$accountId} returned HTTP {$httpCode}; outcome unconfirmed, redirect not followed");
            throw new \RuntimeException("AMF command outcome unconfirmed (HTTP {$httpCode}); redirect not followed.");
        }
        if ($httpCode !== 200) {
            Log::error("[TsoAmf] Command [{$operation}] for account #{$accountId} returned HTTP {$httpCode} after {$durationMs}ms. Response: ".substr($response, 0, 300));
            throw new \RuntimeException("AMF Server returned HTTP {$httpCode}. Response: ".$response);
        }

        Log::debug("[TsoAmf] Command [{$operation}] for account #{$accountId} completed in {$durationMs}ms (HTTP {$httpCode}, ".strlen($response).' bytes)');

        $serverDsId = $this->extractDsIdFromResponse($response);

        if ($serverDsId !== null && $serverDsId !== $client['ds_id']) {
            Log::debug("[TsoAmf] Game server assigned DSId {$serverDsId} for account #{$accountId} (was {$clientDsId})");

            $session['ds_id'] = $serverDsId;
            $this->dsIds[$accountId] = $serverDsId;
        }

        // Sliding TTL: a session that keeps being used must not expire, because
        // re-resolving it creates a brand-new game session (error 1012). This
        // runs inside the per-account lock taken by sendCommand().
        $session['resolved_at'] = microtime(true);
        $this->clients[$clientKey] = $session;
        $this->writeSharedSession($accountId, $zoneId, $session);
        $this->writeSharedDsId($accountId, $session['ds_id'], $authToken);

        return $response;
    }

    private function wrapAmf0Remoting(string $amf3Body, string $targetUri = 'null', string $responseUri = '/1'): string
    {
        $out = pack('n', 3);
        $out .= pack('n', 0);
        $out .= pack('n', 1);
        $out .= pack('n', strlen($targetUri)).$targetUri;
        $out .= pack('n', strlen($responseUri)).$responseUri;
        $out .= pack('N', 0xFFFFFFFF);
        $out .= chr(0x11);
        $out .= $amf3Body;

        return $out;
    }
}
