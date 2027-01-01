<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{Character, CharacterBuild};
use Doctrine\DBAL\Connection;

/** Uses actual feature provenance, including the owner of selected feature options. */
final readonly class SpellAcquisitionScope
{
    public function __construct(private Connection $db, private CharacterFeatureResolver $features) {}

    public function owner(Character $character, int $featureId, ?CharacterBuild $build = null): ?int
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $scopes = [];
        foreach ($this->features->acquisitionRules($character, build: $build) as $rule) {
            if ($rule->getFeatureDefinition()->getId() !== $featureId) continue;
            if (($key = $rule->getChoiceProvenance()) !== null) {
                $row = $this->db->fetchAssociative('SELECT build_id FROM character_feature_choice WHERE key=? AND character_id=?', [$key,$character->getId()]);
                if (!$row) throw new \DomainException('Provenance du sort introuvable.');
                $scopes[] = $row['build_id'] !== null;
            } elseif ($rule->getCharacter() !== null) {
                // Existing direct MJ grants remain character-wide.
                $scopes[] = false;
            } else {
                $scopes[] = FeatureChoiceReader::isBuildScoped($rule);
            }
        }
        $scopes = array_values(array_unique($scopes, SORT_REGULAR));
        if (count($scopes) !== 1) throw new \DomainException('Provenance du sort absente ou mixte : arbitrage requis.');
        if ($scopes[0] && $build->getId() === null) throw new \DomainException('Le build doit être enregistré avant une acquisition de sort.');
        // A catalogue edit must not silently reinterpret an existing acquisition's owner.
        if ($this->db->fetchOne('SELECT 1 FROM character_feature_spell a JOIN feature_spell_grant g ON g.id=a.grant_id WHERE a.character_id=? AND g.feature_id=? AND '.($scopes[0] ? 'a.build_id IS NULL' : 'a.build_id IS NOT NULL').' LIMIT 1', [$character->getId(), $featureId])) {
            throw new \DomainException('La provenance du sort contredit la portée historique : arbitrage requis.');
        }
        return $scopes[0] ? $build->getId() : null;
    }
}
