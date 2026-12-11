<?php

declare(strict_types=1);

namespace Tests\Unit\Amf;

use App\Models\Account;
use App\Services\Amf\Transport\HttpTsoClient;
use App\Services\Amf\Transport\TsoClientInterface;
use App\Services\Amf\Vo\defaultGame_Communication_VO_dServerCall;
use App\Services\Game\Session\GameClientIdentity;
use App\Services\Tasks\Execution\GameResponseValidator;
use App\Services\TsoAmfService;
use App\Services\TsoAuthService;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\Support\AuthTransportLoopbackServer;
use Tests\TestCase;

final class TsoAmfZoneRoutingTest extends TestCase
{
    public function test_queue_timed_production_passes_home_zone_id_to_send_command(): void
    {
        $account = $this->makeAccount(10, '395894');
        $client = $this->mockClientExpectingZone($account, TsoAmfService::CMD_START_TIMED_PRODUCTION, 395894);

        $response = $this->makeService($client)->queueTimedProduction(
            account: $account,
            grid: 1234,
            productionType: 1,
            typeString: 'ProductivityBuffLvl3',
            amount: 3,
            stacks: 1,
        );

        $this->assertSame('synthetic_response', $response);
    }

    public function test_apply_buff_self_passes_home_zone_id_to_send_command(): void
    {
        $account = $this->makeAccount(11, '395894');
        $client = $this->mockClientExpectingZone($account, TsoAmfService::CMD_APPLY_BUFF, 395894);

        $response = $this->makeService($client)->applyBuff($account, 500, 111, 222);

        $this->assertSame('synthetic_response', $response);
    }

    public function test_apply_buff_friend_passes_explicit_friend_zone_id_to_send_command(): void
    {
        $account = $this->makeAccount(12, '395894');
        $client = $this->mockClientExpectingZone($account, TsoAmfService::CMD_APPLY_BUFF, 998877);

        $response = $this->makeService($client)->applyBuff($account, 500, 111, 222, 1, 998877);

        $this->assertSame('synthetic_response', $response);
    }

    public function test_stop_production_passes_home_zone_id_to_send_command(): void
    {
        $account = $this->makeAccount(13, '395894');
        $client = $this->mockClientExpectingZone($account, TsoAmfService::CMD_STOP_PRODUCTION, 395894);

        $response = $this->makeService($client)->stopProduction($account, 420);

        $this->assertSame('synthetic_response', $response);
    }

    public function test_null_dso_auth_user_passes_zero_zone_id_without_errors(): void
    {
        $account = $this->makeAccount(14, null);

        $client = Mockery::mock(TsoClientInterface::class);
        $client->shouldReceive('sendCommand')
            ->twice()
            ->withArgs(function (
                Account $actual,
                defaultGame_Communication_VO_dServerCall $call,
                string $destination,
                string $operation,
                ?string $source,
                ?int $targetZoneId,
            ) use ($account): bool {
                $this->assertSame($account, $actual);
                $this->assertSame(0, $call->zoneID);
                $this->assertSame(0, $targetZoneId);
                $this->assertSame('SMC', $destination);
                $this->assertSame('ExecuteServerCall', $operation);
                $this->assertSame('com.bluebyte.game.servlet.EventHandler', $source);

                return true;
            })
            ->andReturn('synthetic_response');

        $service = $this->makeService($client);

        $this->assertSame('synthetic_response', $service->queueTimedProduction($account, 1234, 1, 'ProductivityBuffLvl3'));
        $this->assertSame('synthetic_response', $service->stopProduction($account, 420));
    }

