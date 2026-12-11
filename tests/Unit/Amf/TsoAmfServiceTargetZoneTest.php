<?php

declare(strict_types=1);

namespace Tests\Unit\Amf;

use App\Models\Account;
use App\Services\Amf\Transport\TsoClientInterface;
use App\Services\Game\Session\GameClientIdentity;
use App\Services\Tasks\Execution\GameResponseValidator;
use App\Services\TsoAmfService;
use Mockery;
use Tests\TestCase;

final class TsoAmfServiceTargetZoneTest extends TestCase
{
    public function test_all_home_zone_commands_pass_account_zone_id_to_transport(): void
    {
        $account = new Account;
        $account->id = 42;
        $account->dso_auth_user = '395894';
        $account->dso_auth_token = 'tok';

        $capturedZoneIds = [];
        $client = Mockery::mock(TsoClientInterface::class);
        $client->shouldReceive('sendCommand')
            ->times(15)
            ->andReturnUsing(function (Account $acc, mixed $call, string $destination, string $operation, ?string $source, ?int $targetZoneId) use (&$capturedZoneIds): string {
                $capturedZoneIds[$operation.'#'.count($capturedZoneIds)] = $targetZoneId;
                $this->assertSame(395894, $call->zoneID);

                return 'wire';
            });

        $amf = new TsoAmfService($client, app(GameResponseValidator::class), new GameClientIdentity);

        $amf->getZone($account);
        $amf->getMarketOffers($account);
        $amf->getFriendList($account);
        $amf->stopProduction($account, 10);
        $amf->startProduction($account, 10);
        $amf->buildBuilding($account, 5, 11);
        $amf->upgradeBuilding($account, 12);
        $amf->applyBuff($account, 13, 1, 2);
        $amf->executePickup($account, 1, 2);
        $amf->collectCollectible($account, 14);
        $amf->sendBuildingSelectedQuestTrigger($account, 15);
        $amf->sendDailyLoginRewardOk($account, 1, 2);
        $amf->deliverProduction($account, 2);
        $amf->getLatestQuestList($account);
        $amf->sendSpecialist($account, 1, 0, 1, 2);

        foreach ($capturedZoneIds as $label => $zoneId) {
            $this->assertSame(395894, $zoneId, "Command {$label} passed unexpected targetZoneId");
        }
    }
}
