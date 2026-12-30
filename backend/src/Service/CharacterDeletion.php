<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final readonly class CharacterDeletion
{
    public function __construct(
        private Connection $db,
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

            foreach ($ids as $id) {
                $report[$id] = $this->deleteCharacter($id);
            }

            if ($apply) {
                $this->db->commit();
            } else {
                $this->db->rollBack();
            }

            return $report;
        } catch (\Throwable $exception) {
            $this->db->rollBack();

            throw $exception;
        }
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
