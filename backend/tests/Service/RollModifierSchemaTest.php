<?php
declare(strict_types=1);
namespace App\Tests\Service;

use App\Dto\TemporaryEffectModifier;
use App\Service\{RollModifierSchema, CharacterRollModifierCollector};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RollModifierSchemaTest extends TestCase
{
    public function testAllCategoriesOperationsAndCatalogueScopes(): void
    {
        foreach (['skill' => array_keys(RollModifierSchema::skills()),
            'ability-check' => array_column(\App\Enum\Ability::cases(), 'value'),
            'saving-throw' => [...array_column(\App\Enum\Ability::cases(), 'value'), 'constitution:concentration']] as $category => $scopes) {
            foreach ($scopes as $scope) foreach (['advantage', 'disadvantage', 'bonus'] as $operation) {
                $row = ['key' => 'test', 'type' => $category.'-'.$operation, 'scope' => $scope];
                if ($operation === 'bonus') $row['value'] = 2;
                self::assertSame([$row], RollModifierSchema::validate([$row]));
                self::assertSame($row, TemporaryEffectModifier::fromArray($row)->resolve([]));
                self::assertNotEmpty(RollModifierSchema::describe($row));
            }
        }
        self::assertSame('Avantage aux tests de compétence (Intuition)', RollModifierSchema::describe(['type' => 'skill-advantage', 'scope' => 'insight']));
        self::assertSame('Désavantage aux tests de compétence (Discrétion)', RollModifierSchema::describe(['type' => 'skill-disadvantage', 'scope' => 'stealth']));
    }

    public function testDynamicBonusesAndCommonCollectionKeepDistinctSources(): void
    {
        $row = ['key' => 'focus', 'type' => 'saving-throw-bonus', 'scope' => 'constitution:concentration', 'ability' => 'intelligence', 'minimum' => 1];
        foreach ([-2 => 1, 0 => 1, 4 => 4] as $ability => $value) {
            self::assertSame($value, TemporaryEffectModifier::fromArray($row)->resolve(['intelligence' => $ability])['value']);
        }
        $a = RollModifierSchema::resolve($row, ['intelligence' => 4]) + ['identity' => 'temporary:focus', 'source' => 'Source A'];
        $b = array_replace($a, ['identity' => 'future:feature:1', 'source' => 'Source B']);
        self::assertSame([$a, $b], CharacterRollModifierCollector::collect([$a, ['type' => 'armor-class-bonus']], [$a, $b]));
        $this->expectException(\InvalidArgumentException::class);
        RollModifierSchema::resolve($row, []);
    }

    #[DataProvider('invalid')]
    public function testInvalidDefinitions(array $row): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RollModifierSchema::validate([$row]);
    }
    public static function invalid(): iterable
    {
        foreach ([['skill-advantage', 'unknown'], ['skill-bonus', 'strength'], ['ability-check-bonus', 'athletics'],
            ['ability-check-advantage', 'constitution:concentration'], ['saving-throw-bonus', 'all'],
            ['saving-throw-advantage', 'dexterity:concentration'], ['saving-throw-disadvantage', 'insight']] as [$type, $scope]) {
            yield [['key' => 'test', 'type' => $type, 'scope' => $scope, ...(str_ends_with($type, '-bonus') ? ['value' => 2] : [])]];
        }
        yield [['key' => 'test', 'type' => 'skill-advantage', 'scope' => 'insight', 'value' => 2]];
        yield [['key' => 'test', 'type' => 'skill-bonus', 'scope' => 'insight', 'value' => '2']];
        yield [['key' => 'test', 'type' => 'skill-bonus', 'scope' => 'insight', 'value' => 31]];
        yield [['key' => 'test', 'type' => 'skill-bonus', 'scope' => 'insight', 'ability' => 'intelligence', 'minimum' => 1, 'value' => 2]];
        yield [['key' => 'test', 'type' => 'skill-bonus', 'scope' => 'insight', 'ability' => 'unknown', 'minimum' => 1]];
    }
}
