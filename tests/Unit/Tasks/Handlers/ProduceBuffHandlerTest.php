<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Handlers;

use App\Enums\ProductionRejectionReason;
use App\Enums\TaskType;
use App\Exceptions\GameServerErrorException;
use App\Exceptions\InvalidTaskTypeException;
use App\Models\Account;
use App\Services\Game\Production\AmfProductionCommandGateway;
use App\Services\Game\Production\AmfZoneSnapshotProvider;
use App\Services\Game\Production\ConfigProductionCatalog;
use App\Services\Game\Production\ProductionCommandGatewayInterface;
use App\Services\Game\Production\ProductionOrderPolicy;
use App\Services\Game\Production\ZoneSnapshotProviderInterface;
use App\Services\Game\Session\GameClientIdentity;
use App\Services\Game\Session\GameSessionGuard;
use App\Services\Game\Session\GameSessionRecovery;
use App\Services\Game\Zone\HomeZoneRepository;
use App\Services\Game\Zone\VersionedZoneCacheInvalidator;
use App\Services\Tasks\Execution\ActionRetryPolicy;
use App\Services\Tasks\Handlers\ProduceBuffHandler;
use App\Services\TsoAmfService;
use App\Services\TsoAuthService;
use App\Services\ZoneParserService;
use App\Support\Zone\ZoneSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ProduceBuffHandlerTest extends TestCase
{
    private ZoneSnapshotProviderInterface&MockInterface $zonesMock;

    private ProductionCommandGatewayInterface&MockInterface $gatewayMock;

    private ZoneParserService&MockInterface $zoneParserMock;

    private ConfigProductionCatalog $catalog;

    private ProductionOrderPolicy $policy;

    private ProduceBuffHandler $handler;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zonesMock = Mockery::mock(ZoneSnapshotProviderInterface::class);
        $this->gatewayMock = Mockery::mock(ProductionCommandGatewayInterface::class);
        $this->zoneParserMock = Mockery::mock(ZoneParserService::class);

        $this->catalog = new ConfigProductionCatalog([
            'producers' => [
                'ProvisionHouse' => 1,
            ],
            'recipes' => [
                1 => [
                    [
                        'name' => 'ProductivityBuffLvl3',
                        'group' => 0,
                        'duration_seconds' => 1800,
                        'buff_type' => 'Timed',
                        'requires_upgrade_level_min' => 0,
                        'requires_upgrade_level_max' => 99,
                        'requires_event' => null,
                        'requires_quest' => null,
                        'costs' => [],
                        'costs_known' => true,
                    ],
                ],
            ],
        ]);

        $this->policy = new ProductionOrderPolicy($this->catalog);

        $this->handler = new ProduceBuffHandler(
            $this->zonesMock,
            $this->policy,
            $this->gatewayMock,
            $this->zoneParserMock,
        );

        $this->account = new Account;
        $this->account->id = 1;
        $this->account->dso_auth_user = '1601416';
    }

    public function test_supports_produce_buff(): void
    {
        $this->assertTrue($this->handler->supports(TaskType::ProduceBuff->value));
        $this->assertFalse($this->handler->supports(TaskType::ApplyBuff->value));
        $this->assertFalse($this->handler->supports(TaskType::BuildMine->value));
    }

    public function test_it_executes_successful_order(): void
    {
        $snapshot = new ZoneSnapshot([
            'buildings' => [
                [
                    'buildingGrid' => 1234,
                    'buildingName_string' => 'ProvisionHouse',
                    'upgradeLevel' => 2,
                    'upgradeIsInProgress' => false,
                ],
            ],
            'production_queues' => [],
        ]);

        $this->zonesMock->shouldReceive('forAccount')
            ->once()
            ->with($this->account)
            ->andReturn($snapshot);

        $this->gatewayMock->shouldReceive('queueOrder')
            ->once()
            ->with($this->account, 1234, 1, 'ProductivityBuffLvl3', 5, 1)
            ->andReturn('dummy_amf');

        $this->zoneParserMock->shouldReceive('parse')
            ->once()
            ->with('dummy_amf')
            ->andReturn(['errorCode' => 0]);

        $payload = [
            'grid' => 1234,
            'production_type' => 1,
            'recipe_name' => 'ProductivityBuffLvl3',
            'amount' => 5,
            'stacks' => 1,
        ];

        $result = $this->handler->handle($this->account, $payload);

        $this->assertStringContainsString('ProductivityBuffLvl3', $result);
    }

    public function test_it_returns_rejection_reason_when_policy_rejects(): void
    {
        $snapshot = new ZoneSnapshot([
            'buildings' => [
                [
                    'buildingGrid' => 1234,
                    'buildingName_string' => 'ProvisionHouse',
                    'upgradeIsInProgress' => true, // Upgrading!
                ],
            ],
            'production_queues' => [],
        ]);

        $this->zonesMock->shouldReceive('forAccount')
            ->once()
            ->with($this->account)
            ->andReturn($snapshot);

        $this->gatewayMock->shouldNotReceive('queueOrder');

        $payload = [
            'grid' => 1234,
            'production_type' => 1,
            'recipe_name' => 'ProductivityBuffLvl3',
            'amount' => 1,
        ];

        $result = $this->handler->handle($this->account, $payload);

        $this->assertSame(
            __('tasks.produce_buff.rejected.'.ProductionRejectionReason::BuildingUpgrading->value, [
                'grid' => 1234,
                'recipe' => 'ProductivityBuffLvl3',
                'type' => 1,
            ]),
            $result
        );
    }

    public function test_it_handles_session_error_code_with_unknown_outcome(): void
    {
        $snapshot = new ZoneSnapshot([
            'buildings' => [
                [
                    'buildingGrid' => 1234,
                    'buildingName_string' => 'ProvisionHouse',
                    'upgradeIsInProgress' => false,
                ],
            ],
            'production_queues' => [],
        ]);

        $this->zonesMock->shouldReceive('forAccount')
            ->once()
            ->with($this->account)
            ->andReturn($snapshot);

        $this->gatewayMock->shouldReceive('queueOrder')
            ->once()
            ->andReturn('dummy_amf');

        $this->zoneParserMock->shouldReceive('parse')
            ->once()
            ->andReturn(['errorCode' => 1012]);

        $payload = [
            'grid' => 1234,
            'production_type' => 1,
            'recipe_name' => 'ProductivityBuffLvl3',
            'amount' => 1,
        ];

        $result = $this->handler->handle($this->account, $payload);

        $this->assertSame(
            __('tasks.produce_buff.unknown_outcome', ['grid' => 1234, 'recipe' => 'ProductivityBuffLvl3']),
            $result
        );
    }

    public function test_it_throws_invalid_task_type_exception_on_invalid_parameters(): void
    {
        $this->expectException(InvalidTaskTypeException::class);

        $this->handler->handle($this->account, [
            'grid' => 0,
            'production_type' => 1,
            'recipe_name' => 'ProductivityBuffLvl3',
            'amount' => 1,
        ]);
    }

    public function test_it_returns_rejection_when_resources_are_insufficient(): void
    {
        $catalogWithCost = new ConfigProductionCatalog([
            'producers' => ['ProvisionHouse' => 1],
            'recipes' => [
                1 => [
                    [
                        'name' => 'ProductivityBuffLvl3',
                        'group' => 0,
                        'duration_seconds' => 1800,
                        'buff_type' => 'Timed',
                        'requires_upgrade_level_min' => 0,
                        'requires_upgrade_level_max' => 99,
                        'requires_event' => null,
                        'requires_quest' => null,
                        'costs' => [['resource' => 'Fish', 'count' => 120]],
                        'costs_known' => true,
                    ],
                ],
            ],
        ]);

        $policy = new ProductionOrderPolicy($catalogWithCost);
        $handler = new ProduceBuffHandler($this->zonesMock, $policy, $this->gatewayMock, $this->zoneParserMock);

        $snapshot = new ZoneSnapshot([
            'buildings' => [
                [
                    'buildingGrid' => 1234,
                    'buildingName_string' => 'ProvisionHouse',
                    'upgradeIsInProgress' => false,
                ],
            ],
            'production_queues' => [],
            'resources' => [
                ['name_string' => 'Fish', 'amount' => 50],
            ],
        ]);

        $this->zonesMock->shouldReceive('forAccount')
            ->once()
            ->with($this->account)
            ->andReturn($snapshot);

        $this->gatewayMock->shouldNotReceive('queueOrder');

        $payload = [
            'grid' => 1234,
            'production_type' => 1,
            'recipe_name' => 'ProductivityBuffLvl3',
            'amount' => 1,
        ];

        $result = $handler->handleResult($this->account, $payload);

        $this->assertSame('skipped', $result->status);

        $this->assertSame(
            __('tasks.produce_buff.rejected.insufficient_resources', [
                'grid' => 1234,
                'recipe' => 'ProductivityBuffLvl3',
                'type' => 1,
            ]),
            $result->message
        );
    }

    /** @return array<string, array{int}> */
    public static function provisionHouseSessionErrorCodes(): array
    {
        return [
            'zone_init' => [1001],
            'expired' => [1005],
            'conflict' => [1012],
        ];
    }

    #[DataProvider('provisionHouseSessionErrorCodes')]
    public function test_it_throws_game_server_error_exception_on_confirmed_session_error_snapshot_for_provision_house(int $code): void
    {
        $snapshot = new ZoneSnapshot([
            'server_response_confirmed' => true,
            'errorCode' => $code,
        ]);

        $this->zonesMock->shouldReceive('forAccount')
            ->once()
            ->with($this->account)
            ->andReturn($snapshot);

        $this->gatewayMock->shouldNotReceive('queueOrder');

        $this->expectException(GameServerErrorException::class);
        $this->expectExceptionCode($code);

        $this->handler->handleResult($this->account, [
            'grid' => 1234,
            'production_type' => 1,
            'recipe_name' => 'ProductivityBuffLvl3',
            'amount' => 1,
            'stacks' => 1,
        ]);
    }

    public function test_it_handles_1001_post_send_as_unknown_outcome_without_retrying(): void
    {
        $logSpy = Log::spy();

        $snapshot = new ZoneSnapshot([
            'buildings' => [
                [
                    'buildingGrid' => 1234,
                    'buildingName_string' => 'ProvisionHouse',
                    'upgradeIsInProgress' => false,
                ],
            ],
            'production_queues' => [],
        ]);

        $this->zonesMock->shouldReceive('forAccount')
            ->once()
            ->with($this->account)
            ->andReturn($snapshot);

        $this->gatewayMock->shouldReceive('queueOrder')
            ->once()
            ->with($this->account, 1234, 1, 'ProductivityBuffLvl3', 1, 1)
            ->andReturn('dummy_amf');

        $this->zoneParserMock->shouldReceive('parse')
            ->once()
            ->with('dummy_amf')
            ->andReturn(['server_response_confirmed' => true, 'errorCode' => 1001]);

        $result = $this->handler->handleResult($this->account, [
            'grid' => 1234,
            'production_type' => 1,
            'recipe_name' => 'ProductivityBuffLvl3',
            'amount' => 1,
            'stacks' => 1,
        ]);

        $this->assertSame('failed', $result->status);
        $this->assertSame(
            __('tasks.produce_buff.unknown_outcome', ['grid' => 1234, 'recipe' => 'ProductivityBuffLvl3']),
            $result->message,
        );
        $this->assertStringNotContainsString('Failed to initialize zone', $result->message);

        $logSpy->shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'session code 1001')
                && str_contains($message, 'Outcome unknown, NOT retrying'));
    }

    public function test_end_to_end_stale_zone_hitting_1001_recovers_via_enter_home_zone_and_queues_once(): void
    {
        Sleep::fake();
        $this->freezeTime();
        config([
            'game.tasks.max_action_attempts' => 3,
            'game.tasks.zone_init_retry_delay' => 3,
            'game.home_zone_cache_ttl_seconds' => 600,
        ]);

        /** @var Account&MockInterface $account */
        $account = Mockery::mock(Account::class)->makePartial();
        $account->exists = true;
        $account->id = 77;
        $account->dso_auth_user = '1601416';
        $account->last_sync_at = now()->subSeconds(1200);
        $account->zone_data = [
            'buildings' => [
                [
                    'buildingGrid' => 1234,
                    'buildingName_string' => 'ProvisionHouse',
                    'upgradeLevel' => 2,
                    'upgradeIsInProgress' => false,
                ],
            ],
            'production_queues' => [],
        ];

        $liveZone = [
            'server_response_confirmed' => true,
            'errorCode' => 0,
            'buildings' => [
                [
                    'buildingGrid' => 1234,
                    'buildingName_string' => 'ProvisionHouse',
                    'upgradeLevel' => 2,
                    'upgradeIsInProgress' => false,
                ],
            ],
            'production_queues' => [],
        ];

        $account->expects('update')
            ->once()
            ->with(Mockery::on(function (array $attributes): bool {
                $decoded = json_decode((string) ($attributes['zone_data'] ?? ''), true);

                return is_array($decoded)
                    && ($decoded['errorCode'] ?? null) === 0
                    && isset($attributes['last_sync_at']);
            }))
            ->andReturn(true);

        /** @var TsoAuthService&MockInterface $auth */
        $auth = Mockery::mock(TsoAuthService::class);
        $auth->shouldNotReceive('resetSession');
        $auth->shouldNotReceive('ensureAuthenticated');

        /** @var TsoAmfService&MockInterface $amf */
        $amf = Mockery::mock(TsoAmfService::class);
        $amf->shouldNotReceive('invalidateSession');
        $amf->shouldNotReceive('resetClient');

        /** @var ZoneParserService&MockInterface $parser */
        $parser = Mockery::mock(ZoneParserService::class);

        $amf->shouldReceive('getZone')->with($account)->once()->globally()->ordered()->andReturn('zone-1001');
        $parser->shouldReceive('parse')->with('zone-1001')->once()->andReturn(['errorCode' => 1001]);

        $amf->shouldReceive('getZone')->with($account)->once()->globally()->ordered()->andReturn('zone-enter');
        $parser->shouldReceive('parse')->with('zone-enter')->once()->andReturn($liveZone);

        $amf->shouldReceive('getZone')->with($account)->once()->globally()->ordered()->andReturn('zone-live');
        $parser->shouldReceive('parse')->with('zone-live')->once()->andReturn($liveZone);

        $amf->shouldReceive('queueTimedProduction')
            ->once()
            ->globally()
            ->ordered()
            ->with($account, 1234, 1, 'ProductivityBuffLvl3', 5, 1)
            ->andReturn('queued-amf');
        $parser->shouldReceive('parse')->with('queued-amf')->once()->andReturn(['server_response_confirmed' => true, 'errorCode' => 0]);

        $invalidator = new VersionedZoneCacheInvalidator(Cache::store('array'));
        $guard = new GameSessionGuard(new GameSessionRecovery($auth, $amf, $parser, $invalidator, new GameClientIdentity));
        $policy = new ActionRetryPolicy($guard, $invalidator);
        $zones = new AmfZoneSnapshotProvider(new HomeZoneRepository($amf, $parser, $guard, $invalidator));
        $gateway = new AmfProductionCommandGateway($amf);
        $handler = new ProduceBuffHandler($zones, $this->policy, $gateway, $parser);

        $payload = [
            'grid' => 1234,
            'production_type' => 1,
            'recipe_name' => 'ProductivityBuffLvl3',
            'amount' => 5,
            'stacks' => 1,
        ];

        $message = $policy->execute(
            $account,
            'produce_buff',
            fn (): string => $handler->handleResult($account, $payload)->completedMessage(),
        );

        $this->assertSame(
            __('tasks.produce_buff.queued', ['recipe' => 'ProductivityBuffLvl3', 'amount' => 5, 'grid' => 1234]),
            $message,
        );
        Sleep::assertSleptTimes(1);
        Sleep::assertSequence([Sleep::for(3)->seconds()]);
    }
}
