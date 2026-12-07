<?php

declare(strict_types=1);

namespace App\Services\Game\Production;

use App\Exceptions\GameServerErrorException;
use App\Models\Account;
use App\Services\Game\Zone\HomeZoneRepository;
use App\Support\Zone\ZoneSnapshot;
use Exception;

final readonly class AmfZoneSnapshotProvider implements ZoneSnapshotProviderInterface
{
    public function __construct(
        private HomeZoneRepository $homeZones,
    ) {}

    /**
     * Reuse the persisted home zone while fresh, or perform a guarded live
     * read and persist it through {@see HomeZoneRepository}.
     *
     * @throws GameServerErrorException
     * @throws Exception
     */
    public function forAccount(Account $account, bool $forceRefresh = false): ZoneSnapshot
    {
        return new ZoneSnapshot($this->homeZones->get($account, $forceRefresh));
    }
}
