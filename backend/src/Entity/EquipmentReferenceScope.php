<?php
declare(strict_types=1);
namespace App\Entity;

use App\Enum\ReferenceOrigin;
use Doctrine\ORM\Mapping as ORM;

/** Shared metadata for starting-equipment definitions, never character state. */
trait EquipmentReferenceScope
{
    #[ORM\Column(length: 120)]
    private string $importKey;
    #[ORM\Column(length: 4)]
    private string $edition = '2014';
    #[ORM\Column(length: 8, enumType: ReferenceOrigin::class)]
    private ReferenceOrigin $origin;
    #[ORM\ManyToOne, ORM\JoinColumn(onDelete: 'RESTRICT')]
    private ?User $owner;
    #[ORM\ManyToOne, ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Campaign $campaign;

    private function initializeScope(string $key, ?User $owner, ?Campaign $campaign): void
    {
        \App\Service\StartingEquipmentRules::key($key);
        $this->importKey = $key;
        $this->owner = $owner ?? $campaign?->getOwner();
        $this->campaign = $campaign;
        $this->origin = $this->owner === null ? ReferenceOrigin::Official : ReferenceOrigin::Custom;
        $this->validateScope();
    }

    private function validateScope(): void
    {
        if ($this->edition !== '2014' || (($this->origin === ReferenceOrigin::Official) !== ($this->owner === null))
            || ($this->campaign !== null && $this->campaign->getOwner() !== $this->owner)) {
            throw new \DomainException('Portée de référence incohérente.');
        }
    }

    public function getImportKey(): string { return $this->importKey; }
    public function getEdition(): string { return $this->edition; }
    public function getOrigin(): ReferenceOrigin { return $this->origin; }
    public function getOwner(): ?User { return $this->owner; }
    public function getCampaign(): ?Campaign { return $this->campaign; }
}
