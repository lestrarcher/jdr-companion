<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{EquipmentPack, MagicItem, StartingEquipment, StartingEquipmentEntry};
use App\Enum\StartingEquipmentEntryType;
use Doctrine\ORM\EntityManagerInterface;

/** Validate complete definitions before an importer/editor persists them; never grant inventory. */
final readonly class StartingEquipmentValidator
{
    public function __construct(private EntityManagerInterface $em) {}

    public function validate(StartingEquipment|EquipmentPack $definition): void
    {
        $definition->validate();
        if ($definition instanceof EquipmentPack) {
            foreach ($definition->getItems() as $line) $this->requireCatalogueItem($line->getItem());
            return;
        }
        foreach ($definition->getEntries() as $entry) $this->entry($entry);
        foreach ($definition->getGroups() as $group) foreach ($group->getOptions() as $option) foreach ($option->getEntries() as $entry) $this->entry($entry);
    }

    private function entry(StartingEquipmentEntry $entry): void
    {
        foreach (array_filter([$entry->getItem(), ...$entry->getCandidates()]) as $item) $this->requireCatalogueItem($item);
        if ($entry->getPack() !== null) $this->validate($entry->getPack());
        if ($entry->getType() === StartingEquipmentEntryType::CatalogueChoice) {
            $count = count($this->catalogueCandidates($entry));
            if ($count === 0 || (!$entry->allowsDuplicates() && $count < $entry->getSelectionCount())) throw new \DomainException('Catalogue insuffisant pour la sélection demandée.');
        }
    }

    /** Read-only validation pool; scoped to the definition, never to an implicit session or active user. */
    public function catalogueCandidates(StartingEquipmentEntry $entry): array
    {
        $entry->validate();
        if ($entry->getType() !== StartingEquipmentEntryType::CatalogueChoice) throw new \DomainException('Sélection non dynamique.');
        return array_values(array_filter($this->em->getRepository(MagicItem::class)->findBy(['category'=>$entry->getCategory()], ['id'=>'ASC']), static function (MagicItem $item) use ($entry): bool {
            try { StartingEquipmentRules::reference($entry->getConfiguration(), $item); }
            catch (\DomainException) { return false; }
            return StartingEquipmentRules::matches($entry, $item);
        }));
    }

    private function requireCatalogueItem(MagicItem $item): void
    {
        if ($item->getId() === null || !$this->em->contains($item)) throw new \DomainException('Objet absent du catalogue chargé ; aucune création implicite.');
    }
}
