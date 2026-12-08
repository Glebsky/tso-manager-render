<?php

declare(strict_types=1);

namespace Tests\Unit\Game\Production;

use App\Exceptions\GameServerErrorException;
use App\Models\Account;
use App\Services\Game\Production\AmfZoneSnapshotProvider;
use App\Services\Game\Session\GameClientIdentity;
use App\Services\Game\Session\GameSessionGuard;
use App\Services\Game\Session\GameSessionRecovery;
use App\Services\Game\Zone\HomeZoneRepository;
use App\Services\Game\Zone\VersionedZoneCacheInvalidator;
use App\Services\TsoAmfService;
use App\Services\TsoAuthService;
use App\Services\ZoneParserService;
use App\Support\Zone\ZoneSnapshot;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

final class AmfZoneSnapshotProviderTest extends TestCase
{
    public function test_it_preserves_existing_friends_when_updating_account_zone_data(): void
    {
        $existingFriends = [
            ['id' => 5555, 'nickname' => 'ProductionFriend'],
        ];

        $account = Mockery::mock(Account::class)->makePartial();
        $account->exists = true;
        $account->id = 42;
        $account->zone_data = ['friends' => $existingFriends];

        /** @var TsoAmfService&MockInterface $mockAmf */
        $mockAmf = Mockery::mock(TsoAmfService::class);
        $mockAmf->expects('getZone')->with($account)->andReturn('raw_amf_zone');

        /** @var ZoneParserService&MockInterface $mockZones */
        $mockZones = Mockery::mock(ZoneParserService::class);
        $mockZones->expects('parse')->with('raw_amf_zone')->andReturn([
            'errorCode' => 0,
            'buildings' => [['buildingGrid' => 6431, 'buildingName_string' => 'IronMine']],
        ]);

        $account->expects('update')
            ->once()
            ->with(Mockery::on(function ($attributes) use ($existingFriends) {
                $decoded = json_decode($attributes['zone_data'], true);

                return isset($decoded['friends']) && $decoded['friends'] === $existingFriends;
            }))
            ->andReturn(true);

        $provider = $this->provider($mockAmf, $mockZones);
        $provider->forAccount($account, forceRefresh: true);
    }

    public function test_for_account_returns_persisted_zone_without_live_read_when_fresh_and_not_invalidated(): void
    {
        $this->freezeTime();

        $account = $this->accountWithZone(now()->subSeconds(599));
        $account->shouldNotReceive('update');

        /** @var TsoAmfService&MockInterface $mockAmf */
        $mockAmf = Mockery::mock(TsoAmfService::class);
        $mockAmf->shouldNotReceive('getZone');

        /** @var ZoneParserService&MockInterface $mockZones */
        $mockZones = Mockery::mock(ZoneParserService::class);
        $mockZones->shouldNotReceive('parse');

        $snapshot = $this->provider($mockAmf, $mockZones)->forAccount($account, false);

        $this->assertSame('Stored', $snapshot->buildings()[0]['buildingName_string'] ?? null);
    }

    public function test_for_account_reads_live_and_persists_when_last_sync_at_is_stale(): void
    {
        $this->freezeTime();

        $account = $this->accountWithZone(now()->subSeconds(600));
        $mockAmf = $this->expectLiveZoneRead($account);
        $mockZones = $this->expectLiveZoneParse();
        $this->expectPersistedLiveUpdate($account);

        $snapshot = $this->provider($mockAmf, $mockZones)->forAccount($account, false);

        $this->assertSame('Live', $snapshot->buildings()[0]['buildingName_string'] ?? null);
    }

    public function test_for_account_reads_live_and_persists_when_last_sync_at_is_missing(): void
    {
        $this->freezeTime();

        $account = $this->accountWithZone(null);
        $mockAmf = $this->expectLiveZoneRead($account);
        $mockZones = $this->expectLiveZoneParse();
        $this->expectPersistedLiveUpdate($account);

        $snapshot = $this->provider($mockAmf, $mockZones)->forAccount($account, false);

        $this->assertSame('Live', $snapshot->buildings()[0]['buildingName_string'] ?? null);
    }

