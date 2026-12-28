<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Character, CharacterMagicItem, CharacterStartingEquipmentGrant};
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Called only by CharacterBuilderService, after the first level and training
 * have been validated, inside its creation transaction. Not an HTTP endpoint.
 */
final readonly class StartingEquipmentGrantService
{
    private const MAX_INTEGER = 2147483647;

    public function __construct(
        private EntityManagerInterface $em,
        private StartingEquipmentResolver $resolver,
        private StartingEquipmentMasteryResolver $masteries,
        private CharacterInventory $inventory,
        private WizardSpellbookWriter $spellbooks,
    ) {}

    /** Validate request shape without trusting client-supplied items or amounts. */
    public static function selection(mixed $raw): ?array
    {
        if ($raw === null) return null;
        if (!is_array($raw) || array_is_list($raw)
            || array_diff(array_keys($raw), ['classConfigurationId', 'backgroundConfigurationId', 'classChoices', 'backgroundChoices', 'deferredHandling']) !== []
            || !is_int($raw['classConfigurationId'] ?? null) || $raw['classConfigurationId'] < 1
            || !array_key_exists('backgroundConfigurationId', $raw)
            || ($raw['backgroundConfigurationId'] !== null && (!is_int($raw['backgroundConfigurationId']) || $raw['backgroundConfigurationId'] < 1))) {
            throw new \DomainException('Sélection d’équipement initial invalide.');
        }
        foreach (['classChoices', 'backgroundChoices'] as $field) {
            if (array_key_exists($field, $raw) && !is_array($raw[$field])) {
                throw new \DomainException('Choix d’équipement invalides : '.$field.'.');
            }
        }
        $handling = $raw['deferredHandling'] ?? 'reject';
        if (!in_array($handling, ['reject', 'manual'], true)
            || (array_key_exists('deferredHandling', $raw) && $raw['deferredHandling'] === null)) {
            throw new \DomainException('Mode de gestion des équipements différés invalide.');
        }
        return $raw + ['classChoices' => [], 'backgroundChoices' => [], 'deferredHandling' => 'reject'];
    }

    public function grantForCreation(Character $character, array $selection): CharacterStartingEquipmentGrant
    {
        $selection = self::selection($selection);
        if (!$this->em->getConnection()->isTransactionActive() || $character->getId() === null
            || !$this->em->contains($character) || $character->getTotalLevel() !== 1) {
            throw new \DomainException('L’équipement initial doit être attribué à la création au niveau 1.');
        }
        $this->em->lock($character, LockMode::PESSIMISTIC_WRITE);
        if ($this->em->getRepository(CharacterStartingEquipmentGrant::class)->findOneBy(['character' => $character]) !== null) {
            throw new \DomainException('L’équipement initial a déjà été attribué.');
        }
        $firstLevel = $character->getClassLevels()->first();
        if (!$firstLevel || $firstLevel->getPosition() !== 1) {
            throw new \DomainException('Classe initiale introuvable.');
        }
        $class = $firstLevel->getCharacterClass();
        $background = $character->getBackground();
        $result = $this->resolver->resolve(
            $character->getCampaign(),
            $class,
            $background,
            $selection['classConfigurationId'],
            $selection['backgroundConfigurationId'],
            $selection['classChoices'],
            $selection['backgroundChoices'],
            $this->masteries->resolve($character),
        );
        if ($result['hasUnresolvedRequirements'] && $selection['deferredHandling'] !== 'manual') {
            throw new \DomainException('Des babioles ou objets narratifs restent à choisir. Confirmez leur gestion manuelle ou choisissez la création manuelle.');
        }

        $snapshot = [
            'version' => 1,
            'classConfigurationId' => $selection['classConfigurationId'],
            'backgroundConfigurationId' => $selection['backgroundConfigurationId'],
            'manualBackground' => $background !== null && $selection['backgroundConfigurationId'] === null,
            'amountCopper' => $result['amountCopper'],
            'deferredRequirements' => $result['deferredRequirements'],
            'deferredHandling' => $selection['deferredHandling'],
            'items' => [],
        ];

        // The character lock serializes repeated calls until the final unique
        // receipt insert. Build its immutable snapshot with actual possession IDs.
        // The enclosing transaction rolls everything back on failure.
        foreach ($result['items'] as $line) {
            if ($class->getSlug() === 'wizard' && $line['importKey'] === 'phb2014-gear-spellbook') {
                if ($line['quantity'] !== 1) {
                    throw new \DomainException('Un seul grimoire initial fonctionnel est autorisé pour le magicien.');
                }
                // The ordinary gear definition is not a functional spellbook.
                // Reuse the same book that the spell acquisition flow uses.
                $bookId = $this->spellbooks->ensureBook($character);
                $book = $this->em->find(CharacterMagicItem::class, $bookId);
                if (!$book instanceof CharacterMagicItem || $book->getMagicItem() === null) {
                    throw new \LogicException('Grimoire initial introuvable.');
                }
                $snapshot['items'][] = [
                    'itemId' => $book->getMagicItem()->getId(), 'quantity' => 1,
                    'ownedItemIds' => [$bookId], 'requestedItemId' => $line['itemId'],
                ];
                continue;
            }
            try {
                $possessions = $this->inventory->acquire($character, $line['itemId'], $line['quantity'], false);
            } catch (NotFoundHttpException $exception) {
                throw new \DomainException('Un objet initial n’est plus disponible.', 0, $exception);
            }
            $snapshot['items'][] = [
                'itemId' => $line['itemId'], 'quantity' => $line['quantity'],
                'ownedItemIds' => array_map(static fn (CharacterMagicItem $owned) => $owned->getId(), $possessions),
            ];
        }

        // All monetary definitions are in copper equivalents; display whole
        // gold and silver coins rather than hundreds of copper pieces.
        $wallet = $character->getWallet();
        $copper = $result['amountCopper'];
        $wallet->setGoldPieces($this->addCoins($wallet->getGoldPieces(), intdiv($copper, 100)));
        $wallet->setSilverPieces($this->addCoins($wallet->getSilverPieces(), intdiv($copper % 100, 10)));
        $wallet->setCopperPieces($this->addCoins($wallet->getCopperPieces(), $copper % 10));

        $receipt = new CharacterStartingEquipmentGrant($character, $snapshot);
        $this->em->persist($wallet);
        $this->em->persist($receipt);
        $this->em->flush();
        return $receipt;
    }

    private function addCoins(int $current, int $amount): int
    {
        if ($amount > self::MAX_INTEGER - $current) throw new \DomainException('Le portefeuille dépasse la capacité autorisée.');
        return $current + $amount;
    }
}
