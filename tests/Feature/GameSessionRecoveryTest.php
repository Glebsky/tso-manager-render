<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\AccountSyncException;
use App\Exceptions\AuthChallengeException;
use App\Exceptions\GameServerErrorException;
use App\Exceptions\GameServerMaintenanceException;
use App\Exceptions\SessionBusyException;
use App\Exceptions\SessionExpiredException;
use App\Models\Account;
use App\Services\Account\Sync\AccountSyncFetcher;
use App\Services\Game\Session\GameClientIdentity;
use App\Services\Game\Session\GameSessionGuard;
use App\Services\Game\Session\GameSessionRecovery;
use App\Services\Game\Zone\VersionedZoneCacheInvalidator;
use App\Services\Tasks\Execution\ActionRetryPolicy;
use App\Services\TsoAmfService;
use App\Services\TsoAuthService;
use App\Services\ZoneParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class GameSessionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->account = Account::create(['username' => 'recovery_fixture', 'password' => 'fixture', 'region' => 'ru']);
    }

    /** @return array{GameSessionRecovery, TsoAuthService&MockInterface, TsoAmfService&MockInterface, ZoneParserService&MockInterface, VersionedZoneCacheInvalidator} */
    private function dependencies(): array
    {
        $auth = Mockery::mock(TsoAuthService::class);
        $amf = Mockery::mock(TsoAmfService::class);
        $parser = Mockery::mock(ZoneParserService::class);
        $zones = new VersionedZoneCacheInvalidator(Cache::store('array'));
        $recovery = new GameSessionRecovery($auth, $amf, $parser, $zones, new GameClientIdentity);

        return [$recovery, $auth, $amf, $parser, $zones];
    }

    public function test_ordinary_success_does_not_reset_or_reauthenticate_or_enter_zone(): void
    {
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();
        $auth->shouldNotReceive('resetSession');
        $auth->shouldNotReceive('ensureAuthenticated');
        $amf->shouldNotReceive('invalidateSession');
        $amf->shouldNotReceive('forgetClientId');
        $amf->shouldNotReceive('getZone');
        $amf->shouldNotReceive('resetClient');
        $parser->shouldNotReceive('parse');
        $policy = new ActionRetryPolicy(new GameSessionGuard($recovery), $zones);
        $this->assertSame('ok', $policy->execute($this->account, 'collect_daily_login_reward', fn () => 'ok'));
    }

    public function test_forced_reauthentication_preserves_client_id_and_refreshes_account(): void
    {
        [$recovery, $auth, $amf] = $this->dependencies();
        $auth->shouldReceive('resetSession')->once()->globally()->ordered()->with($this->account);
        $amf->shouldReceive('invalidateSession')->once()->globally()->ordered()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->globally()->ordered()->with($this->account->id);
        $amf->shouldNotReceive('forgetClientId');
        $auth->shouldReceive('ensureAuthenticated')->once()->globally()->ordered()->with($this->account, true)
            ->andReturnUsing(function (): void {
                Account::whereKey($this->account->id)->update(['nickname' => 'refreshed-fixture']);
            });
        $recovery->reauthenticate($this->account);
        $this->assertSame('refreshed-fixture', $this->account->nickname);
    }

    public function test_action_continues_only_after_reauthentication_and_successful_home_zone_entry(): void
    {
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();
        $auth->shouldReceive('resetSession')->once()->globally()->ordered();
        $amf->shouldReceive('invalidateSession')->once()->globally()->ordered();
        $amf->shouldReceive('resetClient')->once()->globally()->ordered();
        $auth->shouldReceive('ensureAuthenticated')->once()->globally()->ordered()->with($this->account, true);
        $amf->shouldNotReceive('forgetClientId');
        $amf->shouldReceive('getZone')->once()->globally()->ordered()->with($this->account)->andReturn('zone');
        $zoneConfirmed = false;
        $parser->shouldReceive('parse')->once()->globally()->ordered()->with('zone')->andReturnUsing(function () use (&$zoneConfirmed): array {
            $zoneConfirmed = true;

            return ['errorCode' => 0, 'buildings' => [['id' => 1]]];
        });
        $calls = 0;
        $policy = new ActionRetryPolicy(new GameSessionGuard($recovery), $zones);
        $result = $policy->execute($this->account, 'collect_daily_login_reward', function () use (&$calls, &$zoneConfirmed): string {
            if (++$calls === 1) {
                throw new SessionExpiredException('fixture expired');
            }
            $this->assertTrue($zoneConfirmed);

            return 'ok';
        });
        $this->assertSame('ok', $result);
        $this->assertSame(2, $calls);
    }

    /** @return array<string, array{array<string, mixed>, int, class-string<\Throwable>}> */
    public static function rejectedZones(): array
    {
        return [
            'persistent 1012' => [['errorCode' => 1012], 6, GameServerErrorException::class],
            'expired 1005' => [['errorCode' => 1005], 1, GameServerErrorException::class],
            'other server rejection' => [['errorCode' => 550], 1, GameServerErrorException::class],
            'missing code' => [['buildings' => [['id' => 1]]], 1, RuntimeException::class],
            'malformed code' => [['errorCode' => 'broken', 'buildings' => [['id' => 1]]], 1, RuntimeException::class],
            'unconfirmed response' => [['errorCode' => 0, 'server_response_confirmed' => false, 'buildings' => [['id' => 1]]], 1, RuntimeException::class],
            'empty zone' => [['errorCode' => 0, 'buildings' => []], 1, RuntimeException::class],
        ];
    }

    /**
     * @param  array<string, mixed>  $zone
     * @param  class-string<\Throwable>  $exception
     */
    #[DataProvider('rejectedZones')]
    public function test_failed_zone_confirmation_never_replays_the_action(array $zone, int $reads, string $exception): void
    {
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();
        $auth->shouldReceive('resetSession')->once();
        // A persistent 1012 after the forced login also takes the game session over once.
        $amf->shouldReceive('invalidateSession')->times($reads === 6 ? 2 : 1);
        $amf->shouldReceive('resetClient')->once();
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        $amf->shouldNotReceive('forgetClientId');
        $amf->shouldReceive('getZone')->times($reads)->andReturn('zone');
        $parser->shouldReceive('parse')->with('zone')->times($reads)->andReturn($zone);
        $calls = 0;
        try {
            (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'produce_buff', function () use (&$calls): string {
                $calls++;
                throw new SessionExpiredException('fixture expired before mutation');
            });
            $this->fail('Expected failed recovery');
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exception, $error);
            $this->assertSame(1, $calls, 'No action callback after rejected zone entry');
        }
    }

    public function test_zone_initializing_retries_only_zone_reads_without_new_login(): void
    {
        [$recovery, $auth, $amf, $parser] = $this->dependencies();
        $auth->shouldNotReceive('ensureAuthenticated');
        $auth->shouldNotReceive('resetSession');
        $amf->shouldNotReceive('forgetClientId');
        $amf->shouldReceive('getZone')->twice()->andReturn('loading', 'ready');
        $parser->shouldReceive('parse')->with('loading')->once()->andReturn(['errorCode' => 1012]);
        $parser->shouldReceive('parse')->with('ready')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);
        $recovery->enterHomeZone($this->account);
        Sleep::assertSleptTimes(1);
    }

    public function test_zone_initializing_1001_retries_zone_reads_without_new_login(): void
    {
        [$recovery, $auth, $amf, $parser] = $this->dependencies();
        $auth->shouldNotReceive('ensureAuthenticated');
        $auth->shouldNotReceive('resetSession');
        $amf->shouldNotReceive('forgetClientId');
        $amf->shouldReceive('getZone')->twice()->andReturn('loading', 'ready');
        $parser->shouldReceive('parse')->with('loading')->once()->andReturn(['errorCode' => 1001]);
        $parser->shouldReceive('parse')->with('ready')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);
        $recovery->enterHomeZone($this->account);
        Sleep::assertSleptTimes(1);
    }

    public function test_sync_initial_auth_recovery_consumes_the_only_forced_login_budget(): void
    {
        [$recovery, $auth, $amf, $parser] = $this->dependencies();
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account)->andThrow(new SessionExpiredException('fixture expired'));
        $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();
        $auth->shouldReceive('resetSession')->once();
        // reset of the forced login + the one fresh-client takeover on 1012
        $amf->shouldReceive('invalidateSession')->twice();
        $amf->shouldReceive('resetClient')->once();
        $amf->shouldNotReceive('forgetClientId');
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        $amf->shouldReceive('getZone')->times(6)->andReturn('locked');
        $parser->shouldReceive('parse')->with('locked')->times(6)->andReturn(['errorCode' => 1012]);
        $fetcher = new AccountSyncFetcher($auth, $amf, $parser, $recovery);
        try {
            $fetcher->fetchZone($this->account);
            $this->fail('Expected bounded zone rejection');
        } catch (AccountSyncException $error) {
            $this->assertSame(409, $error->httpStatus());
        }
    }

    public function test_sync_auth_challenge_propagates_without_session_reset_or_second_login(): void
    {
        [$recovery, $auth, $amf, $parser] = $this->dependencies();
        $challenge = AuthChallengeException::captcha();
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account)->andThrow($challenge);
        $auth->shouldNotReceive('resetSession');
        $amf->shouldNotReceive('invalidateSession');
        $amf->shouldNotReceive('getZone');
        $this->expectExceptionObject($challenge);
        (new AccountSyncFetcher($auth, $amf, $parser, $recovery))->fetchZone($this->account);
    }

    public function test_sync_initial_verification_or_network_error_reauthenticates_and_connects(): void
    {
        [$recovery, $auth, $amf, $parser] = $this->dependencies();
        $error = new RuntimeException('Session verification unavailable (HTTP 522); authentication deferred.');
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account)->andThrow($error);
        $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();
        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $amf->shouldReceive('invalidateSession')->once()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        $amf->shouldReceive('getZone')->once()->with($this->account)->andReturn('fresh-zone');
        $amf->shouldReceive('getFriendList')->once()->with($this->account)->andReturn('friends');
        $parser->shouldReceive('parse')->with('fresh-zone')->once()->andReturn([
            'errorCode' => 0,
            'buildings' => [['id' => 1]],
            'userID' => 123,
        ]);
        $parser->shouldReceive('parse')->with('friends')->once()->andReturn([
            'errorCode' => 0,
            'friends' => [],
        ]);

        $zone = (new AccountSyncFetcher($auth, $amf, $parser, $recovery))->fetchZone($this->account);

        $this->assertSame(123, $zone['userID']);
    }

    public function test_sync_zone_fetch_runtime_error_reauthenticates_once_and_connects(): void
    {
        [$recovery, $auth, $amf, $parser] = $this->dependencies();
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account);
        $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();
        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $amf->shouldReceive('invalidateSession')->once()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        $attempt = 0;
        $amf->shouldReceive('getZone')
            ->twice()
            ->with($this->account)
            ->andReturnUsing(function () use (&$attempt): string {
                $attempt++;
                if ($attempt === 1) {
                    throw new RuntimeException('Load server authentication unavailable (HTTP 522).');
                }

                return 'recovered-zone';
            });
        $amf->shouldReceive('getFriendList')->once()->with($this->account)->andReturn('friends');
        $parser->shouldReceive('parse')->with('recovered-zone')->once()->andReturn([
            'errorCode' => 0,
            'buildings' => [['id' => 1]],
            'userID' => 456,
        ]);
        $parser->shouldReceive('parse')->with('friends')->once()->andReturn([
            'errorCode' => 0,
            'friends' => [],
        ]);

        $zone = (new AccountSyncFetcher($auth, $amf, $parser, $recovery))->fetchZone($this->account);

        $this->assertSame(456, $zone['userID']);
    }

    public function test_sync_initial_session_busy_and_maintenance_do_not_reset_session(): void
    {
        foreach ([
            SessionBusyException::forAccount($this->account->id, 'login', 1),
            GameServerMaintenanceException::fromResponse(503, '{"code":"maintenance"}'),
        ] as $exception) {
            [$recovery, $auth, $amf, $parser] = $this->dependencies();
            $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account)->andThrow($exception);
            $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();
            $auth->shouldNotReceive('resetSession');
            $amf->shouldNotReceive('invalidateSession');
            $amf->shouldNotReceive('getZone');

            try {
                (new AccountSyncFetcher($auth, $amf, $parser, $recovery))->fetchZone($this->account);
                $this->fail('Expected exception to propagate without session reset.');
            } catch (\Throwable $caught) {
                $this->assertSame($exception, $caught);
            }
        }
    }

    public function test_sync_zone_session_busy_does_not_trigger_relogin(): void
    {
        [$recovery, $auth, $amf, $parser] = $this->dependencies();
        $busy = SessionBusyException::forAccount($this->account->id, 'amf', 1);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account);
        $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();
        $auth->shouldNotReceive('resetSession');
        $amf->shouldNotReceive('invalidateSession');
        $amf->shouldReceive('getZone')->times(6)->andThrow($busy);
        $this->expectExceptionObject($busy);
        (new AccountSyncFetcher($auth, $amf, $parser, $recovery))->fetchZone($this->account);
    }

    public function test_is_active_for_tracks_guard_scope_and_clears_on_return(): void
    {
        [$recovery] = $this->dependencies();
        $guard = new GameSessionGuard($recovery);
        $otherAccount = Account::create(['username' => 'other_account', 'password' => 'fixture', 'region' => 'ru']);
        $accountId = (int) $this->account->id;
        $otherId = (int) $otherAccount->id;

        $this->assertFalse(GameSessionGuard::isActiveFor($accountId));
        $this->assertFalse(GameSessionGuard::isActiveFor($otherId));

        $result = $guard->run($this->account, 'probe_active', function () use ($guard, $accountId, $otherId): string {
            $this->assertTrue(GameSessionGuard::isActiveFor($accountId));
            $this->assertFalse(GameSessionGuard::isActiveFor($otherId));

            $nested = $guard->run($this->account, 'nested', function () use ($accountId): string {
                $this->assertTrue(GameSessionGuard::isActiveFor($accountId));

                return 'nested-ok';
            });

            $this->assertSame('nested-ok', $nested);
            $this->assertTrue(GameSessionGuard::isActiveFor($accountId));

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertFalse(GameSessionGuard::isActiveFor($accountId));
        $this->assertFalse(GameSessionGuard::isActiveFor($otherId));
    }

    public function test_is_active_for_clears_after_uncaught_exception(): void
    {
        [$recovery] = $this->dependencies();
        $guard = new GameSessionGuard($recovery);
        $accountId = (int) $this->account->id;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');

        try {
            $guard->run($this->account, 'probe_exception', function () use ($accountId): string {
                $this->assertTrue(GameSessionGuard::isActiveFor($accountId));

                throw new RuntimeException('boom');
            });
        } finally {
            $this->assertFalse(GameSessionGuard::isActiveFor($accountId));
        }
    }

    public function test_1001_recovery_triggers_takeover_when_enter_home_zone_returns_1012(): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        $auth->shouldNotReceive('resetSession');
        $auth->shouldNotReceive('ensureAuthenticated');
        $amf->shouldReceive('invalidateSession')->once()->with($this->account->id);
        $amf->shouldNotReceive('resetClient');
        $amf->shouldReceive('getZone')->times(4)->with($this->account)->andReturn('superseded', 'superseded', 'superseded', 'ready');
        $parser->shouldReceive('parse')->with('superseded')->times(3)->andReturn(['errorCode' => 1012]);
        $parser->shouldReceive('parse')->with('ready')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);

        $calls = 0;
        $result = (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'produce_buff', function () use (&$calls): string {
            if (++$calls === 1) {
                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(2, $calls);
    }

    public function test_1001_recovery_triggers_takeover_then_single_relogin_when_enter_home_zone_stays_1012(): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        // 1 from takeOver renewGameIdentity + 1 from relogin reset
        $amf->shouldReceive('invalidateSession')->twice()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $amf->shouldReceive('getZone')->times(7)->with($this->account)->andReturn(
            'superseded', 'superseded', 'superseded',
            'still-1012', 'still-1012', 'still-1012',
            'ready'
        );
        $parser->shouldReceive('parse')->with('superseded')->times(3)->andReturn(['errorCode' => 1012]);
        $parser->shouldReceive('parse')->with('still-1012')->times(3)->andReturn(['errorCode' => 1012]);
        $parser->shouldReceive('parse')->with('ready')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);

        $calls = 0;
        $result = (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'produce_buff', function () use (&$calls): string {
            if (++$calls === 1) {
                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(2, $calls);
    }

    public function test_1001_recovery_on_attempt_2_performs_single_relogin_when_enter_home_zone_returns_1012(): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        // 1 from attempt 2 renewGameIdentity + 1 from relogin reset
        $amf->shouldReceive('invalidateSession')->twice()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $amf->shouldReceive('getZone')->times(5)->with($this->account)->andReturn(
            'ready-1',
            'superseded', 'superseded', 'superseded',
            'ready-2'
        );
        $parser->shouldReceive('parse')->with('ready-1')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);
        $parser->shouldReceive('parse')->with('superseded')->times(3)->andReturn(['errorCode' => 1012]);
        $parser->shouldReceive('parse')->with('ready-2')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);

        $calls = 0;
        $result = (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'produce_buff', function () use (&$calls): string {
            if (++$calls <= 2) {
                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(3, $calls);
    }

    public function test_1001_recovery_aborts_without_replay_when_1012_exhausts_takeover_and_relogin(): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        $amf->shouldReceive('invalidateSession')->twice()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $amf->shouldReceive('getZone')->times(9)->with($this->account)->andReturn('superseded');
        $parser->shouldReceive('parse')->with('superseded')->times(9)->andReturn(['errorCode' => 1012]);

        $calls = 0;

        try {
            (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'produce_buff', function () use (&$calls): string {
                $calls++;

                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            });
            $this->fail('Expected GameServerErrorException(1012)');
        } catch (GameServerErrorException $e) {
            $this->assertSame(1012, $e->getCode());
            $this->assertSame(1, $calls);
        }
    }

    /** @return array<string, array{bool}> */
    public static function sessionRejectionBooleanModes(): array
    {
        return [
            'game error 1005' => [false],
            'session expired exception' => [true],
        ];
    }

    #[DataProvider('sessionRejectionBooleanModes')]
    public function test_1001_recovery_triggers_single_relogin_when_enter_home_zone_rejects_session(bool $throwExpired): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        $amf->shouldReceive('invalidateSession')->once()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);

        if ($throwExpired) {
            $step = 0;
            $amf->shouldReceive('getZone')->twice()->with($this->account)->andReturnUsing(function () use (&$step): string {
                $step++;
                if ($step === 1) {
                    throw new SessionExpiredException('fixture session expired during zone confirmation');
                }

                return 'ready';
            });
            $parser->shouldReceive('parse')->with('ready')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);
        } else {
            $amf->shouldReceive('getZone')->twice()->with($this->account)->andReturn('rejected-1005', 'ready');
            $parser->shouldReceive('parse')->with('rejected-1005')->once()->andReturn(['errorCode' => 1005]);
            $parser->shouldReceive('parse')->with('ready')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);
        }

        $calls = 0;
        $result = (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'produce_buff', function () use (&$calls): string {
            if (++$calls === 1) {
                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(2, $calls);
    }

    /** @return array<string, array{bool, class-string<\Throwable>}> */
    public static function sessionRejectionModes(): array
    {
        return [
            'game error 1005' => [false, GameServerErrorException::class],
            'session expired exception' => [true, SessionExpiredException::class],
        ];
    }

    /** @param  class-string<\Throwable>  $expectedException */
    #[DataProvider('sessionRejectionModes')]
    public function test_1001_recovery_aborts_without_replay_when_already_relogged_in_and_enter_home_zone_rejects_session(bool $throwExpired, string $expectedException): void
    {
        config(['game.tasks.max_action_attempts' => 4, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        // Attempt 1 throws SessionExpiredException -> uses the single forced relogin.
        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        // 1 from relogin reset + 1 from attempt 2 renewGameIdentity
        $amf->shouldReceive('invalidateSession')->twice()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);

        if ($throwExpired) {
            $step = 0;
            $amf->shouldReceive('getZone')->twice()->with($this->account)->andReturnUsing(function () use (&$step): string {
                $step++;
                if ($step === 1) {
                    return 'ready-after-relogin';
                }

                throw new SessionExpiredException('expired again after relogin');
            });
            $parser->shouldReceive('parse')->with('ready-after-relogin')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);
        } else {
            $amf->shouldReceive('getZone')->twice()->with($this->account)->andReturn('ready-after-relogin', 'rejected-1005');
            $parser->shouldReceive('parse')->with('ready-after-relogin')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);
            $parser->shouldReceive('parse')->with('rejected-1005')->once()->andReturn(['errorCode' => 1005]);
        }

        $calls = 0;

        try {
            (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'produce_buff', function () use (&$calls): string {
                $calls++;
                if ($calls === 1) {
                    throw new SessionExpiredException('initial expired');
                }

                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            });
            $this->fail('Expected rejection exception');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($expectedException, $e);
            if ($e instanceof GameServerErrorException) {
                $this->assertSame(1005, $e->getCode());
            }
            $this->assertSame(2, $calls, 'Must NOT replay action after relogin budget exhausted');
        }
    }

    /** @return array<string, array{string, array<string, mixed>|null, int, class-string<\Throwable>}> */
    public static function failingZoneConfirmationsDuring1001(): array
    {
        return [
            'empty buildings' => ['empty-zone', ['errorCode' => 0, 'buildings' => []], 1, RuntimeException::class],
            'transport runtime exception' => ['throw-runtime', null, 1, RuntimeException::class],
        ];
    }

    public function test_1001_recovery_triggers_takeover_when_enter_home_zone_stays_1001(): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        $auth->shouldNotReceive('resetSession');
        $auth->shouldNotReceive('ensureAuthenticated');
        $amf->shouldReceive('invalidateSession')->once()->with($this->account->id);
        $amf->shouldNotReceive('resetClient');
        $amf->shouldReceive('getZone')->times(4)->with($this->account)->andReturn('still-1001', 'still-1001', 'still-1001', 'ready');
        $parser->shouldReceive('parse')->with('still-1001')->times(3)->andReturn(['errorCode' => 1001]);
        $parser->shouldReceive('parse')->with('ready')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);

        $calls = 0;
        $result = (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'send_explorer', function () use (&$calls): string {
            if (++$calls === 1) {
                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(2, $calls);
    }

    public function test_1001_recovery_triggers_takeover_then_single_relogin_when_enter_home_zone_stays_1001(): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        $amf->shouldReceive('invalidateSession')->twice()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $amf->shouldReceive('getZone')->times(7)->with($this->account)->andReturn(
            'still-1001', 'still-1001', 'still-1001',
            'after-takeover-1001', 'after-takeover-1001', 'after-takeover-1001',
            'ready'
        );
        $parser->shouldReceive('parse')->with('still-1001')->times(3)->andReturn(['errorCode' => 1001]);
        $parser->shouldReceive('parse')->with('after-takeover-1001')->times(3)->andReturn(['errorCode' => 1001]);
        $parser->shouldReceive('parse')->with('ready')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);

        $calls = 0;
        $result = (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'send_explorer', function () use (&$calls): string {
            if (++$calls === 1) {
                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(2, $calls);
    }

    public function test_1001_recovery_aborts_without_replay_when_1001_exhausts_takeover_and_relogin(): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        $amf->shouldReceive('invalidateSession')->twice()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $amf->shouldReceive('getZone')->times(9)->with($this->account)->andReturn('still-1001');
        $parser->shouldReceive('parse')->with('still-1001')->times(9)->andReturn(['errorCode' => 1001]);

        $calls = 0;

        try {
            (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'send_explorer', function () use (&$calls): string {
                $calls++;

                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            });
            $this->fail('Expected GameServerErrorException(1001)');
        } catch (GameServerErrorException $e) {
            $this->assertSame(1001, $e->getCode());
            $this->assertSame(1, $calls, 'Must NOT replay action when 1001 exhausts takeover and relogin');
            $this->assertFalse(GameSessionGuard::isActiveFor((int) $this->account->id));
        }
    }

    public function test_account_sync_recovers_persistent_1001_via_takeover_and_single_relogin(): void
    {
        [$recovery, $auth, $amf, $parser] = $this->dependencies();

        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account);
        $auth->shouldReceive('resetSession')->once()->with($this->account);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account, true);
        $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();
        $amf->shouldReceive('invalidateSession')->twice()->with($this->account->id);
        $amf->shouldReceive('resetClient')->once()->with($this->account->id);
        $amf->shouldReceive('getZone')->times(4)->with($this->account)->andReturn('init-1', 'init-2', 'init-3', 'ready');
        $amf->shouldReceive('getFriendList')->once()->with($this->account)->andReturn('');
        $parser->shouldReceive('parse')->with('init-1')->once()->andReturn(['errorCode' => 1001]);
        $parser->shouldReceive('parse')->with('init-2')->once()->andReturn(['errorCode' => 1001]);
        $parser->shouldReceive('parse')->with('init-3')->once()->andReturn(['errorCode' => 1001]);
        $parser->shouldReceive('parse')->with('ready')->once()->andReturn(['errorCode' => 0, 'buildings' => [['id' => 1]]]);

        $zone = (new AccountSyncFetcher($auth, $amf, $parser, $recovery))->fetchZone($this->account);

        $this->assertSame([['id' => 1]], $zone['buildings']);
    }

    /**
     * @param  array<string, mixed>|null  $parsedZone
     * @param  class-string<\Throwable>  $expectedException
     */
    #[DataProvider('failingZoneConfirmationsDuring1001')]
    public function test_1001_recovery_aborts_immediately_without_replay_when_enter_home_zone_fails(string $rawZone, ?array $parsedZone, int $reads, string $expectedException): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.tasks.zone_init_retry_delay' => 3]);
        [$recovery, $auth, $amf, $parser, $zones] = $this->dependencies();

        $auth->shouldNotReceive('resetSession');
        $auth->shouldNotReceive('ensureAuthenticated');
        $amf->shouldNotReceive('invalidateSession');
        $amf->shouldNotReceive('resetClient');

        if ($parsedZone === null) {
            $amf->shouldReceive('getZone')->times($reads)->with($this->account)->andThrow(new RuntimeException('transport timeout'));
        } else {
            $amf->shouldReceive('getZone')->times($reads)->with($this->account)->andReturn($rawZone);
            $parser->shouldReceive('parse')->with($rawZone)->times($reads)->andReturn($parsedZone);
        }

        $calls = 0;

        try {
            (new ActionRetryPolicy(new GameSessionGuard($recovery), $zones))->execute($this->account, 'produce_buff', function () use (&$calls): string {
                $calls++;

                throw new GameServerErrorException(1001, 'Failed to initialize zone');
            });
            $this->fail('Expected zone confirmation failure');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($expectedException, $e);
            $this->assertSame(1, $calls, 'Must NOT replay action when enterHomeZone fails');
            $this->assertFalse(GameSessionGuard::isActiveFor((int) $this->account->id));
        }
    }

    public function test_sync_rejects_unconfirmed_zone_response_without_marking_online(): void
    {
        config(['game.tasks.max_action_attempts' => 1]);
        [$recovery, $auth, $amf, $parser] = $this->dependencies();
        $auth->shouldReceive('ensureAuthenticated')->once()->with($this->account);
        $auth->shouldReceive('isCaptchaOr2faError')->andReturnFalse();
        $amf->shouldReceive('getZone')->times(6)->andReturn('unconfirmed');
        $parser->shouldReceive('parse')->times(6)->with('unconfirmed')->andReturn([
            'errorCode' => 0,
            'server_response_confirmed' => false,
            'buildings' => [['id' => 1]],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid response');

        (new AccountSyncFetcher($auth, $amf, $parser, $recovery))->fetchZone($this->account);
    }
}
