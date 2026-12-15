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

    public function testAutomaticProficiencyCannotBeRenewable(): void
    {
        $rule = (new ProficiencyGrantRule('Fixture'))->setCharacterFeatureDefinition(new CharacterFeatureDefinition('fixture', 'Fixture'))
            ->setRenewableAfterLongRest(true);
        $this->expectException(\LogicException::class);
        $rule->validateRule();
    }
}
