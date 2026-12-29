<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Campaign, StartingEquipmentTrinketGrant, StartingTrinketTable, User};
use App\Enum\ReferenceOrigin;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, ConflictHttpException, NotFoundHttpException};

/** Reference tables only; no character state is created or modified. */
final readonly class StartingTrinketEditor
{
    public function __construct(private EntityManagerInterface $em) {}

    public function catalogue(User $actor, bool $official, bool $includeOfficialDrafts = false): array
    {
        $includeOfficialDrafts = $includeOfficialDrafts && in_array('ROLE_REFERENCE_ADMIN', $actor->getRoles(), true);
        $scope = ['origin' => $official ? ReferenceOrigin::Official : ReferenceOrigin::Custom, 'owner' => $official ? null : $actor];
        if ($official) $scope['campaign'] = null;
        $tables = $this->em->getRepository(StartingTrinketTable::class)->findBy($scope, ['name' => 'ASC', 'id' => 'ASC']);
        $tables = array_values(array_filter($tables, static fn (StartingTrinketTable $table) =>
            $table->getEdition() === '2014' && (!$official || $includeOfficialDrafts || $table->isReady()) && ($table->getCampaign() === null || $table->getCampaign()->getOwner() === $actor)));
        return [
            'tables' => array_map($this->serialize(...), $tables),
            'campaigns' => $official ? [] : array_map(static fn (Campaign $campaign) => ['id' => $campaign->getId(), 'name' => $campaign->getName()],
                $this->em->getRepository(Campaign::class)->findBy(['owner' => $actor], ['name' => 'ASC'])),
        ];
    }

    public function save(User $actor, array $data, bool $official = false): array
    {
        if ($official && !in_array('ROLE_REFERENCE_ADMIN', $actor->getRoles(), true)) {
            throw new AccessDeniedHttpException('Administration du référentiel requise.');
        }
        $this->fields($data, ['id', 'revision', 'campaignId', 'name', 'dieSides', 'sourceReference', 'entries']);
        return $this->em->wrapInTransaction(function () use ($actor, $data, $official): array {
            $this->lockDefinitions();
            $id = $this->nullableId($data, 'id');
            $campaignId = $this->nullableId($data, 'campaignId');
            if ($official && $campaignId !== null) throw new \DomainException('Portée officielle sans campagne.');
            $current = $id === null ? null : $this->owned($actor, $id, $official);
            if ($current !== null && $campaignId !== $current->getCampaign()?->getId()) {
                throw new \DomainException('La portée d’une table existante ne peut pas être changée.');
            }
            $this->checkRevision($current, $data);

            $campaign = $campaignId === null ? null : $this->em->getRepository(Campaign::class)->findOneBy(['id' => $campaignId, 'owner' => $actor]);
            if ($campaignId !== null && $campaign === null) throw new NotFoundHttpException('Campagne indisponible.');
            $name = $data['name'] ?? null;
            $die = $data['dieSides'] ?? null;
            $source = $data['sourceReference'] ?? null;
            $entries = $data['entries'] ?? null;
            if (!is_string($name) || !is_int($die) || ($source !== null && !is_string($source))
                || !is_array($entries) || !array_is_list($entries) || count($entries) > 1000) {
                throw new \DomainException('Définition de table invalide.');
            }
            $source = $source === null ? null : trim($source);
            $candidate = new StartingTrinketTable(
                $current?->getImportKey() ?? ($official ? 'official-trinkets-' : 'custom-trinkets-').bin2hex(random_bytes(12)),
                trim($name), $die, $source === '' ? null : $source, $official ? null : $actor, $campaign, $entries,
            );
            $candidate->validate();

            if ($current === null) {
                $this->em->persist($candidate);
                $this->em->flush();
                return $this->serialize($candidate);
            }

            if ($official && $current->isReady() && !$candidate->isReady()) {
                throw new ConflictHttpException('Une table officielle publiée ne peut pas redevenir un brouillon.');
            }

            // Existing equipment configurations must remain usable. Validate against
            // the prospective table without persisting or rewriting any grant.
            foreach ($this->grants($current) as $grant) {
                if (!$candidate->isReady()) throw new ConflictHttpException('Cette table est utilisée : elle ne peut pas redevenir un brouillon.');
                try {
                    new StartingEquipmentTrinketGrant($grant->getConfiguration(), $candidate, $grant->getKey(),
                        $grant->getMode(), $grant->getSelectionCount(), $grant->allowsDuplicates());
                } catch (\DomainException $error) {
                    throw new ConflictHttpException('La nouvelle table ne satisfait plus une règle de babioles existante.', $error);
                }
            }

            $current->replaceCustomContents($candidate, $official);
            $this->em->flush();
            return $this->serialize($current);
        });
    }

    public function delete(User $actor, array $data): void
    {
        $this->fields($data, ['id', 'revision']);
        $this->em->wrapInTransaction(function () use ($actor, $data): void {
            $id = $this->nullableId($data, 'id');
            if ($id === null) throw new \DomainException('Identifiant de table requis.');
            $this->lockDefinitions();
            $current = $this->owned($actor, $id);
            $this->checkRevision($current, $data);
            if ($this->grants($current) !== []) {
                throw new ConflictHttpException('Cette table est utilisée par une configuration d’équipement. Retire d’abord la règle associée.');
            }
            $this->em->remove($current);
        });
    }

    private function lockDefinitions(): void
    {
        // Respect the seed/StartingEquipmentEditor lock order.
        $db = $this->em->getConnection();
        $db->executeStatement('LOCK TABLE starting_equipment IN SHARE MODE');
        $db->executeStatement('LOCK TABLE starting_trinket_table, starting_equipment_trinket_grant IN SHARE ROW EXCLUSIVE MODE');
    }

    private function owned(User $actor, int $id, bool $official = false): StartingTrinketTable
    {
        $table = $this->em->getRepository(StartingTrinketTable::class)->findOneBy([
            'id' => $id, 'origin' => $official ? ReferenceOrigin::Official : ReferenceOrigin::Custom, 'owner' => $official ? null : $actor,
        ]);
        if ($table === null || $table->getEdition() !== '2014' || ($official && $table->getCampaign() !== null) || ($table->getCampaign() !== null && $table->getCampaign()->getOwner() !== $actor)) {
            throw new NotFoundHttpException('Table de babioles introuvable.');
        }
        return $table;
    }

    private function grants(StartingTrinketTable $table): array
    {
        return $this->em->getRepository(StartingEquipmentTrinketGrant::class)->findBy(['trinketTable' => $table]);
    }

    private function checkRevision(?StartingTrinketTable $table, array $data): void
    {
        if (!array_key_exists('revision', $data) || $data['revision'] !== ($table === null ? null : $this->revision($table))) {
            throw new ConflictHttpException('Table modifiée depuis son chargement. Recharge avant de modifier.');
        }
    }

    private function revision(StartingTrinketTable $table): string
    {
        return hash('sha256', json_encode($this->body($table), JSON_THROW_ON_ERROR));
    }

    private function body(StartingTrinketTable $table): array
    {
        return [
            'id' => $table->getId(), 'importKey' => $table->getImportKey(),
            'campaignId' => $table->getCampaign()?->getId(), 'name' => $table->getName(),
            'dieSides' => $table->getDieSides(), 'sourceReference' => $table->getSourceReference(), 'entries' => $table->getEntries(),
        ];
    }

    private function serialize(StartingTrinketTable $table): array
    {
        return $this->body($table) + [
            'revision' => $this->revision($table),
            'ready' => $table->isReady(),
            // Never disclose usage by other MJs for official tables.
            'usageCount' => $table->getOrigin() === ReferenceOrigin::Official ? null
                : $this->em->getRepository(StartingEquipmentTrinketGrant::class)->count(['trinketTable' => $table]),
        ];
    }

    private function fields(array $data, array $allowed): void
    {
        if (array_diff(array_keys($data), $allowed) !== []) throw new \DomainException('Champ de table inconnu.');
    }

    private function nullableId(array $data, string $field): ?int
    {
        if (!array_key_exists($field, $data) || ($data[$field] !== null && (!is_int($data[$field]) || $data[$field] < 1))) {
            throw new \DomainException('Identifiant invalide : '.$field);
        }
        return $data[$field];
    }
}
