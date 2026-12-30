<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CharacterActiveEffect;
use App\Entity\CharacterSessionState;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CharacterDeletion
{
    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private CharacterActiveEffectService $activeEffects,
    ) {}

    public function listCharacters(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT c.id, c.name, c.player_name, c.type,
                    campaign.name AS campaign
             FROM "character" c
             JOIN campaign ON campaign.id = c.campaign_id
             ORDER BY campaign.name, c.name'
        );
    }

    public function delete(array $ids, bool $apply = false): array
    {
        if ($ids === []) {
            throw new \InvalidArgumentException('Aucun personnage sélectionné.');
        }

        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new \InvalidArgumentException('Identifiant invalide.');
            }
        }

        $ids = array_values(array_unique($ids));
        $report = [];
        $states = [];
        $effects = [];
        $committed = false;

        $this->db->beginTransaction();

        try {
            foreach ($ids as $id) {
                $character = $this->db->fetchAssociative(
                    'SELECT id, name FROM "character"
                     WHERE id = ? FOR UPDATE',
                    [$id]
                );

                if ($character === false) {
                    throw new \DomainException(
                        sprintf('Personnage #%d introuvable.', $id)
                    );
                }
            }

            $this->terminateHitPointEffects($ids, $states, $effects);

            foreach ($ids as $id) {
                $report[$id] = $this->deleteCharacter($id);
            }

            if ($apply) {
                $this->db->commit();
                $committed = true;
            } else {
                $this->db->rollBack();
            }

            return $report;
        } catch (\Throwable $exception) {
            $this->db->rollBack();

            throw $exception;
        } finally {
            // ORM removals/updates must not leak into a later flush after a dry run.
            if ($this->em->isOpen()) {
                foreach ($effects as $effect) {
                    $this->em->detach($effect);
                }
                if (!$committed) {
                    foreach ($states as $state) {
                        $this->em->refresh($state);
                    }
                }
            }
        }
    }

    private function terminateHitPointEffects(array $ids, array &$states, array &$effects): void
    {
        foreach ($ids as $id) {
            foreach ($this->em->getRepository(CharacterActiveEffect::class)->findBy(
                ['sourceCharacter' => $id, 'definitionVersion' => null,
                    'type' => [CharacterActiveEffect::TYPE_AID, CharacterActiveEffect::TYPE_HEROES_FEAST]],
                ['id' => 'ASC'],
            ) as $effect) {
                if (in_array($effect->getTargetCharacter()->getId(), $ids, true)) continue;
                $target = $effect->getTargetCharacter();
                $this->em->lock($target, LockMode::PESSIMISTIC_WRITE);
                $this->em->refresh($target);
                $this->em->lock($effect, LockMode::PESSIMISTIC_WRITE);
                $this->em->refresh($effect);
                // Never infer a live/latest session for historical HP adjustments.
                $origin = $effect->getOriginSession();
                $state = $origin === null ? null : $this->em->getRepository(CharacterSessionState::class)
                    ->findOneBy(['character' => $target, 'gameSession' => $origin]);
                if ($state === null) {
                    throw new \DomainException(sprintf(
                        'Effet de PV #%d : état de session d’origine introuvable.', $effect->getId(),
                    ));
                }
                if (!isset($states[$state->getId()])) {
                    $this->em->lock($state, LockMode::PESSIMISTIC_WRITE);
                    $this->em->refresh($state);
                    $states[$state->getId()] = $state;
                }
                $effects[] = $effect;
                $this->activeEffects->terminate($state, $effect);
            }
        }
        if ($effects !== []) $this->em->flush();
    }

    private function deleteCharacter(int $id): array
    {
        $report = [];

        // Terminer les infusions avant leur suppression.
        $report['ended_infusions'] = $this->db->executeStatement(
            "UPDATE character_item_infusion
             SET active = FALSE,
                 ended_at = CURRENT_TIMESTAMP,
                 end_reason = 'choice_lost'
             WHERE creator_id = ? AND active",
            [$id]
        );

        $report['infusions'] = $this->db->executeStatement(
            'DELETE FROM character_item_infusion
             WHERE creator_id = ?',
            [$id]
        );

        // Préserver les livres de pacte appartenant à un autre PJ.
        $report['preserved_pact_books'] = $this->db->executeStatement(
            'UPDATE character_magic_item
             SET character_id = NULL,
                 equipped = FALSE,
                 attuned = FALSE,
                 equipped_slot = NULL,
                 hands_used = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE character_id = ?
               AND pact_owner_id IS NOT NULL
               AND pact_owner_id <> ?',
            [$id, $id]
        );

        // Supprimer les objets personnels et les livres de pacte propres.
        $report['items'] = $this->db->executeStatement(
            'DELETE FROM character_magic_item
             WHERE character_id = ? OR pact_owner_id = ?',
            [$id, $id]
        );

        // Dépendances des acquisitions de sorts.
        foreach ([
            'character_spell_choice',
            'character_spell_qualification',
        ] as $table) {
            $report[$table] = $this->db->executeStatement(
                "DELETE FROM $table
                 WHERE acquisition_id IN (
                     SELECT id FROM character_spell_acquisition
                     WHERE character_id = ?
                 )",
                [$id]
            );
        }

        $report['spell_acquisitions'] = $this->deleteChain(
            'character_spell_acquisition',
            'id',
            'replaces_id',
            $id
        );

        $report['spell_substitutions'] = $this->deleteChain(
            'character_spell_substitution',
            'id',
            'previous_id',
            $id
        );

        $report['spell_revisions'] = $this->db->executeStatement(
            'DELETE FROM character_spell_revision
             WHERE character_id = ?',
            [$id]
        );

        $report['feature_choices'] = $this->deleteChain(
            'character_feature_choice',
            'key',
            'replaces_key',
            $id
        );

        // PostgreSQL prend en charge les cascades restantes.
        $report['character'] = $this->db->executeStatement(
            'DELETE FROM "character" WHERE id = ?',
            [$id]
        );

        if ($report['character'] !== 1) {
            throw new \RuntimeException(
                sprintf('Échec de suppression du personnage #%d.', $id)
            );
        }

        return $report;
    }

    private function deleteChain(
        string $table,
        string $primaryKey,
        string $previousKey,
        int $characterId,
    ): int {
        $total = 0;

        do {
            $deleted = $this->db->executeStatement(
                "DELETE FROM $table AS entry
                 WHERE entry.character_id = ?
                   AND NOT EXISTS (
                       SELECT 1 FROM $table AS successor
                       WHERE successor.$previousKey = entry.$primaryKey
                   )",
                [$characterId]
            );

            $total += $deleted;
        } while ($deleted > 0);

        $remaining = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM $table WHERE character_id = ?",
            [$characterId]
        );

        if ($remaining > 0) {
            throw new \RuntimeException(
                sprintf('Dépendances non résolues dans %s.', $table)
            );
        }

        return $total;
    }
}
