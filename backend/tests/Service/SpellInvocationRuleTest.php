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

    public function testShepherdAddsHpPerDieToMeanAndPhysicalRollsWithoutChangingReference(): void
    {
        $rule = self::rule();
        $rule['options'][0] = array_replace($rule['options'][0], [
            'quantity'=>3,'creatureTypes'=>['beast','fey','fiend'],'requiredSubtypes'=>[],
        ]);
        $rule = SpellInvocationRule::normalize($rule,3,true);
        $wolf = $this->profile(1,'wolf',CreatureType::Beast,'1/4');
        $fey = $this->profile(2,'fey',CreatureType::Fey,'1/4');
        $demon = $this->profile(3,'demon',CreatureType::Fiend,'1/4');
        $selection = ['optionKey'=>'demon','entries'=>[
            ['referenceId'=>1,'quantity'=>1,'rolledHitPoints'=>[6]],
            ['referenceId'=>2,'quantity'=>1],
            ['referenceId'=>3,'quantity'=>1],
        ]];
        foreach ([5=>[[8],[11],[11]],6=>[[12],[15],[11]],11=>[[12],[15],[11]]] as $level=>$maxima) {
            $option = SpellInvocationRule::resolve($rule,3,3,false,[],$level)[0];
            self::assertSame($maxima,array_column(SpellInvocationRule::validateSelection($option,$selection,[$wolf,$fey,$demon]),'maximumHitPoints'));
        }
        $profile = ['statBlock'=>$wolf->getStatBlock()];
        $boosted = \App\Service\ShepherdInvocation::snapshot($profile,$option,$wolf);
        self::assertSame(['bonusHitPoints'=>4,'guardianHealing'=>5],$boosted['shepherd']);
        self::assertSame(15,$boosted['statBlock']['hitPoints']);
        self::assertSame('2d8+2',$boosted['statBlock']['hitDice']);
        self::assertSame(11,$wolf->getStatBlock()['hitPoints']);
        self::assertSame($profile,\App\Service\ShepherdInvocation::snapshot($profile,$option,$demon));
        $withoutDice = array_replace($profile['statBlock'],['hitDice'=>null]);
        self::assertSame(['bonusHitPoints'=>0,'guardianHealing'=>5],\App\Service\ShepherdInvocation::benefits($option,$fey,$withoutDice));
        self::assertNull(\App\Service\ShepherdInvocation::benefits($option+['mountType'=>'celestial'],$wolf,$profile['statBlock']));
        self::assertSame(['bonusHitPoints'=>4,'guardianHealing'=>5],\App\Service\ShepherdInvocation::benefits($option+['mountType'=>'fey'],$demon,$profile['statBlock']));
        self::assertNull(\App\Service\ShepherdInvocation::benefits(array_replace($option,['familiarEligibility'=>['standard']]),$wolf,$profile['statBlock']));
    }

    public function testShepherdUsesDruidClassLevelNotTotalCharacterLevel(): void
    {
        $owner = new \App\Entity\User();
        $campaign = new \App\Entity\Campaign($owner,'shepherd-fixture','Shepherd fixture');
        $character = new \App\Entity\Character($campaign,'shepherd','Shepherd',\App\Entity\Character::TYPE_PLAYER);
        $druid = new \App\Entity\CharacterClass('druid','Druide',8,2,\App\Enum\SpellcastingProgressionType::Full);
        $wizard = new \App\Entity\CharacterClass('wizard','Magicien',6,2,\App\Enum\SpellcastingProgressionType::Full);
        $subclass = new \App\Entity\CharacterSubclass($druid,'circle-of-the-shepherd','Cercle du Berger');
        $moon = new \App\Entity\CharacterSubclass($druid,'moon','Cercle de la Lune');
        for ($i=1; $i<=6; ++$i) {
            $character->addClassLevel(new \App\Entity\CharacterClassLevel($character,$druid,$i,$i===2 ? $subclass : null));
        }
        for ($i=7; $i<=10; ++$i) {
            $character->addClassLevel(new \App\Entity\CharacterClassLevel($character,$wizard,$i));
        }
        self::assertSame(6,\App\Service\ShepherdInvocation::druidLevel($character));
        $character->getClassLevels()->get(1)->setSubclass($moon);
        self::assertSame(0,\App\Service\ShepherdInvocation::druidLevel($character));
    }

    public function testSteedProfileSwitchesTypeWithoutChangingReference(): void
    {
        $rule = array_replace(self::rule(), ['kind'=>'mount','durationMinutes'=>null,'concentrationEnd'=>'none','zeroHp'=>'manual']);
        $rule['options'][0] = array_replace($rule['options'][0],['maximumChallengeRating'=>null,'challengeRatingPerLevel'=>0,
            'creatureTypes'=>['beast'],'requiredSubtypes'=>[],'referenceSlugs'=>['horse'],'mountType'=>'celestial']);
        $resolved=SpellInvocationRule::resolve(SpellInvocationRule::normalize($rule,2,false),2,2)[0];
        self::assertSame('celestial',$resolved['mountType']);
        $profile=['creatureType'=>'beast','creatureSubtypes'=>[],'statBlock'=>['abilities'=>['int'=>2],'languages'=>[],'hitPoints'=>19]];
        $bound=\App\Service\SpellMountBond::snapshot($profile,$resolved['mountType']);
        self::assertSame('celestial',$bound['creatureType']);
        self::assertSame(6,$bound['statBlock']['abilities']['int']);
        self::assertSame(19,$bound['statBlock']['hitPoints']);
        self::assertSame(2,$profile['statBlock']['abilities']['int']);
        $rule['options'][0]['quantity']=2;
        $this->expectException(UnprocessableEntityHttpException::class);
        SpellInvocationRule::normalize($rule,2,false);
    }

    public function testNecromancyOptionsUnlockAndScaleFromTheirOwnLevel(): void
    {
        $rule = array_replace(self::rule(), ['kind'=>'controlled','durationMinutes'=>1440,'concentrationEnd'=>'none']);
        $base = array_replace($rule['options'][0],['key'=>'ghoul','quantity'=>3,'quantityMode'=>'up-to','quantityPerLevel'=>1,
            'maximumChallengeRating'=>null,'challengeRatingPerLevel'=>0,'creatureTypes'=>['undead'],'requiredSubtypes'=>[],'referenceSlugs'=>['goule']]);
        $rule['options'] = [$base,array_replace($base,['key'=>'renew','action'=>'renew']),
            array_replace($base,['key'=>'ghast','minimumCastingLevel'=>8,'quantity'=>2,'referenceSlugs'=>['bleme']])];
        $rule = SpellInvocationRule::normalize($rule,6,false);
        self::assertSame([3,3],array_column(SpellInvocationRule::resolve($rule,6,6),'quantity'));
        self::assertSame([5,5,2],array_column(SpellInvocationRule::resolve($rule,6,8),'quantity'));
        self::assertSame([6,6,3],array_column(SpellInvocationRule::resolve($rule,6,9),'quantity'));
        self::assertSame(['optionKey'=>'renew','entries'=>[],'creatureIds'=>[1,2]],SpellInvocationRule::normalizeSelection(['optionKey'=>'renew','entries'=>[],'creatureIds'=>[2,1]]));
    }

    public function testDanseMacabreBonusIsAddedOnceToActualAttackAndDamage(): void
    {
        $profile=['naturalWeapons'=>[['attackBonus'=>4,'damageComponents'=>[['dice'=>'1d6+2','type'=>'piercing'],['dice'=>'1d4','type'=>'poison']]]]];
        $new=\App\Service\InvocationCasterBonus::snapshot($profile,3);
        self::assertSame(7,$new['naturalWeapons'][0]['attackBonus']);
        self::assertSame(['1d6+5','1d4'],array_column($new['naturalWeapons'][0]['damageComponents'],'dice'));
        self::assertSame(4,$profile['naturalWeapons'][0]['attackBonus']);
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

    public function testFamiliarTagsAreIndependentOfTypeAndRequireChainPact(): void
    {
        $rule = array_replace(self::rule(), ['kind'=>'familiar','durationMinutes'=>null,'concentrationEnd'=>'none']);
        $rule['options'][0] = array_replace($rule['options'][0], [
            'maximumChallengeRating'=>null,'challengeRatingPerLevel'=>0,'creatureTypes'=>['beast','fey','fiend'],'requiredSubtypes'=>[],
        ]);
        $rule = SpellInvocationRule::normalize($rule,1,false);
        $standard = $this->profile(1,'custom-fey',CreatureType::Fey,'0');
        $standard->setFamiliarEligibility('standard');
        $chain = $this->profile(2,'quasit',CreatureType::Fiend,'1');
        $chain->setFamiliarEligibility('chain');
        $untagged = $this->profile(3,'wolf',CreatureType::Beast,'0');
        $basic = SpellInvocationRule::resolve($rule,1,1)[0];
        $advanced = SpellInvocationRule::resolve($rule,1,1,true)[0];
        self::assertTrue(SpellInvocationRule::allows($basic,$standard));
        self::assertFalse(SpellInvocationRule::allows($basic,$chain));
        self::assertTrue(SpellInvocationRule::allows($advanced,$chain));
        self::assertFalse(SpellInvocationRule::allows($advanced,$untagged));
        $rule['options'][0]['quantity'] = 2;
        $this->expectException(UnprocessableEntityHttpException::class);
        SpellInvocationRule::normalize($rule,1,false);
    }

    public function testSpiritReferencesAreExplicitAndUseFixedScaledHitPoints(): void
    {
        $rule = self::rule();
        $rule['options'][0] = array_replace($rule['options'][0], [
            'profileMode'=>'spirit','maximumChallengeRating'=>null,'challengeRatingPerLevel'=>0,
            'referenceSlugs'=>['mist','earth'],
        ]);
        $rule = SpellInvocationRule::normalize($rule,4,true);
        $mist = $this->profile(1,'mist',CreatureType::Fiend,null,['demon']);
        $mist->setSpiritScaling(['baseLevel'=>4,'hitPointsPerLevel'=>10,'armorClassPerLevel'=>1,
            'multiattack'=>'half-level','useCasterAttackBonus'=>true,'useCasterSaveDc'=>true]);
        $earth = $this->profile(2,'earth',CreatureType::Fiend,null,['demon']);
        $unknown = $this->profile(3,'unknown',CreatureType::Fiend,null,['demon']);
        $unknown->setSpiritScaling($mist->getSpiritScaling());
        $option = SpellInvocationRule::resolve($rule,4,6,false,['spellAttackBonus'=>8,'spellSaveDc'=>16])[0];
        self::assertTrue(SpellInvocationRule::allows($option,$mist));
        self::assertFalse(SpellInvocationRule::allows($option,$earth));
        self::assertFalse(SpellInvocationRule::allows($option,$unknown));
        self::assertFalse(SpellInvocationRule::allows(SpellInvocationRule::resolve($rule,4,6)[0],$mist));
        self::assertFalse(SpellInvocationRule::allows(SpellInvocationRule::resolve($rule,3,6,false,['spellAttackBonus'=>8,'spellSaveDc'=>16])[0],$mist));
        $ordinary = SpellInvocationRule::resolve(SpellInvocationRule::normalize(self::rule(),4,true),4,6)[0];
        self::assertFalse(SpellInvocationRule::allows($ordinary,$mist));
        $selection = ['optionKey'=>'demon','entries'=>[['referenceId'=>1,'quantity'=>1]]];
        self::assertSame([['referenceId'=>1,'quantity'=>1,'maximumHitPoints'=>[31]]], SpellInvocationRule::validateSelection($option,$selection,[$mist]));
        $selection['entries'][0]['rolledHitPoints'] = [10];
        $this->expectException(UnprocessableEntityHttpException::class);
        SpellInvocationRule::validateSelection($option,$selection,[$mist]);
    }

    public function testObjectSizeBudgetSupportsMixedAndPartialSelectionAtEffectiveLevel(): void
    {
        $rule = self::rule();
        $rule['options'][0] = array_replace($rule['options'][0], [
            'quantity'=>10,'quantityMode'=>'budget','quantityPerLevel'=>2,
            'sizeCosts'=>['Tiny'=>1,'Small'=>1,'Medium'=>2,'Large'=>4,'Huge'=>8],
            'maximumChallengeRating'=>null,'challengeRatingPerLevel'=>0,
            'creatureTypes'=>['construct'],'requiredSubtypes'=>[],
            'referenceSlugs'=>['tiny','huge','unsupported'],
        ]);
        $rule = SpellInvocationRule::normalize($rule,5,true);
        $profiles = [];
        foreach ([1=>['tiny','Tiny',20],2=>['huge','Huge',80],3=>['unsupported','Gargantuan',100],4=>['foreign','Tiny',20]] as $id=>[$slug,$size,$hp]) {
            $profile = $this->profile($id,$slug,CreatureType::Construct,null);
            $profile->edit($slug,$slug,null,null,array_replace($profile->getStatBlock(),['size'=>$size,'hitPoints'=>$hp,'hitDice'=>null]));
            $profiles[] = $profile;
        }
        foreach ([5=>10,6=>12,7=>14,8=>16,9=>18] as $level=>$budget) {
            self::assertSame($budget,SpellInvocationRule::resolve($rule,5,$level)[0]['quantity']);
        }
        $option = SpellInvocationRule::resolve($rule,5,5)[0];
        self::assertFalse(SpellInvocationRule::allows($option,$profiles[2]));
        self::assertFalse(SpellInvocationRule::allows($option,$profiles[3]));
        self::assertSame(8,SpellInvocationRule::selectionCost($option,$profiles[1]));
        $selection = ['optionKey'=>'demon','entries'=>[['referenceId'=>1,'quantity'=>2],['referenceId'=>2,'quantity'=>1]]];
        self::assertSame([[20,20],[80]],array_column(SpellInvocationRule::validateSelection($option,$selection,$profiles),'maximumHitPoints'));
        $selection['entries'][0]['quantity'] = 1;
        self::assertCount(2,SpellInvocationRule::validateSelection($option,$selection,$profiles));
        $selection['entries'][0]['quantity'] = 4;
        self::assertCount(2,SpellInvocationRule::validateSelection(SpellInvocationRule::resolve($rule,5,6)[0],$selection,$profiles));
        $this->expectException(UnprocessableEntityHttpException::class);
        SpellInvocationRule::validateSelection($option,$selection,$profiles);
    }

    public function testAdditiveUpToQuantityAllowsFewerServantsButNeverExceedsCap(): void
    {
        $rule = array_replace(self::rule(), ['durationMinutes'=>480,'concentrationEnd'=>'none']);
        $rule['options'][0] = array_replace($rule['options'][0], [
            'quantity'=>1,'quantityPerLevel'=>2,'quantityMode'=>'up-to',
            'maximumChallengeRating'=>null,'challengeRatingPerLevel'=>0,
            'creatureTypes'=>['construct'],'requiredSubtypes'=>[],'referenceSlugs'=>['servant'],
        ]);
        $rule = SpellInvocationRule::normalize($rule,3,false);
        $servant = $this->profile(1,'servant',CreatureType::Construct,null);
        $option = SpellInvocationRule::resolve($rule,3,9)[0];
        self::assertSame(13,$option['quantity']);
        $selection = ['optionKey'=>'demon','entries'=>[['referenceId'=>1,'quantity'=>2]]];
        self::assertSame(2,SpellInvocationRule::validateSelection($option,$selection,[$servant])[0]['quantity']);
        $selection['entries'][0]['quantity'] = 14;
        $this->expectException(UnprocessableEntityHttpException::class);
        SpellInvocationRule::validateSelection($option,$selection,[$servant]);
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
        yield 'unknown quantity mode' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['quantityMode'=>'other'])]])];
        yield 'negative quantity scaling' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['quantityPerLevel'=>-1])]])];
        yield 'additive and multiplicative' => [array_replace($rule,['quantityTiers'=>[['level'=>5,'multiplier'=>2]],'options'=>[array_replace($rule['options'][0],['quantityPerLevel'=>2])]])];
        yield 'excessive additive quantity' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['quantityPerLevel'=>64])]])];
        yield 'zero size cost' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['quantityMode'=>'budget','sizeCosts'=>['Tiny'=>0],'referenceSlugs'=>['test']])]])];
        yield 'unscoped size budget' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['quantityMode'=>'budget','sizeCosts'=>['Tiny'=>1]])]])];
        yield 'cost on exact quantity' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['sizeCosts'=>['Tiny'=>1]])]])];
        yield 'negative scaling' => [array_replace($rule,['options'=>[array_replace($rule['options'][0],['challengeRatingPerLevel'=>-1])]])];
    }
    #[DataProvider('invalidRules')]
    public function testRejectInvalidRules(array $rule): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        SpellInvocationRule::normalize($rule,4,true);
    }
}
