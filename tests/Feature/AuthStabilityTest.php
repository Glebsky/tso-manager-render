<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Models\Account;
use App\Services\TsoAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Regressions found on live data 2026-12-07 (docs/spec/auth-stability).
 */
final class AuthStabilityTest extends TestCase
{
    use RefreshDatabase;

    private const ULS_URL = 'https://login.thesettlersonline.com/v1/territories/ru/realms/2';

    private function makeAccount(string $bbUrl = 'https://r02-ls.thesettlersonline.ru/'): Account
    {
        return Account::create([
            'username' => 'stability_user@example.com',
            'password' => 'secret',
            'region' => 'ru',
            'nickname' => 'Stability',
            'dso_auth_user' => '4001',
            'dso_auth_token' => 'token_stability',
            'bb_url' => $bbUrl,
        ]);
    }

    /** @return array<string, mixed> */
    private function loginParams(): array
    {
        return [
            'dsoAuthToken' => 'fresh_token',
            'dsoAuthUser' => '4001',
            'bburl' => self::ULS_URL,
            'zoneId' => null,
            'nickName' => 'Stability',
        ];
    }

    private function partialAuth(): TsoAuthService|Mockery\MockInterface
    {
        return Mockery::mock(TsoAuthService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    }

    public function test_login_tries_remembered_oauth_flow_first(): void
    {
        $account = $this->makeAccount();
        Cache::put("tso:auth_flow:{$account->id}", 'oauth', 3600);

        $auth = $this->partialAuth();
        $auth->shouldReceive('loginLegacy')->never();
        $auth->shouldReceive('loginOAuth')->once()->andReturn($this->loginParams());

        $auth->login($account);

        $this->assertSame('oauth', Cache::get("tso:auth_flow:{$account->id}"));
    }

    public function test_captcha_on_legacy_falls_back_to_oauth(): void
    {
        $account = $this->makeAccount();

        $auth = $this->partialAuth();
        $auth->shouldReceive('loginLegacy')->once()->andThrow(new RuntimeException('Captcha required: Please solve the following captcha'));
        $auth->shouldReceive('loginOAuth')->once()->andReturn($this->loginParams());

        $auth->login($account);

        $account->refresh();
        $this->assertSame(AccountStatus::Active->value, $account->status); // session-readiness: online only after a confirmed zone persist
        $this->assertSame(self::ULS_URL, $account->bb_url);
        $this->assertFalse(Cache::has("account_login_cooldown:{$account->id}"));
    }

    public function test_captcha_with_no_working_flow_sets_cooldown_and_expires_session(): void
    {
        $account = $this->makeAccount();

        $auth = $this->partialAuth();
        $auth->shouldReceive('loginLegacy')->once()->andThrow(new RuntimeException('Captcha required: Please solve the following captcha'));
        $auth->shouldReceive('loginOAuth')->once()->andThrow(new RuntimeException('Invalid credentials'));

        try {
            $auth->login($account);
            $this->fail('Login must fail when no flow succeeds.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsStringIgnoringCase('captcha', $e->getMessage());
        }

        $this->assertTrue(Cache::has("account_login_cooldown:{$account->id}"));
        $this->assertSame(AccountStatus::SessionExpired->value, $account->refresh()->status);
    }

    public function test_dead_legacy_load_server_is_reported_as_invalid_session(): void
    {
        // Live case: r11-ls.diesiedleronline.de answers Cloudflare 522 forever after the ULS migration.
        $account = $this->makeAccount('https://r11-ls.diesiedleronline.de/');

        $auth = $this->partialAuth();
        $auth->shouldReceive('probeLegacyAuthenticate')->once()->andReturn([522, '<html>origin timed out</html>', 0]);

        $this->assertFalse($auth->verifySession($account));
    }

    public function test_login_without_load_server_never_falls_back_to_a_dead_legacy_url(): void
    {
        // The Unity play page (since 2026-11-30) has no `bb`; the old
        // rNN-ls.<portal> hosts are switched off, so guessing one is wrong.
        $account = $this->makeAccount('https://r11-ls.diesiedleronline.de/');
        $params = $this->loginParams();
        $params['bburl'] = '';

        $auth = $this->partialAuth();
        $auth->shouldReceive('loginLegacy')->once()->andReturn($params);

        try {
            $auth->login($account);
            $this->fail('Login must not succeed without a load server URL.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('did not provide a load server', $e->getMessage());
        }

        $this->assertSame('https://r11-ls.diesiedleronline.de/', $account->refresh()->bb_url);
    }

    public function test_login_without_load_server_keeps_an_existing_uls_url(): void
    {
        $account = $this->makeAccount(self::ULS_URL);
        $params = $this->loginParams();
        $params['bburl'] = '';

        $auth = $this->partialAuth();
        $auth->shouldReceive('loginLegacy')->once()->andReturn($params);

        $auth->login($account);

        $this->assertSame(self::ULS_URL, $account->refresh()->bb_url);
    }

    public function test_transient_legacy_error_still_defers_authentication(): void
    {
        $account = $this->makeAccount();

        $auth = $this->partialAuth();
        $auth->shouldReceive('probeLegacyAuthenticate')->once()->andReturn([503, 'busy', 0]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('authentication deferred');

        $auth->verifySession($account);
    }
}