    public function test_for_account_reads_live_and_persists_when_home_zone_is_invalidated(): void
    {
        $this->freezeTime();

        $account = $this->accountWithZone(now()->subSeconds(30));
        $zones = new VersionedZoneCacheInvalidator(Cache::store('array'));
        $zones->invalidateHomeZone((int) $account->id);

        $mockAmf = $this->expectLiveZoneRead($account);
        $mockZones = $this->expectLiveZoneParse();
        $this->expectPersistedLiveUpdate($account);

        $snapshot = $this->provider($mockAmf, $mockZones, $zones)->forAccount($account, false);

        $this->assertSame('Live', $snapshot->buildings()[0]['buildingName_string'] ?? null);
    }

    public function test_for_account_inside_game_session_guard_rethrows_1001_instead_of_falling_back_to_stale_zone(): void
    {
        Sleep::fake();
        config(['game.tasks.max_action_attempts' => 1]);
        $this->freezeTime();

        $account = $this->accountWithZone(now()->subSeconds(1200));
        $account->shouldNotReceive('update');

        /** @var TsoAmfService&MockInterface $mockAmf */
        $mockAmf = Mockery::mock(TsoAmfService::class);
        $mockAmf->expects('getZone')->once()->with($account)->andReturn('initializing');

        /** @var ZoneParserService&MockInterface $mockZones */
        $mockZones = Mockery::mock(ZoneParserService::class);
        $mockZones->expects('parse')->once()->with('initializing')->andReturn(['errorCode' => 1001]);

        $zones = new VersionedZoneCacheInvalidator(Cache::store('array'));
        $guard = $this->guard($mockAmf, $mockZones, $zones);
        $provider = $this->provider($mockAmf, $mockZones, $zones, $guard);

        $this->expectException(GameServerErrorException::class);
        $this->expectExceptionCode(1001);

        $guard->run($account, 'Production read', fn (): ZoneSnapshot => $provider->forAccount($account, false));
    }

    private function accountWithZone(?Carbon $lastSyncAt): Account&MockInterface
    {
        /** @var Account&MockInterface $account */
        $account = Mockery::mock(Account::class)->makePartial();
        $account->exists = true;
        $account->id = 42;
        $account->last_sync_at = $lastSyncAt;
        $account->zone_data = [
            'buildings' => [['buildingGrid' => 1, 'buildingName_string' => 'Stored']],
        ];

        return $account;
    }

    private function expectLiveZoneRead(Account $account): TsoAmfService&MockInterface
    {
        /** @var TsoAmfService&MockInterface $mockAmf */
        $mockAmf = Mockery::mock(TsoAmfService::class);
        $mockAmf->expects('getZone')->once()->with($account)->andReturn('raw_amf_zone');

        return $mockAmf;
    }

    private function expectLiveZoneParse(): ZoneParserService&MockInterface
    {
        /** @var ZoneParserService&MockInterface $mockZones */
        $mockZones = Mockery::mock(ZoneParserService::class);
        $mockZones->expects('parse')->once()->with('raw_amf_zone')->andReturn([
            'errorCode' => 0,
            'buildings' => [['buildingGrid' => 2, 'buildingName_string' => 'Live']],
        ]);

        return $mockZones;
    }

    private function expectPersistedLiveUpdate(Account&MockInterface $account): void
    {
        $account->expects('update')
            ->once()
            ->with(Mockery::on(function (array $attributes): bool {
                $decoded = json_decode((string) ($attributes['zone_data'] ?? ''), true);

                return is_array($decoded)
                    && ($decoded['buildings'][0]['buildingName_string'] ?? null) === 'Live'
                    && isset($attributes['last_sync_at'])
                    && ($attributes['status'] ?? null) === 'online';
            }))
            ->andReturn(true);
    }

    private function guard(TsoAmfService $amf, ZoneParserService $parser, VersionedZoneCacheInvalidator $zones): GameSessionGuard
    {
        return new GameSessionGuard(new GameSessionRecovery(Mockery::mock(TsoAuthService::class), $amf, $parser, $zones, new GameClientIdentity));
    }

    private function provider(
        TsoAmfService $amf,
        ZoneParserService $parser,
        ?VersionedZoneCacheInvalidator $zones = null,
        ?GameSessionGuard $guard = null,
    ): AmfZoneSnapshotProvider {
        $zones ??= new VersionedZoneCacheInvalidator(Cache::store('array'));
        $guard ??= $this->guard($amf, $parser, $zones);

        return new AmfZoneSnapshotProvider(new HomeZoneRepository($amf, $parser, $guard, $zones));
    }
}
