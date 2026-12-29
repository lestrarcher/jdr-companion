<?php
declare(strict_types=1);
namespace App\Entity;

use App\Service\StartingEquipmentRules;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity, ORM\HasLifecycleCallbacks]
#[ORM\Table(name: 'starting_trinket_table')]
#[ORM\UniqueConstraint(name: 'uniq_trinket_table_official', columns: ['import_key'], options: ['where'=>"((origin)::text = 'OFFICIAL'::text)"])]
#[ORM\UniqueConstraint(name: 'uniq_trinket_table_private', columns: ['owner_id','import_key'], options: ['where'=>"(((origin)::text = 'CUSTOM'::text) AND (campaign_id IS NULL))"])]
#[ORM\UniqueConstraint(name: 'uniq_trinket_table_campaign', columns: ['campaign_id','import_key'], options: ['where'=>'(campaign_id IS NOT NULL)'])]
class StartingTrinketTable
{
    use EquipmentReferenceScope;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /**
     * Stable result keys and inclusive dice ranges, independent of catalogue IDs.
     * An empty table is a draft and cannot be rolled or selected.
     * @var list<array{key:string,from:int,to:int,name:string,description:?string}>
     */
    #[ORM\Column(type: 'json')]
    private array $entries = [];

    public function __construct(
        string $key,
        #[ORM\Column(length: 150)] private string $name,
        #[ORM\Column] private int $dieSides,
        #[ORM\Column(length: 255, nullable: true)] private ?string $sourceReference = null,
        ?User $owner = null,
        ?Campaign $campaign = null,
        array $entries = [],
    ) {
        $this->initializeScope($key, $owner, $campaign);
        $this->validateMetadata();
        $this->entries = $this->normalize($entries);
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getDieSides(): int { return $this->dieSides; }
    public function getSourceReference(): ?string { return $this->sourceReference; }
    public function getEntries(): array { return $this->entries; }
    public function isReady(): bool { return $this->entries !== []; }

    /** Import may fill a draft, but never silently overwrite an existing table. */
    public function fill(array $entries): void
    {
        $normalized = $this->normalize($entries);
        if ($normalized === [] || ($this->isReady() && $normalized !== $this->entries)) {
            throw new \DomainException('Une table publiée ne peut pas être remplacée par cet import.');
        }
        $this->entries = $normalized;
    }

    /** Explicit editor operation, separate from the non-overwriting seed import. */
    public function replaceCustomContents(self $replacement, bool $allowOfficial = false): void
    {
        if ((!$allowOfficial && $this->getOrigin() !== \App\Enum\ReferenceOrigin::Custom)
            || $replacement->getOrigin() !== $this->getOrigin()
            || $replacement->getImportKey() !== $this->getImportKey()
            || $replacement->getOwner() !== $this->getOwner()
            || $replacement->getCampaign() !== $this->getCampaign()) {
            throw new \DomainException('Identité ou portée de table protégée.');
        }
        $replacement->validate();
        $this->name = $replacement->name;
        $this->dieSides = $replacement->dieSides;
        $this->sourceReference = $replacement->sourceReference;
        $this->entries = $replacement->entries;
    }

    public function resolveRoll(int $roll): array
    {
        $this->validate();
        if (!$this->isReady() || $roll < 1 || $roll > $this->dieSides) {
            throw new \DomainException('Table de babioles indisponible ou résultat hors limites.');
        }
        foreach ($this->entries as $entry) {
            if ($roll >= $entry['from'] && $roll <= $entry['to']) return $entry;
        }
        throw new \DomainException('Résultat absent de la table.');
    }

    #[ORM\PrePersist, ORM\PreUpdate]
    public function validate(): void
    {
        $this->validateScope();
        $this->validateMetadata();
        $this->normalize($this->entries);
    }

    private function validateMetadata(): void
    {
        StartingEquipmentRules::label($this->name, 0);
        if ($this->dieSides < 2 || $this->dieSides > 1000
            || ($this->sourceReference !== null && (trim($this->sourceReference) === '' || mb_strlen($this->sourceReference) > 255))) {
            throw new \DomainException('Métadonnées de table de babioles invalides.');
        }
    }

    private function normalize(array $entries): array
    {
        if (!array_is_list($entries)) throw new \DomainException('Liste de résultats invalide.');
        if ($entries === []) return [];
        $result = $keys = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)
                || array_diff(array_keys($entry), ['key','from','to','name','description']) !== []
                || !is_string($entry['key'] ?? null) || !is_int($entry['from'] ?? null)
                || !is_int($entry['to'] ?? null) || !is_string($entry['name'] ?? null)
                || (array_key_exists('description', $entry) && $entry['description'] !== null && !is_string($entry['description']))) {
                throw new \DomainException('Résultat de babiole invalide.');
            }
            $key = $entry['key'];
            $name = trim($entry['name']);
            $description = isset($entry['description']) ? trim($entry['description']) : null;
            StartingEquipmentRules::key($key);
            if (isset($keys[$key]) || $name === '' || mb_strlen($name) > 200
                || ($description !== null && mb_strlen($description) > 10000)
                || $entry['from'] < 1 || $entry['to'] < $entry['from'] || $entry['to'] > $this->dieSides) {
                throw new \DomainException('Clé, libellé ou plage de babiole invalide.');
            }
            $keys[$key] = true;
            $result[] = ['key'=>$key, 'from'=>$entry['from'], 'to'=>$entry['to'], 'name'=>$name,
                'description'=>$description === '' ? null : $description];
        }
        usort($result, static fn (array $a, array $b) => $a['from'] <=> $b['from']);
        $next = 1;
        foreach ($result as $entry) {
            if ($entry['from'] !== $next) throw new \DomainException('La table doit couvrir chaque résultat une seule fois.');
            $next = $entry['to'] + 1;
        }
        if ($next !== $this->dieSides + 1) throw new \DomainException('Plage finale de la table incomplète.');
        return $result;
    }
}
