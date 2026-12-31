<?php
declare(strict_types=1);
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_shared_proficiency_substitution', columns: ['character_id', 'grant_rule_id', 'original_id'], options: ['where' => 'build_id IS NULL'])]
#[ORM\UniqueConstraint(name: 'uniq_build_proficiency_substitution', columns: ['build_id', 'grant_rule_id', 'original_id'], options: ['where' => 'build_id IS NOT NULL'])]
class CharacterProficiencySubstitution
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CharacterBuild $build = null;
    public function getBuild(): ?CharacterBuild { return $this->build; }

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'proficiencySubstitutions'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Character $character,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private ProficiencyGrantRule $grantRule,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private ProficiencyDefinition $original,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private ProficiencyDefinition $replacement,
        CharacterBuild|false|null $build = null,
    ) {
        $this->build = \App\Service\TrainingAcquisitionScope::owner($character, $grantRule, $build);
    }
    public function getId(): ?int { return $this->id; }
    public function getCharacter(): Character { return $this->character; }
    public function getGrantRule(): ProficiencyGrantRule { return $this->grantRule; }
    public function getOriginal(): ProficiencyDefinition { return $this->original; }
    public function getReplacement(): ProficiencyDefinition { return $this->replacement; }
    public function setReplacement(ProficiencyDefinition $replacement): void { $this->replacement = $replacement; }

}

