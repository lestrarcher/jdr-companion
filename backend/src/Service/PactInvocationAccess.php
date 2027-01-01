<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Character;
use Doctrine\DBAL\Connection;

/** Checks persisted pact choices or resolved pact capabilities (not character level alone). */
final readonly class PactInvocationAccess
{
    public function __construct(private Connection $db, private CharacterFeatureResolver $features) {}

    /** Use the same resolved capabilities as the character sheet, including valid choices and MJ grants. */
    public function hasChainPact(Character $character): bool
    {
        return isset($this->features->resolve($character)['pact-of-the-chain']);
    }

    public function hasAncientSecrets(Character $character, ?\App\Entity\CharacterBuild $build = null): bool
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        return (bool) $this->db->fetchOne(
            "SELECT 1 FROM character_feature_choice c
             JOIN feature_choice_option o ON o.key = c.option_key
             JOIN character_feature_definition f ON f.id = o.feature_id
             WHERE c.character_id = ? AND c.active = TRUE AND (c.build_id IS NULL OR c.build_id = ?)
               AND o.group_key = 'eldritch-invocations'
               AND (f.slug IN ('eldritch-invocation-book-of-ancient-secrets', 'book-of-ancient-secrets')
                    OR lower(f.name) IN ('livre des secrets anciens', 'book of ancient secrets'))
             LIMIT 1",
            [$character->getId(), $build->getId()],
        );
    }
}
