<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountStatus;
use App\Exceptions\AuthChallengeException;
use App\Exceptions\SessionBusyException;
use App\Models\Account;
use App\Services\Auth\TsoPlayPageParser;
use App\Services\Auth\UbisoftConnectAuthClient;
use App\Support\Http\TsoCurlHelper;
use App\Support\Security\CredentialRedactor;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class TsoAuthService
{
    private readonly TsoPlayPageParser $playPageParser;

    private readonly UbisoftConnectAuthClient $ubiClient;

    public function __construct(
        ?TsoPlayPageParser $playPageParser = null,
        ?UbisoftConnectAuthClient $ubiClient = null,
    ) {
        $this->playPageParser = $playPageParser ?? new TsoPlayPageParser;
        $this->ubiClient = $ubiClient ?? new UbisoftConnectAuthClient($this->playPageParser);
    }

    /**
     * Server configurations per region.
     *
     * @var array<string, array{domain: string, uplay: string, main: string, play: string}>
     */
    private const array SERVERS = [
        'de' => ['domain' => 'https://www.diesiedleronline.de',       'uplay' => '/de/api/user/uplay', 'main' => '/de/startseite',                                             'play' => '/de/spielen'],
        'us' => ['domain' => 'https://www.thesettlersonline.net',     'uplay' => '/en/api/user/uplay', 'main' => '/en/homepage',                                               'play' => '/en/play'],
        'en' => ['domain' => 'https://www.thesettlersonline.com',     'uplay' => '/en/api/user/uplay', 'main' => '/en/homepage',                                               'play' => '/en/play'],
        'fr' => ['domain' => 'https://www.thesettlersonline.fr',      'uplay' => '/fr/api/user/uplay', 'main' => '/fr/page-de-d%C3%A9marrage',                                 'play' => '/fr/jouer'],
        'ru' => ['domain' => 'https://www.thesettlersonline.ru',      'uplay' => '/ru/api/user/uplay', 'main' => '/ru/%D0%B3%D0%BB%D0%B0%D0%B2%D0%BD%D0%B0%D1%8F-%D1%81%D1%82%D1%80%D0%B0%D0%BD%D0%B8%D1%86%D0%B0', 'play' => '/ru/play'],
        'pl' => ['domain' => 'https://www.thesettlersonline.pl',      'uplay' => '/pl/api/user/uplay', 'main' => '/pl/strona-g%C5%82%C3%B3wna',                                'play' => '/pl/graj'],
        'es2' => ['domain' => 'https://www.thesettlersonline.es',      'uplay' => '/es/api/user/uplay', 'main' => '/es/p%C3%A1gina-de-inicio',                                  'play' => '/es/jugar'],
        'es' => ['domain' => 'https://www.juego-thesettlersonline.com', 'uplay' => '/es/api/user/uplay', 'main' => '/es/p%C3%A1gina-de-inicio',                                'play' => '/es/jugar'],
        'nl' => ['domain' => 'https://www.thesettlersonline.nl',      'uplay' => '/nl/api/user/uplay', 'main' => '/nl/homepage',                                               'play' => '/nl/play'],
        'cz' => ['domain' => 'https://www.thesettlersonline.cz',      'uplay' => '/cz/api/user/uplay', 'main' => '/cs/domovsk%C3%A1-str%C3%A1nka',                              'play' => '/cs/play'],
        'pt' => ['domain' => 'https://www.thesettlersonline.com.br',  'uplay' => '/pt/api/user/uplay', 'main' => '/pt/p%C3%A1gina-inicial',                                    'play' => '/pt/jogar'],
        'it' => ['domain' => 'https://www.thesettlersonline.it',      'uplay' => '/it/api/user/uplay', 'main' => '/it/homepage',                                               'play' => '/it/gioca'],
        'el' => ['domain' => 'https://www.thesettlersonline.gr',      'uplay' => '/el/api/user/uplay', 'main' => '/el/%CE%B1%CF%81%CF%87%CE%B9%CE%BA%CE%AE-%CF%83%CE%B5%CE%BB%CE%AF%CE%B4%CE%B1', 'play' => '/el/play'],
        'ro' => ['domain' => 'https://www.thesettlersonline.ro',      'uplay' => '/ro/api/user/uplay', 'main' => '/ro/pagina-de-start',                                        'play' => '/ro/play'],
        'ts' => ['domain' => 'https://www.tsotesting.com',            'uplay' => '/en/api/user/uplay', 'main' => '/en/homepage',                                               'play' => '/en/play'],
    ];

    /**
     * Browser headers simulating a modern browser for web login and warmup to avoid bot CAPTCHA triggers.
     */
    private const array WEB_BROWSER_HEADERS = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'Accept-Language: ru-RU,ru;q=0.9,en-US;q=0.8,en;q=0.7',
        'Upgrade-Insecure-Requests: 1',
    ];

    /** Cache key prefix for the "session was verified recently" flag. */
    private const string SESSION_OK_KEY = 'tso:session_ok:';

    /** How long a positive verifySession() result is trusted, in seconds. */
    private const int SESSION_OK_TTL = 300;

    /** Cache key prefix remembering which login flow last succeeded. */
    private const string AUTH_FLOW_KEY = 'tso:auth_flow:';

    /**
     * Get the cookie file path for a given account.
     */
    public function getCookieFile(Account $account): string
    {
        $dir = storage_path('app/cookies');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $dir));
        }

        return $dir.'/account_'.$account->id.'.txt';
    }

    /**
     * Clear active session state (cookie files, verification flag, cooldowns, locks, flow overrides) for an account.
     */
    public function resetSession(Account $account): void
    {
        $cookieFile = $this->getCookieFile($account);
        if (is_file($cookieFile)) {
            @unlink($cookieFile);
        }

        $this->forgetSessionVerified($account);
        $this->clearCooldown($account);
        Cache::forget("tso:login_lock:{$account->id}");
        Cache::forget(self::AUTH_FLOW_KEY.$account->id);
        Cache::put("tso:session_invalidated:{$account->id}", true, 300);
    }

    /**
     * Authenticate the account and store tokens.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function login(Account $account): array
    {
        $waitSeconds = (int) config('game.session_lock_wait_seconds', 20);
        $lock = Cache::lock("tso:login_lock:{$account->id}", (int) config('game.session_lock_ttl_seconds', 130));

        // FR-008: two concurrent logins for one account each create a game
        // session and invalidate the other's (error 1012), so a login never
        // proceeds without the lock. The caller retries later.
        try {
            $lock->block($waitSeconds);
        } catch (LockTimeoutException) {
            Log::warning("[TsoAuth] Login lock for account #{$account->id} not acquired within {$waitSeconds}s; login not started");

            throw SessionBusyException::forAccount($account->id, 'login', $waitSeconds);
        }

        try {
            // Another process may have completed a full login while we were
            // waiting for the lock. Logging in again would create a second
            // game session and invalidate the fresh one (error 1012).
            $account->refresh();

            if (Cache::get(self::SESSION_OK_KEY.$account->id) === true) {
                Log::info("[TsoAuth] Reusing session established by another process for account #{$account->id}");

                return $this->sessionParams($account);
            }

            return $this->performLogin($account);
        } finally {
            $lock->release();
        }
    }

    /**
     * Internal login routine executing authentication against TSO server.
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function performLogin(Account $account): array
    {
        $cooldownKey = "account_login_cooldown:{$account->id}";
        if (Cache::has($cooldownKey)) {
            $reason = Cache::get($cooldownKey);

            throw AuthChallengeException::cooldown(is_string($reason) ? $reason : '');
        }

        $region = $account->region;
        if (! isset(self::SERVERS[$region])) {
            throw new RuntimeException("Invalid region: {$region}");
        }

        $server = self::SERVERS[$region];
        $cookieFile = $this->getCookieFile($account);

        // Read the learned flow BEFORE resetSession(): it forgets the cached
        // flow, which made every login start with a failing legacy attempt for
        // Ubisoft-only accounts and pushed the portal into CAPTCHA.
        $preferred = $this->preferredFlow($account);
        $this->resetSession($account);

        $order = $preferred === 'oauth'
            ? ['oauth', 'legacy']
            : ['legacy', 'oauth'];

        $params = null;
        $exceptions = [];
        $challenge = null;

        foreach ($order as $flow) {
            if (is_file($cookieFile)) {
                @unlink($cookieFile);
            }

            try {
                $params = $flow === 'oauth'
                    ? $this->loginOAuth($account, $cookieFile, $server)
                    : $this->loginLegacy($account, $cookieFile, $server);

                $this->rememberFlow($account, $flow);

                break;
            } catch (Exception $e) {
                $errMsg = $e->getMessage();
                Log::warning("[TsoAuth] {$flow} login failed for account #{$account->id}: ".CredentialRedactor::redact($errMsg, $account));

                // A challenge on one provider says nothing about the other one:
                // keep going so an account that works via the second flow is
                // not parked for 15 minutes behind a CAPTCHA it never needed.
                if ($this->isCaptchaOr2faError($errMsg)) {
                    $challenge ??= $e;
                }

                $exceptions[$flow] = $e;
            }
        }

        if ($params === null && $preferred === 'oauth') {
            // resetSession() dropped the learned flow; a failed attempt (network,
            // wrong password) must not silently demote the account to legacy-first.
            $this->rememberFlow($account, $preferred);
        }

        if ($params === null && $challenge !== null) {
            Cache::put($cooldownKey, $challenge->getMessage(), 900);
            $account->update(['status' => AccountStatus::SessionExpired->value]);

            throw $challenge;
        }

        if ($params === null) {
            $firstException = reset($exceptions);
            $chosenException = $exceptions[$preferred]
                ?? $exceptions['legacy']
                ?? $exceptions['oauth']
                ?? ($firstException instanceof Throwable ? $firstException : null)
                ?? new RuntimeException("Login failed for account #{$account->id}");

            throw $chosenException;
        }

        Cache::forget($cooldownKey);
        Cache::forget("tso:session_invalidated:{$account->id}");

        if (empty($params['bburl'])) {
            // Since the Unity client (2026-11-30) the play page carries only the
            // ULS parameters, and the old rNN-ls.<portal> hosts are switched off.
            // Reusing a stored ULS URL is safe; guessing a legacy host is not.
            $stored = (string) $account->bb_url;
            if ($stored !== '' && TsoCurlHelper::isUnifiedLoadServerUrl($stored) && TsoCurlHelper::isValidBbUrl($stored)) {
                $params['bburl'] = $stored;
            } else {
                throw new RuntimeException("Game page did not provide a load server URL for account #{$account->id}");
            }
        }

        if (! empty($params['bburl']) && ! TsoCurlHelper::isValidBbUrl((string) $params['bburl'])) {
            throw new RuntimeException("Untrusted or invalid load server URL (bb_url) in game response: {$params['bburl']}");
        }

        $nextStatus = $account->status === AccountStatus::Syncing->value
            ? AccountStatus::Syncing->value
            : AccountStatus::Active->value;

        $account->update([
            'dso_auth_user' => $params['dsoAuthUser'],
            'dso_auth_token' => $params['dsoAuthToken'],
            'bb_url' => $params['bburl'],
            'nickname' => $params['nickName'],
            'status' => $nextStatus,
        ]);

        $this->markSessionVerified($account);

        return $params;
    }

    public function clearCooldown(Account|int $account): void
    {
        $id = $account instanceof Account ? $account->id : $account;
        Cache::forget("account_login_cooldown:{$id}");
    }

    /**
     * Message-based fallback for callers that only have text. Prefer the typed
     * check `UnrecoverableAuthError::isUnrecoverable()` when an exception is at hand.
     */
    public function isCaptchaOr2faError(string $message): bool
    {
        return str_contains($message, 'CAPTCHA') ||
            str_contains($message, 'captcha') ||
            str_contains($message, 'Captcha') ||
            str_contains($message, '2FA') ||
            str_contains($message, 'twoFactor') ||
            str_contains($message, __('ui.auth.captcha_required')) ||
            str_contains($message, __('ui.auth.2fa_required'));
    }

    /**
     * Legacy form-based login (CipMigratedAuth).
     *
     * @param  array{domain: string, uplay: string, main: string, play: string}  $server
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function loginLegacy(Account $account, string $cookieFile, array $server): array
    {
        // Pre-warm cookies and Cloudflare tokens by visiting the homepage first
        $mainUrl = $server['domain'].$server['main'];
        $this->cipMigratedRequest($mainUrl, null, $cookieFile);

        $loginUrl = $server['domain'].str_replace('uplay', 'login', $server['uplay']);
        $loginRes = $this->cipMigratedRequest($loginUrl, [
            'name' => $account->username,
            'password' => $account->password,
        ], $cookieFile);

        Log::info('[TsoAuth] Legacy (CipMigrated) login response: '.CredentialRedactor::redact(substr($this->formatAuthResponse($loginRes), 0, 500), $account));

        if (! str_contains($loginRes, 'OKAY')) {
            if (stripos($loginRes, 'captcha') !== false) {
                throw new RuntimeException((string) __('ui.auth.captcha_required'));
            }
            $formattedError = $this->formatAuthResponse($loginRes);
            throw new RuntimeException('Login failed: '.CredentialRedactor::redact($formattedError, $account));
        }

        $this->cipMigratedRequest($mainUrl, ['start' => '1'], $cookieFile);

        $playUrl = $server['domain'].$server['play'];
        $playHtml = $this->cipMigratedRequest($playUrl, null, $cookieFile);

        return $this->playPageParser->parse($playHtml);
    }

    /**
     * HTTP request that mimics C# PostSubmitter with useBC=true.
     *
     * @param  array<string, string>|null  $postData
     *
     * @throws Exception
     */
    protected function cipMigratedRequest(string $url, ?array $postData, string $cookieFile): string
    {
        $maxRedirects = 10;
        $currentUrl = $url;
        $isPost = ($postData !== null);
        $postFields = $isPost ? http_build_query($postData) : '';

        for ($i = 0; $i < $maxRedirects; $i++) {
            if ($currentUrl === '' || $cookieFile === '') {
                throw new RuntimeException('Invalid URL or cookie file.');
            }

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $currentUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            $sslVerify = (bool) config('game.ssl_verify', true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $sslVerify);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $sslVerify ? 2 : 0);
            curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_HEADER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, (int) config('game.http_timeout', 30));

            $headers = array_merge(
                [
                    'Content-Type: application/x-www-form-urlencoded',
                    'Connection: close',
                ],
                self::WEB_BROWSER_HEADERS,
            );
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

            if ($isPost && $i === 0) {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
            } else {
                curl_setopt($ch, CURLOPT_HTTPGET, true);
            }

            $response = (string) curl_exec($ch);
            $error = curl_error($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

            if ($error) {
                throw new RuntimeException('cURL Error: '.$error);
            }

            $headerText = substr($response, 0, $headerSize);
            $body = substr($response, $headerSize);

            if ($httpCode >= 300 && $httpCode < 400 && preg_match('/^Location:\s*([^\r\n]+)/mi', $headerText, $matches)) {
                $location = trim($matches[1]);
                if (! str_starts_with($location, 'http')) {
                    $parsed = parse_url($currentUrl);
                    if (is_array($parsed) && isset($parsed['scheme'], $parsed['host'])) {
                        $location = $parsed['scheme'].'://'.$parsed['host'].$location;
                    }
                }
                $currentUrl = $location;

                continue;
            }

            return $body;
        }

        throw new RuntimeException('Too many redirects for URL: '.$url);
    }

    /**
     * Modern Ubisoft Connect OAuth login flow.
     *
     * @param  array{domain: string, uplay: string, main: string, play: string}  $server
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function loginOAuth(Account $account, string $cookieFile, array $server): array
    {
        return $this->ubiClient->login($account, $cookieFile, $server);
    }

    /**
     * Cheap liveness probe for the stored session, mirroring FastAuth() in the
     * reference client (client/login.xaml.cs): one POST to bb/authenticate that
     * both validates the tokens and refreshes the cookie jar.
     *
     * Returns false only when we can positively tell the session is unusable.
     *
     * @throws RuntimeException when transport/server failure leaves validity unknown
     */
    public function verifySession(Account $account): bool
    {
        if (Cache::get("tso:session_invalidated:{$account->id}")) {
            Log::info("[TsoAuth] Session was explicitly invalidated for account #{$account->id}, skipping probe");

            return false;
        }

        if (! $this->isAuthenticated($account)) {
            return false;
        }

        $cookieFile = $this->getCookieFile($account);
        if ($cookieFile === '') {
            return false;
        }

        $bbUrl = (string) $account->bb_url;
        if (! TsoCurlHelper::isValidBbUrl($bbUrl)) {
            Log::warning("[TsoAuth] Session probe rejected: invalid or untrusted bb_url for account #{$account->id}: {$bbUrl}");

            return false;
        }

        if (! is_file($cookieFile)) {
            @file_put_contents($cookieFile, '');
        }

        if (TsoCurlHelper::isUnifiedLoadServerUrl($bbUrl)) {
            return $this->verifyUnifiedSession($account, $bbUrl, $cookieFile);
        }

        [$status, $response, $errorCode] = $this->probeLegacyAuthenticate($account, $bbUrl, $cookieFile);

        // The pre-ULS load servers (rNN-ls.<portal>) were switched off after the
        // migration and Cloudflare answers 520-526 for them forever. Nobody can
        // hold a working session there, so a fresh login is safe and is the only
        // way to learn the new ULS bb_url from the play page.
        if ($status >= 520 && $status <= 526) {
            Log::warning("[TsoAuth] Legacy load server for account #{$account->id} is gone (Cloudflare HTTP {$status}); forcing re-login to pick up the new load server");

            return false;
        }

        // An inconclusive probe must not fall through to login: creating a new
        // session can invalidate the still-working token held by another client.
        if ($response === false || $errorCode !== 0) {
            Log::warning("[TsoAuth] Session probe for account #{$account->id} inconclusive (cURL {$errorCode})");

            throw new RuntimeException('Session verification transport failure; authentication deferred.');
        }

        if ($status !== 200 && ! in_array($status, [401, 403], true)) {
            Log::warning("[TsoAuth] Session probe for account #{$account->id} inconclusive (HTTP {$status})");

            throw new RuntimeException("Session verification unavailable (HTTP {$status}); authentication deferred.");
        }

        $alive = $status === 200 && ! str_contains((string) $response, 'ERROR');

        Log::info("[TsoAuth] Session probe for account #{$account->id}: HTTP {$status}, alive=".($alive ? 'yes' : 'no'));

        return $alive;
    }

    /**
     * One POST to the legacy bb/authenticate endpoint.
     *
     * @return array{0: int, 1: string|false, 2: int} HTTP status, body, cURL errno
     */
    protected function probeLegacyAuthenticate(Account $account, string $bbUrl, string $cookieFile): array
    {
        $ch = TsoCurlHelper::init(rtrim($bbUrl, '/').'/authenticate', [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'DSOAUTHUSER' => (string) $account->dso_auth_user,
                'DSOAUTHTOKEN' => (string) $account->dso_auth_token,
            ]),
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_HTTPHEADER => array_merge(
                ['Content-Type: application/x-www-form-urlencoded'],
                TsoCurlHelper::defaultFlashHeaders(),
            ),
        ]);

        $response = curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), is_string($response) ? $response : false, curl_errno($ch)];
    }

    private function verifyUnifiedSession(Account $account, string $bbUrl, string $cookieFile): bool
    {
        $ch = TsoCurlHelper::init(rtrim($bbUrl, '/').'/zones/0', [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'DSOAUTHUSER' => (string) $account->dso_auth_user,
                'DSOAUTHTOKEN' => (string) $account->dso_auth_token,
            ]),
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_HTTPHEADER => array_merge(
                ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
                TsoCurlHelper::defaultFlashHeaders(),
            ),
        ]);

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errorCode = curl_errno($ch);

        if ($response === false || $errorCode !== 0) {
            Log::warning("[TsoAuth] ULS session probe for account #{$account->id} inconclusive (cURL {$errorCode})");

            throw new RuntimeException('Session verification transport failure; authentication deferred.');
        }

        $decoded = json_decode((string) $response, true);
        $code = is_array($decoded) && is_string($decoded['code'] ?? null) ? $decoded['code'] : null;
        $state = is_array($decoded) && is_string($decoded['state'] ?? null) ? $decoded['state'] : null;

        if (in_array($status, [400, 401, 403, 404], true)
            || in_array($code, ['invalid_token', 'unknown_realm', 'bad_request'], true)
        ) {
            Log::info("[TsoAuth] ULS session probe for account #{$account->id}: HTTP {$status}".($code !== null ? " ({$code})" : '').', alive=no');

            return false;
        }

        if (in_array($status, [200, 202], true) && in_array($state, ['assigned', 'queued'], true)) {
            Log::info("[TsoAuth] ULS session probe for account #{$account->id}: HTTP {$status}, state={$state}, alive=yes");

            return true;
        }

        Log::warning("[TsoAuth] ULS session probe for account #{$account->id} inconclusive (HTTP {$status}".($code !== null ? ", code={$code}" : '').')');

        throw new RuntimeException("Session verification unavailable (HTTP {$status}); authentication deferred.");
    }

    /**
     * The only entry point application services should use: make sure the
     * account can talk to the game server, reusing the existing session
     * whenever possible and logging in only when it is actually dead.
     *
     * @throws Exception
     */
    public function ensureAuthenticated(Account $account, bool $force = false): void
    {
        if (! $force && $this->isAuthenticated($account) && Cache::get(self::SESSION_OK_KEY.$account->id) === true) {
            return;
        }

        if (! $force && $this->isAuthenticated($account) && $this->verifySession($account)) {
            $this->markSessionVerified($account);

            return;
        }

        $this->login($account);
        $account->refresh();
    }

    public function markSessionVerified(Account|int $account): void
    {
        $id = $account instanceof Account ? $account->id : $account;

        Cache::put(self::SESSION_OK_KEY.$id, true, self::SESSION_OK_TTL);
    }

    public function forgetSessionVerified(Account|int $account): void
    {
        $id = $account instanceof Account ? $account->id : $account;

        Cache::forget(self::SESSION_OK_KEY.$id);
    }

    /**
     * Current session parameters in the same shape performLogin() returns.
     *
     * @return array<string, mixed>
     */
    private function sessionParams(Account $account): array
    {
        return [
            'dsoAuthToken' => (string) $account->dso_auth_token,
            'dsoAuthUser' => (string) $account->dso_auth_user,
            'bburl' => (string) $account->bb_url,
            'zoneId' => null,
            'nickName' => (string) $account->nickname,
        ];
    }

    /**
     * Which login flow to try first. Mirrors the cipMigrated switch of the
     * reference client, but learned from the last successful login instead of
     * being configured by hand.
     *
     * @return 'legacy'|'oauth'
     */
    private function preferredFlow(Account $account): string
    {
        return Cache::get(self::AUTH_FLOW_KEY.$account->id) === 'oauth' ? 'oauth' : 'legacy';
    }

    private function rememberFlow(Account $account, string $flow): void
    {
        Cache::put(self::AUTH_FLOW_KEY.$account->id, $flow, now()->addDays(30));
    }

    /**
     * Check if the account already has valid tokens.
     */
    public function isAuthenticated(Account $account): bool
    {
        return ! empty($account->dso_auth_token)
            && ! empty($account->dso_auth_user)
            && ! empty($account->bb_url)
            && TsoCurlHelper::isValidBbUrl((string) $account->bb_url);
    }

    /**
     * Get server config for a region.
     *
     * @return array{domain: string, uplay: string, main: string, play: string}|null
     */
    public static function getServerConfig(string $region): ?array
    {
        return self::SERVERS[$region] ?? null;
    }

    /**
     * Get list of all supported regions.
     *
     * @return list<string>
     */
    public static function supportedRegions(): array
    {
        return array_keys(self::SERVERS);
    }

    /**
     * Decode and format authentication error response into a human-readable string.
     */
    private function formatAuthResponse(string $response): string
    {
        $decoded = json_decode($response, true);
        if (is_array($decoded)) {
            if (isset($decoded['data']) && is_array($decoded['data'])) {
                $title = isset($decoded['data']['title']) && is_string($decoded['data']['title'])
                    ? trim(strip_tags($decoded['data']['title']))
                    : '';
                $text = isset($decoded['data']['text']) && is_string($decoded['data']['text'])
                    ? trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', "\r\n", "\r", "\n"], ' ', $decoded['data']['text'])))
                    : '';

                if ($title !== '' && $text !== '') {
                    return "{$title}: {$text}";
                }
                if ($text !== '') {
                    return $text;
                }
                if ($title !== '') {
                    return $title;
                }
            }

            $unescaped = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($unescaped)) {
                return $unescaped;
            }
        }

        return $response;
    }
}
