<?php
declare(strict_types=1);
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_shared_language_choice', columns: ['character_id', 'source_key', 'language_id'], options: ['where' => 'build_id IS NULL'])]
#[ORM\UniqueConstraint(name: 'uniq_build_language_choice', columns: ['build_id', 'source_key', 'language_id'], options: ['where' => 'build_id IS NOT NULL'])]
class CharacterLanguageChoice
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'languageChoices'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Character $character,
        #[ORM\Column(length: 160)]
        private string $sourceKey,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private LanguageDefinition $language,
        // The acquisition service derives ownership from the source, never its label.
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?CharacterBuild $build = null,
    ) {
        if ($build !== null) \App\Service\TrainingAcquisitionScope::build($character, $build);
    }
    public function getId(): ?int { return $this->id; }
    public function getCharacter(): Character { return $this->character; }
    public function getSourceKey(): string { return $this->sourceKey; }
    public function getLanguage(): LanguageDefinition { return $this->language; }
    public function getBuild(): ?CharacterBuild { return $this->build; }

}

