<?php
declare(strict_types=1);
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'character_resource_reserve_member')]
#[ORM\UniqueConstraint(name: 'uniq_reserve_member_source', columns: ['build_id', 'resource_key'])]
class CharacterResourceReserveMember
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne(inversedBy: 'members')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CharacterResourceReserve $reserve;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private CharacterBuild $build;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Character $character;
    #[ORM\Column(length: 100)]
    private string $resourceKey;

    public function __construct(CharacterResourceReserve $reserve, CharacterBuild $build)
    {
        if ($reserve->getCharacter() !== $build->getCharacter()
            || ($reserve->getOwnerBuild() !== null && $reserve->getOwnerBuild() !== $build)) {
            throw new \InvalidArgumentException('Association de réserve invalide.');
        }
        $this->reserve = $reserve;
        $this->build = $build;
        $this->character = $build->getCharacter();
        $this->resourceKey = $reserve->getResourceKey();
    }
    public function getBuild(): CharacterBuild { return $this->build; }
}
