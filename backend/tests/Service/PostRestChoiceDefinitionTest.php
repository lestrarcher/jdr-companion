<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\{CharacterFeatureDefinition, PostRestChoiceDefinition, ProficiencyGrantRule};
use PHPUnit\Framework\TestCase;

final class PostRestChoiceDefinitionTest extends TestCase
{
    public function testNamedOptionsAreExplicitAndImmutable(): void
    {
        $definition = new PostRestChoiceDefinition('fixture-choice', new CharacterFeatureDefinition('fixture', 'Fixture'), 'État', [
            ['key'=>'a', 'label'=>'A'], ['key'=>'b', 'label'=>'B'],
        ]);
        self::assertTrue($definition->allows('a'));
        self::assertFalse($definition->allows('unknown'));
        $this->expectException(\InvalidArgumentException::class);
        new PostRestChoiceDefinition('duplicate-choice', $definition->getFeature(), 'État', [
            ['key'=>'a', 'label'=>'A'], ['key'=>'a', 'label'=>'B'],
        ]);
    }

    public function testPresentationUpdatesDoNotChangeOptionIdentitiesOrOtherOptions(): void
    {
        $definition = new PostRestChoiceDefinition('fixture-choice', new CharacterFeatureDefinition('fixture', 'Fixture'), 'État', [
            ['key'=>'a', 'label'=>'A'], ['key'=>'b', 'label'=>'B'],
        ]);
        $identities = $definition->identities();
        $definition->updatePresentation('a', '  Texte  ', 3);
        self::assertSame($identities, $definition->identities());
        self::assertSame(['key'=>'a','label'=>'A','description'=>'Texte','minimumCharacterLevel'=>3], $definition->getOptions()[0]);
        self::assertSame(['key'=>'b','label'=>'B'], $definition->getOptions()[1]);
        $definition->updatePresentation('a', '', 3);
        self::assertSame('', $definition->getOptions()[0]['description']);
        foreach ([['a', 'x', 0], ['a', 'x', 21], ['a', str_repeat('x', 4001), 3], ['missing', 'x', 3]] as $invalid) {
            $before = $definition->getOptions();
            try { $definition->updatePresentation(...$invalid); self::fail('Invalid presentation accepted.'); }
            catch (\InvalidArgumentException) {}
            self::assertSame($before, $definition->getOptions());
        }
    }

    public function testMalformedPresentationIsRejectedAtConstruction(): void
    {
        foreach ([['description'=>'Texte'], ['minimumCharacterLevel'=>3], ['description'=>null,'minimumCharacterLevel'=>3],
            ['description'=>'Texte','minimumCharacterLevel'=>'3'], ['description'=>'Texte','minimumCharacterLevel'=>0]] as $fields) {
            try {
                new PostRestChoiceDefinition('fixture-choice', new CharacterFeatureDefinition('fixture', 'Fixture'), 'État', [
                    ['key'=>'a','label'=>'A'] + $fields, ['key'=>'b','label'=>'B'],
                ]);
                self::fail('Invalid presentation accepted.');
            } catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
    }

    public function testAutomaticProficiencyCannotBeRenewable(): void
    {
        $rule = (new ProficiencyGrantRule('Fixture'))->setCharacterFeatureDefinition(new CharacterFeatureDefinition('fixture', 'Fixture'))
            ->setRenewableAfterLongRest(true);
        $this->expectException(\LogicException::class);
        $rule->validateRule();
    }
}
