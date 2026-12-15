<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Visual association only; the selected state is stored on the character. */
#[ORM\Entity]
#[ORM\Table(name: 'post_rest_choice_icon')]
#[ORM\Index(name: 'idx_post_rest_choice_icon', columns: ['icon_id'])]
class PostRestChoiceIcon
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: PostRestChoiceDefinition::class)]
    #[ORM\JoinColumn(name: 'choice_key', referencedColumnName: 'choice_key', nullable: false, onDelete: 'CASCADE')]
    private PostRestChoiceDefinition $definition;

    #[ORM\Id]
    #[ORM\Column(length: 100)]
    private string $optionKey;

    #[ORM\ManyToOne(targetEntity: ReferenceIcon::class)]
    #[ORM\JoinColumn(name: 'icon_id', nullable: false, onDelete: 'RESTRICT')]
    private ReferenceIcon $icon;

    public function __construct(PostRestChoiceDefinition $definition, string $optionKey, ReferenceIcon $icon)
    {
        if (!$definition->allows($optionKey)) throw new \InvalidArgumentException('Option post-repos inconnue.');
        $this->definition = $definition;
        $this->optionKey = $optionKey;
        $this->icon = $icon;
    }
}
