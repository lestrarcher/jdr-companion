<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{CharacterFeatureDefinition, SpellDefinition, TemporaryEffectDefinition};
use App\Enum\SpellSchool;
use App\Service\TemporaryEffectCatalogue;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

trait TemporaryEffectFixtures
{
    private static function effectRows(): array
    {
        return require __DIR__.'/TemporaryEffectFixtureData.php';
    }

    private function fixtureCatalogue(): TemporaryEffectCatalogue
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAllAssociative')->willReturn(array_map(static fn ($row) => [
            'effect_key' => $row['key'], 'version' => $row['version'], 'payload' => json_encode($row, JSON_THROW_ON_ERROR),
            'enabled' => $row['key'] !== 'rage' || $row['version'] === 2 ? 1 : 0,
        ], self::effectRows()));
        return new TemporaryEffectCatalogue($db);
    }

    private function seedEffectDefinitions(EntityManagerInterface $em, ?SpellDefinition $mage = null): void
    {
        $mage ??= (new SpellDefinition('mage-armor', 'Armure de mage', 1, SpellSchool::Abjuration, '1 action', 'contact', '8 heures', 'Fixture'))->setImportKey('aidedd-2014:armure-de-mage');
        $bless = (new SpellDefinition('bless', 'Bénédiction', 1, SpellSchool::Enchantment, '1 action', '9 m', '1 minute', 'Fixture'))->setImportKey('aidedd-2014:benediction')->setConcentration(true);
        $rage = new CharacterFeatureDefinition('rage', 'Rage');
        $song = new CharacterFeatureDefinition('bladesinging-bladesong', 'Chant de lame');
        foreach ([$mage, $bless, $rage, $song] as $entity) $em->persist($entity);
        foreach (self::effectRows() as $row) {
            $spell = match ($row['key']) { 'mage-armor' => $mage, 'bless' => $bless, default => null };
            $feature = match ($row['key']) { 'rage' => $rage, 'bladesong' => $song, default => null };
            $em->persist(new TemporaryEffectDefinition($row, $spell, $feature, $row['key'] !== 'rage' || $row['version'] === 2));
        }
        $em->flush();
    }
}
