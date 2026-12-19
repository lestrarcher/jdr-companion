<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Beast;
use App\Enum\CreatureType;
use App\Service\SpellInvocationRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class SpellInvocationRuleTest extends TestCase
{
    private static function rule(): array
    {
        return ['kind'=>'summon','selectionMode'=>'player','durationMinutes'=>60,'concentrationEnd'=>'manual','zeroHp'=>'end','quantityTiers'=>[],
            'options'=>[['key'=>'demon','label'=>'Un démon','quantity'=>1,'maximumChallengeRating'=>'5','challengeRatingPerLevel'=>1,
                'creatureTypes'=>['fiend'],'requiredSubtypes'=>['demon'],'referenceSlugs'=>[]]]];
    }

    private function profile(int $id,string $slug,CreatureType $type,?string $fp,array $subtypes=[]): Beast
    {
        $profile = new Beast($slug);
        (new \ReflectionProperty(Beast::class,'id'))->setValue($profile,$id);
        $profile->classify($type,$subtypes);
        $profile->edit($slug,$slug,$fp,null,['armorClass'=>13,'hitPoints'=>11,'hitDice'=>'2d8+2',
            'abilities'=>['str'=>12,'dex'=>15,'con'=>12,'int'=>3,'wis'=>12,'cha'=>6],'speed'=>['walk'=>12]]);
        return $profile;
    }

    public function testDemonRequiresTypeSubtypeAndEffectiveSlotLimit(): void
    {
        $rule = SpellInvocationRule::normalize(self::rule(),4,true);
        $base = SpellInvocationRule::resolve($rule,4,4)[0];
        $raised = SpellInvocationRule::resolve($rule,4,5)[0];
        self::assertSame('5',$base['maximumChallengeRating']);
        self::assertSame('6',$raised['maximumChallengeRating']);
        self::assertSame(1,$raised['quantity']);
        $demon = $this->profile(1,'demon',CreatureType::Fiend,'6',['demon']);
        self::assertFalse(SpellInvocationRule::allows($base,$demon));
        self::assertTrue(SpellInvocationRule::allows($raised,$demon));
        self::assertFalse(SpellInvocationRule::allows($raised,$this->profile(2,'diable',CreatureType::Fiend,'5',['devil'])));
        self::assertFalse(SpellInvocationRule::allows($raised,$this->profile(3,'loup',CreatureType::Beast,'1/4',['demon'])));
        self::assertFalse(SpellInvocationRule::allows($raised,$this->profile(4,'unknown',CreatureType::Fiend,null,['demon'])));
        self::assertFalse(SpellInvocationRule::allows($raised,new Beast('incomplete')));
    }

    public function testAnimalQuantityTiersAreAbsoluteAndFpFractionsExact(): void
    {
        $rule=self::rule();
        $rule['quantityTiers']=[['level'=>9,'multiplier'=>4],['level'=>5,'multiplier'=>2],['level'=>7,'multiplier'=>3]];
        $rule['options'][0]=array_replace($rule['options'][0],['key'=>'animals','quantity'=>8,'maximumChallengeRating'=>'1/4','challengeRatingPerLevel'=>0,'creatureTypes'=>['beast'],'requiredSubtypes'=>[]]);
        $rule=SpellInvocationRule::normalize($rule,3,true);
        foreach ([3=>8,4=>8,5=>16,6=>16,7=>24,8=>24,9=>32] as $level=>$count) {
            self::assertSame($count,SpellInvocationRule::resolve($rule,3,$level)[0]['quantity']);
        }
        $option=SpellInvocationRule::resolve($rule,3,5)[0];
        self::assertTrue(SpellInvocationRule::allows($option,$this->profile(1,'wolf',CreatureType::Beast,'1/4')));
        self::assertTrue(SpellInvocationRule::allows($option,$this->profile(2,'rat',CreatureType::Beast,'1/8')));
        self::assertFalse(SpellInvocationRule::allows($option,$this->profile(3,'bear',CreatureType::Beast,'1/2')));
    }

    public function testMixedSelectionValidatesQuantitiesAndRolledHitPoints(): void
    {
        $rule=self::rule();
        $rule['options'][0]=array_replace($rule['options'][0],['quantity'=>3,'maximumChallengeRating'=>'1/4','challengeRatingPerLevel'=>0,'creatureTypes'=>['beast'],'requiredSubtypes'=>[],'referenceSlugs'=>['wolf','owl']]);
        $option=SpellInvocationRule::resolve(SpellInvocationRule::normalize($rule,3,true),3,3)[0];
        $wolf=$this->profile(1,'wolf',CreatureType::Beast,'1/4');
        $owl=$this->profile(2,'owl',CreatureType::Beast,'0');
        $other=$this->profile(3,'other',CreatureType::Beast,'0');
        self::assertFalse(SpellInvocationRule::allows($option,$other));
        $selection=['optionKey'=>'demon','entries'=>[['referenceId'=>2,'quantity'=>1],['referenceId'=>1,'quantity'=>2,'rolledHitPoints'=>[6,12]]]];
        self::assertSame([['referenceId'=>1,'quantity'=>2,'maximumHitPoints'=>[8,14]],['referenceId'=>2,'quantity'=>1,'maximumHitPoints'=>[11]]],
            SpellInvocationRule::validateSelection($option,$selection,[$wolf,$owl]));
        $bad=$selection; $bad['entries'][1]['quantity']=1; $bad['entries'][1]['rolledHitPoints']=[6];
        $this->expectException(UnprocessableEntityHttpException::class);
        SpellInvocationRule::validateSelection($option,$bad,[$wolf,$owl]);
    }

    public static function invalidRules(): iterable
    {
        $rule=self::rule();
        yield 'unknown fields' => [$rule+['clientStatistics'=>[]]];
        yield 'invalid concentration policy' => [array_replace($rule,['concentrationEnd'=>'none'])];
        yield 'no options' => [array_replace($rule,['options'=>[]])];
        yield 'duplicate options' => [array_replace($rule,['options'=>[$rule['options'][0],$rule['options'][0]]])];
        yield 'excessive multiplied quantity' => [array_replace($rule,['quantityTiers'=>[['level'=>5,'multiplier'=>64]],'options'=>[array_replace($rule['options'][0],['quantity'=>2])]])];
        yield 'duplicate levels' => [array_replace($rule,['quantityTiers'=>[['level'=>5,'multiplier'=>2],['level'=>5,'multiplier'=>3]]])];
        yield 'bad rating' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['maximumChallengeRating'=>'1/3'])]])];
        yield 'client-defined type' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['creatureTypes'=>['other']])]])];
        yield 'negative scaling' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['challengeRatingPerLevel'=>-1])]])];
    }
    #[DataProvider('invalidRules')]
    public function testRejectInvalidRules(array $rule): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        SpellInvocationRule::normalize($rule,4,true);
    }
}
