<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Shared visual override only. The action definitions and mechanics are not persisted here. */
#[ORM\Entity]
#[ORM\Table(name: 'common_action_icon')]
#[ORM\Index(name: 'idx_common_action_icon_icon', columns: ['icon_id'])]
class CommonActionIcon
{
    #[ORM\Id]
    #[ORM\Column(length: 80)]
    private string $actionKey;

    #[ORM\ManyToOne(targetEntity: ReferenceIcon::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private ReferenceIcon $icon;
}
