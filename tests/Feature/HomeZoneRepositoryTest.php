<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\GameServerErrorException;
use App\Models\Account;
use App\Services\Game\Session\GameClientIdentity;
use App\Services\Game\Session\GameSessionGuard;
use App\Services\Game\Session\GameSessionRecovery;
use App\Services\Game\Zone\HomeZoneRepository;
use App\Services\Game\Zone\VersionedZoneCacheInvalidator;
use App\Services\TsoAmfService;
use App\Services\TsoAuthService;
use App\Services\ZoneParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The persisted home zone is the cache (outbound traffic): reused while fresh,
 * re-read live once it is older than the TTL or was invalidated.
 */
final class HomeZoneRepositoryTest extends TestCase
{
    use RefreshDatabase;

    /** @var TsoAmfService&MockInterface */
    private MockInterface $amf;

    /** @var ZoneParserService&MockInterface */
    private MockInterface $parser;

    private VersionedZoneCacheInvalidator $zones;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->amf = Mockery::mock(TsoAmfService::class);
        $this->parser = Mockery::mock(ZoneParserService::class);
        $this->zones = new VersionedZoneCacheInvalidator(Cache::store());
    }

    private function guard(?ZoneParserService $parser = null): GameSessionGuard
    {
        $auth = Mockery::mock(TsoAuthService::class);
        $auth->shouldNotReceive('ensureAuthenticated');

        return new GameSessionGuard(new GameSessionRecovery($auth, $this->amf, $parser ?? $this->parser, $this->zones, new GameClientIdentity));
    }

    private function repository(?ZoneParserService $parser = null, ?GameSessionGuard $guard = null): HomeZoneRepository
    {
        $parser ??= $this->parser;

        return new HomeZoneRepository($this->amf, $parser, $guard ?? $this->guard($parser), $this->zones);
    }

    /** @return array<string, mixed> */
    private function persistedIslandState(Account $account): array
    {
        $account->refresh();

        return [
            'zone' => $account->zone_data,
            'synced_at' => $account->getRawOriginal('last_sync_at'),
            'status' => $account->status,
        ];
    }

    private function account(?int $syncedSecondsAgo, string $username = 'home_zone_fixture', string $buildingName = 'Stored'): Account
    {
        return Account::create([
            'username' => $username,
            'password' => 'fixture',
            'region' => 'ru',
            'zone_data' => [
                'buildings' => [['buildingGrid' => 1, 'buildingName_string' => $buildingName]],
                'friends' => [['id' => 7, 'username' => 'friend']],
            ],
            'last_sync_at' => $syncedSecondsAgo === null ? null : now()->subSeconds($syncedSecondsAgo),
        ]);
    }

    private function expectLiveRead(int $times = 1): void
    {
        $this->amf->shouldReceive('getZone')->times($times)->andReturn('live');
        $this->parser->shouldReceive('parse')->with('live')->times($times)->andReturn([
            'errorCode' => 0,
            'buildings' => [['buildingGrid' => 2, 'buildingName_string' => 'Live']],
        ]);
    }

    public function test_fresh_persisted_zone_is_served_without_a_game_request(): void
    {
        $this->amf->shouldNotReceive('getZone');
        $account = $this->account(300);

        $zone = $this->repository()->get($account);

        $this->assertSame('Stored', $zone['buildings'][0]['buildingName_string']);
    }

    public function test_zone_older_than_the_ttl_is_read_live_once_and_persisted(): void
    {
        $this->expectLiveRead();
        $account = $this->account(HomeZoneRepository::ttlSeconds() + 5);
        $repository = $this->repository();

        $zone = $repository->get($account);
        // The next reader in the window is served from the database.
        $again = $repository->get($account->refresh());

        $this->assertSame('Live', $zone['buildings'][0]['buildingName_string']);
        $this->assertSame('Live', $again['buildings'][0]['buildingName_string']);
        $stored = $account->refresh();
        $this->assertSame('Live', $stored->zone_data['buildings'][0]['buildingName_string'] ?? null);
        $this->assertSame([['id' => 7, 'username' => 'friend']], $stored->zone_data['friends'] ?? null, 'the synced friend list is kept');
        $this->assertNotNull($stored->last_sync_at);
        $this->assertLessThan(5, abs($stored->last_sync_at->diffInSeconds(now())));
    }

    /** @return array<string, array{int, int}> */
    public static function emptyZoneReadBudgets(): array
    {
        return ['retries disabled' => [1, 1], 'at most one extra read' => [5, 2]];
    }

    #[DataProvider('emptyZoneReadBudgets')]
    public function test_empty_live_zone_does_not_replace_the_snapshot_advance_sync_time_or_mark_online(int $budget, int $reads): void
    {
        config(['game.tasks.max_action_attempts' => $budget]);
        $account = $this->account(1200);
        $account->update(['status' => 'active']);
        $previous = $this->persistedIslandState($account);

        $this->amf->shouldReceive('getZone')->times($reads)->with($account)->andReturn('empty-zone');
        $this->parser->shouldReceive('parse')->times($reads)->with('empty-zone')->andReturn([
            'errorCode' => 0,
            'buildings' => [],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('empty zone');

        try {
            $this->repository()->get($account, forceRefresh: true, allowStaleFallback: false);
        } finally {
            $this->assertSame($previous, $this->persistedIslandState($account));
        }
    }

    public function test_empty_read_then_ready_fixture_recovers_in_one_call_without_relogin(): void
    {
        config(['game.tasks.max_action_attempts' => 3, 'game.home_zone_cache_ttl_seconds' => 600]);
        $account = $this->account(1200);
        $account->update(['status' => 'active']);
        $previous = $this->persistedIslandState($account);
        $fixtures = base_path('tests/Fixtures/Amf/');
        // A valid acknowledgement without an island, then an actual home-zone snapshot.
        $this->amf->shouldReceive('getZone')->once()->with($account)->ordered()
            ->andReturn((string) file_get_contents($fixtures.'daily_login_empty.bin'));
        $this->amf->shouldReceive('getZone')->once()->with($account)->ordered()
            ->andReturnUsing(function () use ($account, $previous, $fixtures): string {
                $this->assertSame($previous, $this->persistedIslandState($account));

                return (string) file_get_contents($fixtures.'zone_snapshot_1002.bin');
            });
        $repository = $this->repository(app(ZoneParserService::class));

        $ready = $repository->get($account, forceRefresh: true, allowStaleFallback: false);

        $this->assertNotEmpty($ready['buildings']);
        $stored = $this->persistedIslandState($account);
        $this->assertSame('online', $stored['status']);
        $this->assertNotSame($previous['synced_at'], $stored['synced_at']);
        $this->assertSame($previous['zone']['friends'], $stored['zone']['friends']);
        $this->assertCount(count($ready['buildings']), $stored['zone']['buildings']);
        $this->assertSame($stored['zone']['buildings'], $repository->get($account)['buildings']);
        Sleep::assertSleptTimes(1);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unconfirmedZoneResponses(): array
    {
        return [
            'missing result' => [[]],
            'malformed result' => [['errorCode' => 'unknown']],
            'boolean is not a result code' => [['errorCode' => false]],
            'parser default zero, no confirmed response' => [['errorCode' => 0, 'server_response_confirmed' => false]],
        ];
    }

    /** @param array<string, mixed> $response */
    #[DataProvider('unconfirmedZoneResponses')]
    public function test_unconfirmed_response_is_not_a_ready_island_even_if_it_has_buildings(array $response): void
    {
        $account = $this->account(1200);
        $account->update(['status' => 'active']);
        $previous = $this->persistedIslandState($account);
        $this->amf->shouldReceive('getZone')->once()->with($account)->andReturn('unconfirmed');
        $this->parser->shouldReceive('parse')->once()->with('unconfirmed')->andReturn($response + [
            'buildings' => [['buildingGrid' => 2, 'buildingName_string' => 'Unconfirmed']],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid response');
        try {
            $this->repository()->get($account, forceRefresh: true, allowStaleFallback: false);
        } finally {
            $this->assertSame($previous, $this->persistedIslandState($account));
        }
    }

    public function test_never_synced_zone_is_read_live(): void
    {
        $this->expectLiveRead();
        $account = $this->account(null);

        $this->assertSame('Live', $this->repository()->get($account)['buildings'][0]['buildingName_string']);
    }

    public function test_home_zone_invalidation_distrusts_the_persisted_zone(): void
    {
        $this->expectLiveRead();
        $account = $this->account(30);
        $this->zones->invalidateHomeZone($account->id);

        $this->assertSame('Live', $this->repository()->get($account)['buildings'][0]['buildingName_string']);
    }

    public function test_short_lived_readers_can_require_a_younger_zone(): void
    {
        $account = $this->account(90);
        $repository = $this->repository();

        $this->assertNotNull($repository->fresh($account));
        $this->assertNull($repository->fresh($account, 60));
    }

    public function test_zero_ttl_disables_the_cache(): void
    {
        config(['game.home_zone_cache_ttl_seconds' => 0]);
        $this->expectLiveRead();
        $account = $this->account(1);

        $this->assertSame('Live', $this->repository()->get($account)['buildings'][0]['buildingName_string']);
    }

    public function test_force_refresh_always_reads_live(): void
    {
        $this->expectLiveRead();
        $account = $this->account(1);

        $this->assertSame('Live', $this->repository()->get($account, forceRefresh: true)['buildings'][0]['buildingName_string']);
    }

    public function test_live_read_takes_a_superseded_session_over_through_the_guard(): void
    {
        $account = $this->account(null);
        $this->amf->shouldReceive('invalidateSession')->once()->with($account->id);
        // rejected read, takeover zone confirmation, retried read
        $this->amf->shouldReceive('getZone')->times(3)->andReturn('superseded', 'live', 'live');
        $this->parser->shouldReceive('parse')->with('superseded')->once()->andReturn(['errorCode' => 1012]);
        $this->parser->shouldReceive('parse')->with('live')->twice()->andReturn([
            'errorCode' => 0,
            'buildings' => [['buildingGrid' => 2, 'buildingName_string' => 'Live']],
        ]);

        $this->assertSame('Live', $this->repository()->get($account)['buildings'][0]['buildingName_string']);
    }

    public function test_non_session_game_error_is_thrown_and_nothing_is_persisted(): void
    {
        $account = $this->account(null);
        $this->amf->shouldReceive('getZone')->once()->andReturn('broken');
        $this->parser->shouldReceive('parse')->with('broken')->once()->andReturn(['errorCode' => 550]);

        try {
            $this->repository()->refresh($account);
            $this->fail('Expected the game error');
        } catch (GameServerErrorException $error) {
            $this->assertSame(550, $error->getCode());
        }

        $this->assertSame('Stored', $account->refresh()->zone_data['buildings'][0]['buildingName_string'] ?? null);
    }

    public function test_get_falls_back_to_stale_zone_when_live_read_fails_with_1001(): void
    {
        config(['game.tasks.max_action_attempts' => 1]);
        $account = $this->account(1200); // Older than TTL (600s), but younger than stale window (3600s)
        $this->amf->shouldReceive('getZone')->once()->andReturn('initializing');
        $this->parser->shouldReceive('parse')->with('initializing')->once()->andReturn(['errorCode' => 1001]);

        $zone = $this->repository()->get($account);

        $this->assertSame('Stored', $zone['buildings'][0]['buildingName_string']);
    }

    public function test_get_rethrows_1001_when_stale_fallback_is_disabled(): void
    {
        config(['game.tasks.max_action_attempts' => 1]);
        $account = $this->account(1200);
        $this->amf->shouldReceive('getZone')->once()->andReturn('initializing');
        $this->parser->shouldReceive('parse')->with('initializing')->once()->andReturn(['errorCode' => 1001]);

        $this->expectException(GameServerErrorException::class);
        $this->expectExceptionCode(1001);

        $this->repository()->get($account, allowStaleFallback: false);
    }

    public function test_get_rethrows_1001_when_persisted_zone_is_older_than_max_stale_age(): void
    {
        config(['game.tasks.max_action_attempts' => 1]);
        $account = $this->account(4000); // Older than maxStaleAgeSeconds (3600s)
        $this->amf->shouldReceive('getZone')->once()->andReturn('initializing');
        $this->parser->shouldReceive('parse')->with('initializing')->once()->andReturn(['errorCode' => 1001]);

        $this->expectException(GameServerErrorException::class);
        $this->expectExceptionCode(1001);

        $this->repository()->get($account);
    }

    public function test_get_inside_game_session_guard_rethrows_1001_instead_of_returning_stale_zone(): void
    {
        config(['game.tasks.max_action_attempts' => 1]);
        $account = $this->account(1200);
        $this->amf->shouldReceive('getZone')->once()->with($account)->andReturn('initializing');
        $this->parser->shouldReceive('parse')->with('initializing')->once()->andReturn(['errorCode' => 1001]);

        $guard = $this->guard();
        $repository = $this->repository(guard: $guard);

        try {
            $guard->run($account, 'Task action', function () use ($repository, $account): array {
                $this->assertTrue(GameSessionGuard::isActiveFor((int) $account->id));

                return $repository->get($account);
            });
            $this->fail('Expected GameServerErrorException(1001) to bubble out of GameSessionGuard::run().');
        } catch (GameServerErrorException $error) {
            $this->assertSame(1001, $error->getCode());
        }

        $this->assertFalse(GameSessionGuard::isActiveFor((int) $account->id));
    }

    public function test_get_inside_game_session_guard_exhausting_1001_recovery_rethrows_1001_instead_of_returning_stale_zone(): void
    {
        config(['game.tasks.max_action_attempts' => 2]);
        $account = $this->account(1200);
        // 1 initial get() read + 3 enterHomeZone() + 3 takeOver() + 3 relogin() attempts, all returning 1001.
        $auth = Mockery::mock(TsoAuthService::class);
        $auth->shouldReceive('resetSession')->once()->with($account);
        $auth->shouldReceive('ensureAuthenticated')->once()->with($account, true);
        $this->amf->shouldReceive('invalidateSession')->twice()->with($account->id);
        $this->amf->shouldReceive('resetClient')->once()->with($account->id);
        $this->amf->shouldReceive('getZone')->times(10)->with($account)->andReturn('initializing');
        $this->parser->shouldReceive('parse')->with('initializing')->times(10)->andReturn(['errorCode' => 1001]);

        $guard = new GameSessionGuard(new GameSessionRecovery($auth, $this->amf, $this->parser, $this->zones, new GameClientIdentity));
        $repository = $this->repository(guard: $guard);

        $this->expectException(GameServerErrorException::class);
        $this->expectExceptionCode(1001);

        $guard->run($account, 'Task action', fn (): array => $repository->get($account));
    }

    public function test_get_inside_game_session_guard_recovers_live_zone_on_1001_instead_of_returning_stale_zone(): void
    {
        config(['game.tasks.max_action_attempts' => 2]);
        $account = $this->account(1200);
        // Initial read hits 1001 -> enterHomeZone confirms readiness -> retry read returns live zone.
        $this->amf->shouldReceive('getZone')->times(3)->with($account)->andReturn('initializing', 'live', 'live');
        $this->parser->shouldReceive('parse')->with('initializing')->once()->andReturn(['errorCode' => 1001]);
        $this->parser->shouldReceive('parse')->with('live')->twice()->andReturn([
            'errorCode' => 0,
            'buildings' => [['buildingGrid' => 2, 'buildingName_string' => 'Live']],
        ]);

        $guard = $this->guard();
        $repository = $this->repository(guard: $guard);

        $zone = $guard->run($account, 'Task action', fn (): array => $repository->get($account));

        $this->assertSame('Live', $zone['buildings'][0]['buildingName_string'] ?? null);
        $this->assertSame('Live', $account->refresh()->zone_data['buildings'][0]['buildingName_string'] ?? null);
    }

    public function test_get_inside_game_session_guard_does_not_affect_stale_fallback_for_another_account(): void
    {
        config(['game.tasks.max_action_attempts' => 1]);
        $account = $this->account(1200, 'home_zone_fixture_primary', 'PrimaryStored');
        $otherAccount = $this->account(1200, 'home_zone_fixture_other', 'OtherStored');
        $this->amf->shouldReceive('getZone')->once()->with($otherAccount)->andReturn('initializing');
        $this->parser->shouldReceive('parse')->with('initializing')->once()->andReturn(['errorCode' => 1001]);

        $guard = $this->guard();
        $repository = $this->repository(guard: $guard);

        $zone = $guard->run($account, 'Primary account action', function () use ($repository, $account, $otherAccount): array {
            $this->assertTrue(GameSessionGuard::isActiveFor((int) $account->id));
            $this->assertFalse(GameSessionGuard::isActiveFor((int) $otherAccount->id));

            return $repository->get($otherAccount);
        });

        $this->assertSame('OtherStored', $zone['buildings'][0]['buildingName_string'] ?? null);
        $this->assertFalse(GameSessionGuard::isActiveFor((int) $account->id));
    }

    public function test_network_timeout_preserves_persisted_snapshot_and_does_not_reset_session(): void
    {
        $account = $this->account(1200);
        $account->update(['status' => 'active']);
        $previous = $this->persistedIslandState($account);

        $auth = Mockery::mock(TsoAuthService::class);
        $auth->shouldNotReceive('resetSession');
        $auth->shouldNotReceive('ensureAuthenticated');
        $this->amf->shouldNotReceive('invalidateSession');
        $this->amf->shouldReceive('getZone')->once()->with($account)->andThrow(new \RuntimeException('AMF cURL Error: Operation timed out'));

        $guard = new GameSessionGuard(new GameSessionRecovery($auth, $this->amf, $this->parser, $this->zones, new GameClientIdentity));
        $repo = new HomeZoneRepository($this->amf, $this->parser, $guard, $this->zones);

        try {
            $repo->get($account, forceRefresh: true, allowStaleFallback: false);
            $this->fail('Expected RuntimeException on network timeout');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
        }

        $this->assertSame($previous, $this->persistedIslandState($account));
    }

    public function test_get_falls_back_to_stale_zone_for_viewing_when_live_zone_is_empty(): void
    {
        config(['game.tasks.max_action_attempts' => 1]);
        $account = $this->account(1200);
        $account->update(['status' => 'active']);
        $previous = $this->persistedIslandState($account);

        $this->amf->shouldReceive('getZone')->once()->with($account)->andReturn('empty-zone');
        $this->parser->shouldReceive('parse')->once()->with('empty-zone')->andReturn([
            'errorCode' => 0,
            'server_response_confirmed' => true,
            'buildings' => [],
        ]);

        $zone = $this->repository()->get($account, allowStaleFallback: true);

        $this->assertSame('Stored', $zone['buildings'][0]['buildingName_string']);
        $this->assertSame($previous, $this->persistedIslandState($account));
    }
}
