<?php

declare(strict_types=1);

namespace App\Services\Tasks\Handlers;

use App\Enums\TaskType;
use App\Exceptions\ActionOutcomeException;
use App\Exceptions\GameServerErrorException;
use App\Exceptions\InvalidTaskTypeException;
use App\Exceptions\TaskExecutionException;
use App\Models\Account;
use App\Services\Game\Commands\CommandResponseDecoder;
use App\Services\Game\Mines\Contracts\MineCommandGatewayInterface;
use App\Services\Game\Mines\Contracts\ZoneSnapshotProviderInterface;
use App\Services\Game\Mines\MineTargetListService;
use App\Services\Game\Mines\MineUpgradePolicy;
use App\Services\GameErrorResolver;
use App\Services\Tasks\Contracts\TaskActionHandlerInterface;
use App\Services\ZoneParserService;
use Illuminate\Support\Facades\Log;

final readonly class UpgradeMineHandler implements TaskActionHandlerInterface
{
    /** @var list<int> */
    private const array SESSION_ERROR_CODES = [1001, 1005, 1012];

    public function __construct(
        private ZoneSnapshotProviderInterface $zones,
        private MineUpgradePolicy $policy,
        private MineCommandGatewayInterface $gateway,
        private ZoneParserService $zoneParser,
    ) {}

    public function supports(string $actionType): bool
    {
        return $actionType === TaskType::UpgradeMine->value;
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws GameServerErrorException
     * @throws InvalidTaskTypeException
     * @throws TaskExecutionException
     */
    public function handle(Account $account, array $payload): string
    {
        $grid = (int) ($payload['grid'] ?? 0);
        if ($grid <= 0) {
            throw new InvalidTaskTypeException('Invalid building grid parameter.', 422);
        }

        $maxLevel = (int) ($payload['max_level'] ?? 0);

        $zone = $this->zones->forAccount($account);
        $decision = $this->policy->decide($zone, $grid, $maxLevel > 0 ? $maxLevel : null);

        Log::info(sprintf(
            '[UpgradeMine] Account #%d: grid=%d, mine="%s", currentLevel=%d, targetLevel=%d, freeSlots=%d, allowed=%s, reason=%s',
            $account->id,
            $grid,
            $decision->mineName,
            $decision->currentLevel,
            $decision->targetLevel,
            $decision->freeSlots,
            $decision->allowed ? 'yes' : 'no',
            $decision->reason->value,
        ));

        if (! $decision->allowed || $decision->definition === null) {
            throw new TaskExecutionException('upgrade_mine.rejected.'.$decision->reason->value, [
                'grid' => $grid,
                'name' => $decision->buildingName,
                'level' => $decision->currentLevel,
            ]);
        }

        $rawAmf = $this->gateway->upgradeMine($account, $grid);
        $responseCode = (new CommandResponseDecoder($this->zoneParser))->decodedErrorCode($rawAmf);

        if ($responseCode === 0) {
            MineTargetListService::clearCache($account->id);

            return __('tasks.upgrade_mine.upgraded', [
                'name' => $decision->mineName,
                'level' => $decision->targetLevel,
                'grid' => $grid,
            ]);
        }

        if ($responseCode === null) {
            Log::warning("[UpgradeMine] Account #{$account->id}: grid {$grid} returned unconfirmed or unparseable response after the command was sent. Outcome unknown.");
            MineTargetListService::clearCache($account->id);

            throw new ActionOutcomeException(__('tasks.upgrade_mine.unknown_outcome', ['grid' => $grid]));
        }

        if (in_array($responseCode, self::SESSION_ERROR_CODES, true)) {
            Log::warning(sprintf(
                '[UpgradeMine] Account #%d: grid %d returned session code %d after the command was sent. Outcome unknown, NOT retrying.',
                $account->id,
                $grid,
                $responseCode,
            ));
            MineTargetListService::clearCache($account->id);

            return __('tasks.upgrade_mine.unknown_outcome', ['grid' => $grid]);
        }

        Log::warning("[UpgradeMine] Account #{$account->id}: grid {$grid} failed with game error {$responseCode}");

        throw new TaskExecutionException('upgrade_mine.game_error', ['message' => GameErrorResolver::getMessage($responseCode)]);
    }
}
