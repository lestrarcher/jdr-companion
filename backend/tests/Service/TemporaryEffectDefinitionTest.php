<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\{TemporaryEffectContext, TemporaryEffectDefinition, TemporaryEffectModifier};
use App\Entity\{Campaign, Character, CharacterActiveEffect, GameSession, User};
use App\Service\{TemporaryEffectCatalogue, TemporaryEffectResolver};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TemporaryEffectDefinitionTest extends TestCase
{
    public function testPilotPoliciesAndTashaMetadata(): void
    {
        $catalogue = new TemporaryEffectCatalogue();
        $mage = $catalogue->get('mage-armor', 1);
        $song = $catalogue->get('bladesong', 1);
        self::assertSame('8 heures', $mage->durationLabel);
        self::assertFalse($mage->endOnShortRest);
        self::assertTrue($mage->endOnLongRest);
        self::assertSame('character', $mage->target);
        self::assertSame('self', $song->target);
        self::assertTrue($song->endOnShortRest);
        self::assertTrue($song->endOnLongRest);
        self::assertSame(['type' => 'bonus_action', 'uses' => 'proficiency-bonus', 'recharge' => 'long-rest'], $song->activation);
        $this->expectException(\InvalidArgumentException::class);
        $catalogue->get('bladesong', 2);
    }

    public function testInformationalEffectHasNoMechanicalContributions(): void
    {
        $catalogue = new TemporaryEffectCatalogue();
        $definition = $catalogue->get('bless', 1);
        self::assertSame([], $definition->modifiers);
        self::assertNotEmpty($definition->informationalBenefits);
        self::assertTrue($definition->concentration);
        self::assertSame($definition, $catalogue->forSpell('aidedd-2014:benediction'));
        self::assertSame(3, $definition->spellApplication['maximumTargets']);
    }

    public function testExplicitModifiersStackAcrossPilotsButNotOccurrences(): void
    {
        $campaign = new Campaign((new User())->setEmail('effects@example.invalid'), 'effects', 'Effects');
        $target = new Character($campaign, 'hero', 'Hero', Character::TYPE_PLAYER);
        $session = new GameSession($campaign, 'session', 'Session');
        $mage = new CharacterActiveEffect($target, $target, 'mage-armor', 0, 1, $session);
        $song = new CharacterActiveEffect($target, $target, 'bladesong', 0, 1, $session);
        $otherSong = new CharacterActiveEffect($target, $target, 'bladesong', 0, 1, $session);
        $resolver = new TemporaryEffectResolver(new TemporaryEffectCatalogue());
        $negative = $resolver->resolve([$mage, $song, $otherSong], new TemporaryEffectContext($target, ['intelligence' => -2]));
        self::assertCount(5, $negative['contributions']);
        self::assertSame('non-stacking', $negative['excluded'][0]['reason']);
        self::assertSame(13, $negative['contributions'][0]['formula']['value']);
        self::assertSame('full', $negative['contributions'][0]['formula']['dexterity']);
        self::assertSame([1, 3, 1], array_values(array_column($negative['contributions'], 'value')));
        self::assertSame('constitution:concentration', $negative['contributions'][4]['scope']);
        $positive = $resolver->resolve([$song], new TemporaryEffectContext($target, ['intelligence' => 4]));
        self::assertSame(4, $positive['contributions'][0]['value']);
        self::assertSame(4, $positive['contributions'][3]['value']);
        $blocked = $resolver->resolve([$mage, $song], new TemporaryEffectContext($target, [], 'heavy'));
        self::assertSame([], $blocked['contributions']);
        self::assertCount(2, $blocked['excluded']);
        self::assertSame([], $resolver->resolve([], new TemporaryEffectContext($target))['contributions']);
    }

    public function testEquipmentPoliciesDistinguishLightArmorAndShield(): void
    {
        $target = new Character($this->createMock(Campaign::class), 'hero', 'Hero', Character::TYPE_PLAYER);
        $catalogue = new TemporaryEffectCatalogue();
        self::assertNull($catalogue->get('mage-armor', 1)->equipmentFailure(new TemporaryEffectContext($target, shield: true)));
        self::assertNotNull($catalogue->get('mage-armor', 1)->equipmentFailure(new TemporaryEffectContext($target, armorType: 'light')));
        self::assertNull($catalogue->get('bladesong', 1)->equipmentFailure(new TemporaryEffectContext($target, armorType: 'light')));
        self::assertNotNull($catalogue->get('bladesong', 1)->equipmentFailure(new TemporaryEffectContext($target, shield: true)));
        self::assertNotNull($catalogue->get('bladesong', 1)->equipmentFailure(new TemporaryEffectContext($target, armorType: 'unknown')));
    }

    #[DataProvider('invalidModifiers')]
    public function testInvalidModifiersAreRejected(array $modifier): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TemporaryEffectModifier::fromArray($modifier);
    }

    public static function invalidModifiers(): iterable
    {
        yield [['key' => 'bonus', 'type' => 'unknown']];
        yield [['key'=>'damage', 'type'=>'weapon-damage-bonus', 'scope'=>'melee:strength', 'value'=>0]];
        yield [['key'=>'damage', 'type'=>'weapon-damage-bonus', 'scope'=>'ranged:strength', 'value'=>2]];
        yield [['key'=>'resist', 'type'=>'damage-resistance', 'scope'=>'unknown']];
        yield [['key'=>'restrict', 'type'=>'restriction', 'scope'=>'unknown']];
        yield [['key'=>'check', 'type'=>'ability-check-advantage', 'scope'=>'strength', 'conditions'=>null]];
        yield [['key'=>'check', 'type'=>'ability-check-advantage', 'scope'=>'strength', 'conditions'=>['unknown']]];
        yield [['key'=>'damage', 'type'=>'weapon-damage-bonus', 'scope'=>'melee:strength', 'value'=>2, 'classScaling'=>null]];
        yield [['key'=>'damage', 'type'=>'weapon-damage-bonus', 'scope'=>'melee:strength', 'value'=>2, 'classScaling'=>['class'=>'barbarian', 'steps'=>[['level'=>9, 'value'=>3], ['level'=>1, 'value'=>2]]]]];
        yield [['key' => 'bonus', 'type' => 'armor-class-bonus', 'value' => '3']];
        yield [['key' => 'bonus', 'type' => 'armor-class-bonus', 'ability' => 'intelligence', 'minimum' => 1, 'value' => 3]];
        yield [['key' => 'bonus', 'type' => 'armor-class-bonus', 'ability' => 'unknown', 'minimum' => 1]];
        yield [['key' => 'bonus', 'type' => 'armor-class-bonus', 'value' => 3, 'duration' => 60]];
        yield [['key' => 'bonus', 'type' => 'saving-throw-bonus', 'value' => 3, 'scope' => 'constitution:unknown']];
        yield [['key' => 'bonus', 'type' => 'skill-advantage', 'scope' => 'all']];
        yield [['key' => 'bonus', 'type' => 'walking-speed-bonus', 'value' => -3]];
        yield [['key' => 'bonus', 'type' => 'armor-class-formula', 'formula' => ['type' => 'formula', 'value' => 13]]];
    }

    #[DataProvider('invalidDefinitions')]
    public function testInvalidDefinitionsAreRejected(array $overrides): void
    {
        $rows = json_decode(file_get_contents(__DIR__.'/../../data/reference/dnd-2014-temporary-effects.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->expectException(\InvalidArgumentException::class);
        TemporaryEffectDefinition::fromArray(array_replace($rows[0], $overrides));
    }

    public static function invalidDefinitions(): iterable
    {
        yield [['version' => 0]];
        yield [['informationalBenefits' => ['']]];
        yield [['concentration' => 'true']];
        yield [['spellApplication' => ['importKey'=>'test', 'baseLevel'=>1, 'maximumTargets'=>3, 'additionalTargetsPerLevel'=>2]]];
        yield [['endOnShortRest' => 'false']];
        yield [['manualRemoval' => false]];
        yield [['remainingMinutes' => 480]];
        yield [['equipmentConditions' => ['unknown']]];
        yield [['equipmentConditions' => ['no-armor', 'no-armor']]];
        yield [['modifiers' => []]];
        yield [['modifiers' => [
            ['key' => 'same', 'type' => 'walking-speed-bonus', 'value' => 3],
            ['key' => 'same', 'type' => 'walking-speed-bonus', 'value' => 4],
        ]]];
    }
}
