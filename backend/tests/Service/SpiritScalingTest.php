<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\SpiritScaling;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class SpiritScalingTest extends TestCase
{
    private function scaling(): array
    {
        return ['baseLevel'=>3,'hitPointsPerLevel'=>10,'armorClassPerLevel'=>1,
            'multiattack'=>'half-level','useCasterAttackBonus'=>true,'useCasterSaveDc'=>true];
    }

    public function testBaseAndRaisedLevelSnapshotsPreserveSourceAndVariantFeatures(): void
    {
        $profile = ['statBlock'=>['armorClass'=>13,'hitPoints'=>30,'speed'=>['fly'=>12]],
            'features'=>[['id'=>1,'name'=>'Ailes de brume']],
            'naturalWeapons'=>[
                ['attackBonus'=>0,'damageComponents'=>[['dice'=>'1d8+6','type'=>'force','perLevel'=>1]]],
                ['attackBonus'=>null,'damageComponents'=>[['dice'=>'4','type'=>'cold','perLevel'=>2],['dice'=>'1d6','type'=>'force']]],
            ]];
        $scaling = SpiritScaling::normalize($this->scaling(), $profile['statBlock']);
        $base = SpiritScaling::snapshot($profile,$scaling,3,['spellAttackBonus'=>7,'spellSaveDc'=>15]);
        $raised = SpiritScaling::snapshot($profile,$scaling,6,['spellAttackBonus'=>9,'spellSaveDc'=>17]);
        self::assertSame(30,$base['statBlock']['hitPoints']);
        self::assertSame(13,$base['statBlock']['armorClass']);
        self::assertSame(1,$base['spirit']['attackCount']);
        self::assertSame(60,$raised['statBlock']['hitPoints']);
        self::assertSame(16,$raised['statBlock']['armorClass']);
        self::assertNull($raised['statBlock']['hitDice']);
        self::assertSame(['castingLevel'=>6,'attackCount'=>3,'spellAttackBonus'=>9,'spellSaveDc'=>17],$raised['spirit']);
        self::assertSame(9,$raised['naturalWeapons'][0]['attackBonus']);
        self::assertSame('1d8+9',$raised['naturalWeapons'][0]['damageComponents'][0]['dice']);
        self::assertNull($raised['naturalWeapons'][1]['attackBonus']);
        self::assertSame('10',$raised['naturalWeapons'][1]['damageComponents'][0]['dice']);
        self::assertSame('1d6',$raised['naturalWeapons'][1]['damageComponents'][1]['dice']);
        self::assertSame($profile['features'],$raised['features']);
        self::assertSame($profile['statBlock']['speed'],$raised['statBlock']['speed']);
        self::assertSame('1d8+6',$profile['naturalWeapons'][0]['damageComponents'][0]['dice']);
        self::assertSame(30,$profile['statBlock']['hitPoints']);
    }

    public function testFixedCombatValuesRemainUnchangedWithoutCasterScaling(): void
    {
        $scaling = array_replace($this->scaling(),['multiattack'=>'none','useCasterAttackBonus'=>false,'useCasterSaveDc'=>false]);
        $profile = ['statBlock'=>['armorClass'=>13,'hitPoints'=>30],
            'naturalWeapons'=>[['attackBonus'=>4,'damageComponents'=>[['dice'=>'1d6-2','perLevel'=>1]]]]];
        $snapshot = SpiritScaling::snapshot($profile,$scaling,5,[]);
        self::assertSame(4,$snapshot['naturalWeapons'][0]['attackBonus']);
        self::assertSame('1d6',$snapshot['naturalWeapons'][0]['damageComponents'][0]['dice']);
        self::assertNull($snapshot['spirit']['attackCount']);
        self::assertNull($snapshot['spirit']['spellSaveDc']);
    }

    public function testInvalidProgressionsAndMissingCasterStatisticsAreRejected(): void
    {
        foreach ([['baseLevel'=>0],['baseLevel'=>1],['hitPointsPerLevel'=>-1],['armorClassPerLevel'=>10],['useCasterAttackBonus'=>1]] as $bad) {
            try {
                SpiritScaling::normalize(array_replace($this->scaling(),$bad),['armorClass'=>13,'hitPoints'=>30]);
                self::fail('Invalid scaling allowed.');
            } catch (UnprocessableEntityHttpException) {}
        }
        try {
            SpiritScaling::combat($this->scaling(),2,['spellAttackBonus'=>7,'spellSaveDc'=>15]);
            self::fail('Lower casting level accepted.');
        } catch (UnprocessableEntityHttpException) {}
        $this->expectException(UnprocessableEntityHttpException::class);
        SpiritScaling::combat($this->scaling(),3,['spellAttackBonus'=>7]);
    }
}
