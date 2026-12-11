<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\AuthChallengeException;
use App\Exceptions\GameServerMaintenanceException;
use App\Exceptions\SessionBusyException;
use App\Models\Account;
use App\Models\MarketServerConnection;
use App\Services\Game\Session\GameClientIdentity;
use App\Services\Game\Session\GameSessionRecovery;
use App\Services\Game\Zone\VersionedZoneCacheInvalidator;
use App\Services\Market\MarketServerService;
use App\Services\Market\Sync\MarketOfferFetcher;
use App\Services\TsoAmfService;
use App\Services\TsoAuthService;
use App\Services\ZoneParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

final class MarketOfferFetcherRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->account = Account::create([
            'username' => 'market_recovery_user',
            'password' => 'secret',
            'region' => 'ru',
            'nickname' => 'MarketUser',
        ]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $parsedByPayload
     * @return array{MarketOfferFetcher, TsoAuthService&MockInterface, TsoAmfService&MockInterface, ZoneParserService&MockInterface}
     */
    private function makeFetcher(array $parsedByPayload = []): array
    {
        $auth = Mockery::mock(TsoAuthService::class);
        $amf = Mockery::mock(TsoAmfService::class);
        $parser = Mockery::mock(ZoneParserService::class);
        $zones = new VersionedZoneCacheInvalidator(Cache::store('array'));
        $recovery = new GameSessionRecovery($auth, $amf, $parser, $zones, new GameClientIdentity);

        $fetcher = new readonly class($auth, $amf, $recovery, $parsedByPayload) extends MarketOfferFetcher
        {
            /** @param array<string, array<string, mixed>> $parsedByPayload */
            public function __construct(
                TsoAuthService $authService,
                TsoAmfService $amfService,
                GameSessionRecovery $sessionRecovery,
                private array $parsedByPayload,
            ) {
                parent::__construct($authService, $amfService, $sessionRecovery);
            }

            protected function parseMarketPayload(string $rawAmf): array
            {
                return $this->parsedByPayload[$rawAmf] ?? ['errorCode' => 0, 'offers' => []];
            }
        };

        return [$fetcher, $auth, $amf, $parser];
    }

    public function test_market_sync_creates_new_session_and_connects_when_initial_verification_fails_with_522(): void
    {
        [$fetcher, $auth, $amf, $parser] = $this->makeFetcher([
            'market-amf' => ['errorCode' => 0, 'offers' => [['id' => 101]]],
        ]);

        $auth->shouldReceive('ensureAuthenticated')
            ->once()
            ->with($this->account)
            ->andThrow(new RuntimeException('Session verification unavailable (HTTP 522); authentication deferred.'));
        $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();
        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $amf->shouldReceive('invalidateSession')->once()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);

        $amf->shouldReceive('getZone')->once()->with($this->account)->andReturn('home-zone');
        $parser->shouldReceive('parse')->once()->with('home-zone')->andReturn([
            'errorCode' => 0,
            'buildings' => [['id' => 1]],
        ]);

        $amf->shouldReceive('getMarketOffers')->once()->with($this->account)->andReturn('market-amf');

        $logs = [];
        $result = $fetcher->fetch($this->account, function (string $status, string $message) use (&$logs): void {
            $logs[] = [$status, $message];
        });

        $this->assertSame(101, $result['offers'][0]['id']);
        $this->assertSame('WARNING', $logs[0][0]);
    }

    public function test_market_sync_recovers_with_new_session_when_fetch_hits_load_server_error(): void
    {
        [$fetcher, $auth, $amf, $parser] = $this->makeFetcher([
            'recovered-market-amf' => ['errorCode' => 0, 'offers' => [['id' => 202]]],
        ]);

        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account);
        $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();

        $attempt = 0;
        $amf->shouldReceive('getMarketOffers')
            ->twice()
            ->with($this->account)
            ->andReturnUsing(function () use (&$attempt): string {
                $attempt++;
                if ($attempt === 1) {
                    throw new RuntimeException('Load server authentication unavailable (HTTP 522).');
                }

                return 'recovered-market-amf';
            });

        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $amf->shouldReceive('invalidateSession')->once()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);

        $amf->shouldReceive('getZone')->once()->with($this->account)->andReturn('home-zone');
        $parser->shouldReceive('parse')->once()->with('home-zone')->andReturn([
            'errorCode' => 0,
            'buildings' => [['id' => 1]],
        ]);

        $result = $fetcher->fetch($this->account, static function (): void {});

        $this->assertSame(202, $result['offers'][0]['id']);
    }

    public function test_market_sync_does_not_reset_session_on_auth_challenge_busy_or_maintenance(): void
    {
        foreach ([
            AuthChallengeException::captcha(),
            SessionBusyException::forAccount($this->account->id, 'login', 1),
            GameServerMaintenanceException::fromResponse(503, '{"code":"maintenance"}'),
        ] as $exception) {
            [$fetcher, $auth, $amf] = $this->makeFetcher();

            $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account)->andThrow($exception);
            $auth->shouldReceive('isCaptchaOr2faError')->andReturn($exception instanceof AuthChallengeException);
            $auth->shouldNotReceive('resetSession');
            $amf->shouldNotReceive('invalidateSession');
            $amf->shouldNotReceive('getZone');
            $amf->shouldNotReceive('getMarketOffers');

            try {
                $fetcher->fetch($this->account, static function (): void {});
                $this->fail('Expected exception to propagate without resetting session.');
            } catch (\Throwable $caught) {
                $this->assertSame($exception, $caught);
            }
        }
    }

    public function test_market_sync_uses_at_most_one_forced_login_even_if_fetch_keeps_failing(): void
    {
        [$fetcher, $auth, $amf, $parser] = $this->makeFetcher();

        $auth->shouldReceive('ensureAuthenticated')
            ->once()
            ->with($this->account)
            ->andThrow(new RuntimeException('Session verification unavailable (HTTP 522); authentication deferred.'));
        $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();
        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $amf->shouldReceive('invalidateSession')->once()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);

        $amf->shouldReceive('getZone')->once()->with($this->account)->andReturn('home-zone');
        $parser->shouldReceive('parse')->once()->with('home-zone')->andReturn([
            'errorCode' => 0,
            'buildings' => [['id' => 1]],
        ]);

        $amf->shouldReceive('getMarketOffers')
            ->times(3)
            ->with($this->account)
            ->andThrow(new RuntimeException('AMF Server returned HTTP 500.'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AMF Server returned HTTP 500.');

        $fetcher->fetch($this->account, static function (): void {});
    }

    public function test_manual_market_sync_clears_login_cooldown(): void
    {
        $server = MarketServerConnection::create([
            'server_id' => 'ru_test',
            'locale' => 'RU',
            'display_name' => 'RU Test',
            'account_id' => $this->account->id,
        ]);

        Cache::put("account_login_cooldown:{$this->account->id}", 'Captcha required', 900);
        $this->assertTrue(Cache::has("account_login_cooldown:{$this->account->id}"));

        [$fetcher, $auth, $amf] = $this->makeFetcher([
            'market-amf' => ['errorCode' => 0, 'offers' => []],
        ]);
        $auth->shouldReceive('clearCooldown')->once()->with(Mockery::on(fn (Account $acc): bool => $acc->id === $this->account->id))
            ->andReturnUsing(function (Account $acc): void {
                Cache::forget("account_login_cooldown:{$acc->id}");
            });
        $auth->shouldReceive('ensureAuthenticated')->once();
        $amf->shouldReceive('getMarketOffers')->once()->andReturn('market-amf');

        $this->app->instance(TsoAuthService::class, $auth);
        $this->app->instance(MarketOfferFetcher::class, $fetcher);

        $response = $this->app->make(MarketServerService::class)->syncNow($server);

        $this->assertTrue($response['success']);
        $this->assertFalse(Cache::has("account_login_cooldown:{$this->account->id}"));
    }
}