    public function test_queue_timed_production_reuses_home_zone_session_established_by_get_zone_without_hitting_zone_zero(): void
    {
        config([
            'cache.default' => 'array',
            'game.load_server_max_retries' => 1,
            'game.load_server_retry_delay_seconds' => 0,
        ]);
        Cache::flush();

        $server = new AuthTransportLoopbackServer;

        try {
            $account = $this->makeAccount(
                984394,
                '395894',
                $server->url.'/uls-unknown-realm/v1/territories/ru/realms/2',
            );

            $authService = Mockery::mock(TsoAuthService::class);
            $authService->shouldReceive('getCookieFile')
                ->with($account)
                ->andReturn($server->directory.'/cookies.txt');

            Cache::put('tso:amf_session:984394:1:395894', [
                'url' => $server->url.'/ok/amf',
                'cookie_file' => $server->directory.'/cookies.txt',
                'ds_id' => 'synthetic-dsid',
                'auth_token' => 'synthetic-token',
                'resolved_at' => microtime(true),
            ], 300);

            $service = $this->makeService(new HttpTsoClient($authService));

            $this->assertSame('synthetic success', $service->getZone($account));

            // Drop in-memory transport map so the next command must reuse shared Cache key.
            $service->resetClient($account->id);

            $this->assertSame(
                'synthetic success',
                $service->queueTimedProduction($account, 1234, 1, 'ProductivityBuffLvl3', 3, 1),
            );

            $this->assertSame([
                ['method' => 'POST', 'path' => '/ok/amf'],
                ['method' => 'POST', 'path' => '/ok/amf'],
            ], $server->requests());
            $this->assertNull(Cache::get('tso:amf_session:984394:1:0'));
        } finally {
            $server->stop();
        }
    }

    public function test_get_zone_populates_home_zone_session_cache_key_that_queue_timed_production_reuses(): void
    {
        config([
            'cache.default' => 'array',
            'game.load_server_max_retries' => 1,
            'game.load_server_retry_delay_seconds' => 0,
        ]);
        Cache::flush();

        $server = new AuthTransportLoopbackServer;

        try {
            $account = $this->makeAccount(
                984395,
                '395894',
                $server->url.'/uls/v1/territories/ru/realms/2',
            );

            $authService = Mockery::mock(TsoAuthService::class);
            $authService->shouldReceive('getCookieFile')
                ->with($account)
                ->andReturn($server->directory.'/cookies.txt');

            $client = Mockery::mock(HttpTsoClient::class, [$authService])->makePartial();
            $client->shouldReceive('resolveServerUrl')
                ->once()
                ->withArgs(function (Account $actual, int $targetZoneId) use ($account): bool {
                    $this->assertSame($account, $actual);
                    $this->assertSame(395894, $targetZoneId);

                    return true;
                })
                ->andReturn($server->url.'/ok/amf');

            $service = $this->makeService($client);

            $this->assertSame('synthetic success', $service->getZone($account));
            $this->assertTrue(Cache::has('tso:amf_session:984395:1:395894'));
            $this->assertFalse(Cache::has('tso:amf_session:984395:1:0'));

            // Clear in-memory client map to prove queueTimedProduction hits the shared home-zone session key.
            $service->resetClient($account->id);

            $this->assertSame(
                'synthetic success',
                $service->queueTimedProduction($account, 1234, 1, 'ProductivityBuffLvl3', 3, 1),
            );
            $this->assertFalse(Cache::has('tso:amf_session:984395:1:0'));
            $this->assertSame([
                ['method' => 'POST', 'path' => '/ok/amf'],
                ['method' => 'POST', 'path' => '/ok/amf'],
            ], $server->requests());
        } finally {
            $server->stop();
        }
    }

    private function makeAccount(int $id, ?string $dsoAuthUser, ?string $bbUrl = null): Account
    {
        $account = new Account;
        $account->forceFill([
            'id' => $id,
            'dso_auth_user' => $dsoAuthUser,
            'dso_auth_token' => 'synthetic-token',
            'bb_url' => $bbUrl,
        ]);

        return $account;
    }

    private function makeService(TsoClientInterface $client): TsoAmfService
    {
        return new TsoAmfService(
            $client,
            $this->app->make(GameResponseValidator::class),
            new GameClientIdentity,
        );
    }

    private function mockClientExpectingZone(Account $account, int $expectedType, int $expectedZoneId): TsoClientInterface
    {
        $client = Mockery::mock(TsoClientInterface::class);
        $client->shouldReceive('sendCommand')
            ->once()
            ->withArgs(function (
                Account $actual,
                defaultGame_Communication_VO_dServerCall $call,
                string $destination,
                string $operation,
                ?string $source,
                ?int $targetZoneId,
            ) use ($account, $expectedType, $expectedZoneId): bool {
                $this->assertSame($account, $actual);
                $this->assertSame($expectedType, $call->type);
                $this->assertSame($expectedZoneId, $call->zoneID);
                $this->assertSame($expectedZoneId, $targetZoneId);
                $this->assertSame('SMC', $destination);
                $this->assertSame('ExecuteServerCall', $operation);
                $this->assertSame('com.bluebyte.game.servlet.EventHandler', $source);

                return true;
            })
            ->andReturn('synthetic_response');

        return $client;
    }
}
