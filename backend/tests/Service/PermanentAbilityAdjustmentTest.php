<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\{Campaign, Character, CharacterAbilityAdjustment, CharacterMagicItem, MagicItem, MagicItemAbilityEffect, User};
use App\Enum\{Ability, AbilityAdjustmentOperation, AbilityAdjustmentSource, AbilityEffectOperation};
use App\Service\CharacterAbilityCalculator;
use PHPUnit\Framework\TestCase;

final class PermanentAbilityAdjustmentTest extends TestCase
{
    public function testBoundsPermanentProjectionAndEquipmentOrder(): void
    {
        $character = new Character($this->createMock(Campaign::class), 'hero', 'Hero', Character::TYPE_PLAYER);
        $calculator = new CharacterAbilityCalculator();
        foreach (Ability::cases() as $ability) {
            $character->getAbilityScore($ability)->setBaseValue(14);
            $entry = new CharacterAbilityAdjustment($character, $ability, AbilityAdjustmentOperation::Increase, 30, AbilityAdjustmentSource::Narrative, 'Reward');
            $character->addAbilityAdjustment($entry);
            self::assertSame(30, $calculator->calculate($character, $ability)->effectiveValue);
            self::assertSame(44, $calculator->calculatePermanentValue($character, $ability));
            $entry->updateNarrative($ability, -30, 'Curse', null);
            self::assertSame(1, $calculator->calculate($character, $ability)->effectiveValue);
            self::assertSame(14, $character->getAbilityScore($ability)->getBaseValue());
            $character->removeAbilityAdjustment($entry);
            self::assertSame(14, $calculator->calculate($character, $ability)->effectiveValue);
        }
        $entry = new CharacterAbilityAdjustment($character, Ability::Strength, AbilityAdjustmentOperation::Increase, -2, AbilityAdjustmentSource::Narrative, 'Curse');
        $character->addAbilityAdjustment($entry);
        $set = new CharacterAbilityAdjustment($character, Ability::Strength, AbilityAdjustmentOperation::Set, 16, AbilityAdjustmentSource::Other, 'Existing set');
        $character->addAbilityAdjustment($set);
        self::assertSame(16, $calculator->calculatePermanentValue($character, Ability::Strength));
        $item = new MagicItem(null, 'Strength item', null, $this->createMock(User::class));
        $item->classify('other', true, true, 'free', null);
        $item->addAbilityEffect(new MagicItemAbilityEffect($item, Ability::Strength, AbilityEffectOperation::Minimum, 19));
        $owned = (new CharacterMagicItem($character, $item))->setEquipped(true);
        $character->addMagicItem($owned);
        self::assertSame(19, $calculator->calculate($character, Ability::Strength)->effectiveValue);
        self::assertSame(16, $calculator->calculatePermanentValue($character, Ability::Strength));
        $owned->setEquipped(false);
        self::assertSame(16, $calculator->calculate($character, Ability::Strength)->effectiveValue);
        $initial = $character->getDefaultBuild();
        $other = new \App\Entity\CharacterBuild($character, 'Other');
        $other->getAbilityScore(Ability::Strength)->setBaseValue(6);
        $character->setActiveBuild($other);
        $owned->setEquipped(true);
        foreach ([$initial, $other] as $build) {
            self::assertSame(19, $calculator->calculate($character, Ability::Strength, build: $build)->effectiveValue);
            self::assertSame(16, $calculator->calculatePermanentValue($character, Ability::Strength, build: $build));
        }
        self::assertSame($other, $character->getActiveBuild());
    }
}
