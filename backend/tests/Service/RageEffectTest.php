<?php
declare(strict_types=1);
namespace App\Tests\Service;

use App\Dto\TemporaryEffectContext;
use App\Entity\{Campaign, Character, CharacterActiveEffect, CharacterClass, CharacterClassLevel, User};
use App\Service\{TemporaryEffectCatalogue, TemporaryEffectResolver, CharacterActiveEffectSerializer};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RageEffectTest extends TestCase
{
    use \App\Tests\TemporaryEffectFixtures;

    public static function levels(): array { return [[1, 0, 2], [8, 8, 2], [9, 0, 3], [15, 5, 3], [16, 0, 4], [20, 0, 4]]; }

    #[DataProvider('levels')]
    public function testClassScalingAndConditionalBenefits(int $barbarian, int $other, int $bonus): void
    {
        $character = new Character(new Campaign(new User(), 'test', 'Test'), 'hero', 'Hero', Character::TYPE_PLAYER);
        foreach (['barbarian' => $barbarian, 'fighter' => $other] as $slug => $count) {
            $class = new CharacterClass($slug, $slug, 12, 1);
            for ($i = 1; $i <= $count; ++$i) $character->addClassLevel(new CharacterClassLevel($character, $class, $character->getClassLevels()->count() + 1));
        }
        $catalogue = $this->fixtureCatalogue();
        $resolver = new TemporaryEffectResolver($catalogue);
        $effect = new CharacterActiveEffect($character, $character, 'rage', 0, 1, new \App\Entity\GameSession($character->getCampaign(), 'session', 'Session'));
        $context = new TemporaryEffectContext($character);
        $rows = $resolver->resolve([$effect, $effect], $context)['contributions'];
        self::assertCount(8, $rows);
        self::assertSame($bonus, array_values(array_filter($rows, fn ($r) => $r['type'] === 'weapon-damage-bonus'))[0]['value']);
        self::assertSame(['strength', 'strength'], array_column(array_slice($rows, 0, 2), 'scope'));
        self::assertSame(['ability-check-advantage', 'saving-throw-advantage'], array_column(array_slice($rows, 0, 2), 'type'));
        self::assertSame(['bludgeoning', 'piercing', 'slashing'], array_column(array_filter($rows, fn ($r) => $r['type'] === 'damage-resistance'), 'scope'));
        $serializer = new CharacterActiveEffectSerializer($catalogue, $resolver);
        $details = $serializer->serialize([$effect], $context)['activeEffects'][0];
        self::assertSame($details['benefits'], array_column($details['contributions'], 'label'));
        self::assertCount(3, array_filter($details['contributions'], fn ($r) => $r['type'] === 'damage-resistance'));
        $heavy = new TemporaryEffectContext($character, armorType: 'heavy');
        $blocked = $resolver->resolve([$effect], $heavy);
        self::assertSame([], $blocked['excluded']); // Heavy armor suspends benefits, not the effect.
        self::assertSame(['spellcasting', 'concentration'], array_column($blocked['contributions'], 'scope'));
        $bear = new TemporaryEffectContext($character, armorType: 'heavy', featureSlugs: ['totem-warrior-bear']);
        $resistances = array_column(array_filter($resolver->resolve([$effect], $bear)['contributions'], fn ($r) => $r['type'] === 'damage-resistance'), 'scope');
        self::assertCount(12, $resistances);
        self::assertNotContains('psychic', $resistances);
        self::assertCount(12, array_filter($serializer->serialize([$effect], $bear)['activeEffects'][0]['contributions'], fn ($r) => $r['type'] === 'damage-resistance'));
        $benefits = (new CharacterActiveEffectSerializer($catalogue, $resolver))->serialize([$effect], $heavy)['activeEffects'][0]['benefits'];
        self::assertCount(2, $benefits);
        self::assertStringContainsString('sorts', $benefits[0]);
        self::assertTrue($catalogue->get('rage', 1)->endOnShortRest);
        self::assertTrue($catalogue->get('rage', 1)->endOnLongRest);
    }
    public function testGiantBenefitsAreConditionalAndDoNotStack(): void
    {
        $character = new Character(new Campaign(new User(), 'test', 'Test'), 'hero', 'Hero', Character::TYPE_PLAYER);
        $class = new CharacterClass('barbarian', 'barbarian', 12, 1);
        for ($i = 1; $i <= 16; ++$i) $character->addClassLevel(new CharacterClassLevel($character, $class, $i));
        $catalogue = $this->fixtureCatalogue();
        $resolver = new TemporaryEffectResolver($catalogue);
        $effect = new CharacterActiveEffect($character, $character, 'rage', 0, 2, new \App\Entity\GameSession($character->getCampaign(), 'session', 'Session'));
        foreach ([ [[], null], [['giants-havoc'], 1], [['giants-havoc', 'demiurgic-colossus'], 2] ] as [$features, $reach]) {
            $context = new TemporaryEffectContext($character, featureSlugs: $features);
            $rows = array_column($resolver->resolve([$effect], $context)['contributions'], null, 'key');
            self::assertSame($reach, $rows['giant-reach']['value'] ?? $rows['colossus-reach']['value'] ?? null);
            self::assertFalse(isset($rows['giant-reach'], $rows['colossus-reach']));
            self::assertSame($reach === null ? null : 4, $rows['giant-thrown-damage']['value'] ?? null);
            self::assertSame($reach === null ? null : 'large', $rows['giant-size']['scope'] ?? null);
            self::assertSame([], $resolver->resolve([], $context)['contributions']);
        }
        $heavy = new TemporaryEffectContext($character, armorType: 'heavy', featureSlugs: ['giants-havoc']);
        $rows = array_column($resolver->resolve([$effect], $heavy)['contributions'], null, 'key');
        self::assertArrayNotHasKey('giant-thrown-damage', $rows);
        self::assertSame(1, $rows['giant-reach']['value']);
        self::assertSame(2, $catalogue->activatable()[1]->version);
    }
}
