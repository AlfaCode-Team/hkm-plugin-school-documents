<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort;
use Plugins\SchoolDocuments\Application\Contracts\OwnerRecognition;
use Plugins\SchoolDocuments\Application\Contracts\StaffRecognition;
use Plugins\SchoolDocuments\Application\Contracts\StoredObjectInventory;
use Plugins\SchoolDocuments\Domain\People\OwnerKind;
use Plugins\SchoolDocuments\Infrastructure\Persistence\CounterRepository;
use Plugins\SchoolDocuments\Infrastructure\Persistence\DataQualityRepository;

/**
 * Counts of data that is wrong, or that nobody can verify.
 *
 * Two kinds of check, answered by two different parties:
 *
 *   — the DATABASE, for rows that should not exist ({@see DataQualityRepository::sqlChecks()});
 *   — the PORTS, for facts only the owner of a port can state: whether a scan is
 *     still in storage, whether an assignee is still on the roll, whether a
 *     person still exists.
 *
 * A port that cannot answer is counted, never assumed to say yes. An unbound
 * storage inventory is reported as `inventaire_non_fourni`, because a clean
 * report from a store nobody listed would be a lie.
 *
 * `[]` means clean. A key is present only when it has something to say.
 */
final class DataQualityService
{
    public function __construct(
        private readonly DataQualityRepository $quality,
        private readonly CounterRepository $counters,
        private readonly StaffRecognition $staff,
        private readonly OwnerRecognition $owners,
        private readonly StoragePort $storage,
        private readonly ?StoredObjectInventory $inventory,
    ) {}

    /** @return array<string, int|bool> */
    public function report(): array
    {
        $report = $this->quality->sqlChecks();

        $lag = $this->quality->counterLag($this->counters->all());

        if ($lag > 0) {
            $report['compteur_en_retard'] = $lag;
        }

        $keys = $this->quality->storedKeys();

        $missing = 0;

        foreach ($keys as $key) {
            if (!$this->storage->exists($key)) {
                $missing++;
            }
        }

        if ($missing > 0) {
            $report['pieces_absentes_du_stockage'] = $missing;
        }

        if ($this->inventory === null) {
            $report['inventaire_non_fourni'] = true;
        } else {
            $known  = array_flip($keys);
            $orphan = 0;

            foreach ($this->inventory->keys() as $key) {
                if (!isset($known[$key])) {
                    $orphan++;
                }
            }

            if ($orphan > 0) {
                $report['objets_orphelins'] = $orphan;
            }
        }

        $inactive = 0;
        $unknown  = 0;

        foreach ($this->quality->assignedCounts() as $staffId => $n) {
            $answer = $this->staff->isActive((string) $staffId);

            if ($answer === false) {
                $inactive += $n;
            } elseif ($answer === null) {
                $unknown += $n;
            }
        }

        if ($inactive > 0) {
            $report['affectation_a_personne_inactive'] = $inactive;
        }

        if ($unknown > 0) {
            $report['affectation_non_verifiable'] = $unknown;
        }

        $gone = 0;
        $none = 0;

        foreach ($this->quality->ownerCounts() as $owner) {
            $kind = OwnerKind::tryFrom($owner['kind']);

            if ($kind === null) {
                $gone += $owner['n'];
                continue;
            }

            $answer = $this->owners->isOnRoll($kind, $owner['id']);

            if ($answer === false) {
                $gone += $owner['n'];
            } elseif ($answer === null) {
                $none += $owner['n'];
            }
        }

        if ($gone > 0) {
            $report['dossier_de_personne_inconnue'] = $gone;
        }

        if ($none > 0) {
            $report['dossier_non_verifiable'] = $none;
        }

        return $report;
    }
}
