<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\StartingEquipmentTrinketGrant;

/** Pure selection only. No inventory write, no persistent roll session. */
final class StartingTrinketSelection
{
    /** @return list<array{roll:int,entry:array}> */
    public function draw(StartingEquipmentTrinketGrant $grant): array
    {
        if (!$grant->isReady() || !$grant->getMode()->allowsRoll()) {
            throw new \DomainException('Tirage de babioles indisponible.');
        }
        $pool = $grant->getTrinketTable()->getEntries();
        $result = [];
        for ($i = 0; $i < $grant->getSelectionCount(); ++$i) {
            // Weighted sampling without replacement when duplicates are forbidden.
            // No unbounded rejection loop even if only one eligible entry remains.
            $weight = array_sum(array_map(static fn (array $entry) => $entry['to'] - $entry['from'] + 1, $pool));
            if ($weight < 1) throw new \DomainException('Table de babioles insuffisante.');
            $offset = random_int(1, $weight);
            foreach ($pool as $index => $entry) {
                $span = $entry['to'] - $entry['from'] + 1;
                if ($offset <= $span) {
                    $result[] = ['roll'=>$entry['from'] + $offset - 1, 'entry'=>$entry];
                    if (!$grant->allowsDuplicates()) unset($pool[$index]);
                    break;
                }
                $offset -= $span;
            }
        }
        return $result;
    }

    /** @param list<string> $keys @return list<array> */
    public function choose(StartingEquipmentTrinketGrant $grant, array $keys): array
    {
        if (!$grant->isReady() || !$grant->getMode()->allowsTableChoice()
            || !array_is_list($keys) || count($keys) !== $grant->getSelectionCount()) {
            throw new \DomainException('Choix de babioles indisponible ou incomplet.');
        }
        $byKey = array_column($grant->getTrinketTable()->getEntries(), null, 'key');
        $seen = $result = [];
        foreach ($keys as $key) {
            if (!is_string($key) || !isset($byKey[$key]) || (!$grant->allowsDuplicates() && isset($seen[$key]))) {
                throw new \DomainException('Babiole inconnue ou déjà sélectionnée.');
            }
            $seen[$key] = true;
            $result[] = $byKey[$key];
        }
        return $result;
    }

    /** A result of a physical die reported by the authorized creator (not a server roll). */
    public function reportedRolls(StartingEquipmentTrinketGrant $grant, array $rolls): array
    {
        if (!$grant->isReady() || !$grant->getMode()->allowsRoll()
            || !array_is_list($rolls) || count($rolls) !== $grant->getSelectionCount()) {
            throw new \DomainException('Résultats de dés indisponibles ou incomplets.');
        }
        $seen = $result = [];
        foreach ($rolls as $roll) {
            if (!is_int($roll)) throw new \DomainException('Résultat de dé invalide.');
            $entry = $grant->getTrinketTable()->resolveRoll($roll);
            if (!$grant->allowsDuplicates() && isset($seen[$entry['key']])) {
                throw new \DomainException('Babiole déjà obtenue.');
            }
            $seen[$entry['key']] = true;
            $result[] = $entry + ['roll' => $roll];
        }
        return $result;
    }

    /** Personal alternate result, not a row and never automatically a second trinket. */
    public function personal(StartingEquipmentTrinketGrant $grant, string $name, ?string $description = null): array
    {
        $grant->validate();
        // The narrative alternative remains available even if the dice table is a draft.
        $name = trim($name);
        $description = $description === null ? null : trim($description);
        if (!$grant->getMode()->allowsPersonalChoice() || $name === '' || mb_strlen($name) > 200
            || ($description !== null && mb_strlen($description) > 10000)) {
            throw new \DomainException('Babiole personnelle invalide ou non autorisée.');
        }
        return ['name'=>$name, 'description'=>$description === '' ? null : $description];
    }
}
