<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\{ControlledCreatureCommands, ControlledCreatureProfiles};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class ControlledCreatureCommandsTest extends TestCase
{
    private function creation(): array
    {
        return ['requestId'=>'f51c95ca-275a-4cc7-98db-2918790c9fbb','name'=>'Groupe','kind'=>'summon','sourceLabel'=>'Attribution test',
            'entries'=>[['referenceId'=>1,'quantity'=>2]]];
    }

    public function testNormalizationAndNoClientOwnedStatistics(): void
    {
        $command = ControlledCreatureCommands::creation($this->creation());
        self::assertSame('player',$command['entries'][0]['control']);
        self::assertNull($command['entries'][0]['rolledHitPoints']);
        self::assertSame(2,$command['entries'][0]['quantity']);
        $this->expectException(UnprocessableEntityHttpException::class);
        ControlledCreatureCommands::creation($this->creation() + ['profiles'=>[]]);
    }

    public static function invalidEntries(): iterable
    {
        yield 'non-integer quantity' => [['referenceId'=>1,'quantity'=>'2']];
        yield 'zero quantity' => [['referenceId'=>1,'quantity'=>0]];
        yield 'group too large' => [['referenceId'=>1,'quantity'=>65]];
        yield 'one total per individual' => [['referenceId'=>1,'quantity'=>2,'rolledHitPoints'=>[6]]];
        yield 'negative roll' => [['referenceId'=>1,'quantity'=>1,'rolledHitPoints'=>[-2]]];
        yield 'spoofed max HP' => [['referenceId'=>1,'quantity'=>1,'maximumHitPoints'=>500]];
        yield 'invalid control' => [['referenceId'=>1,'quantity'=>1,'control'=>null]];
    }

    #[DataProvider('invalidEntries')]
    public function testRejectMalformedCreation(array $entry): void
    {
        $payload = $this->creation();
        $payload['entries'] = [$entry];
        $this->expectException(UnprocessableEntityHttpException::class);
        ControlledCreatureCommands::creation($payload);
    }

    public function testMixedGroupsAreBoundedByTotalQuantity(): void
    {
        $payload = $this->creation();
        $payload['entries'] = [['referenceId'=>1,'quantity'=>40],['referenceId'=>2,'quantity'=>25]];
        $this->expectException(UnprocessableEntityHttpException::class);
        ControlledCreatureCommands::creation($payload);
    }

    public function testRolledHpUsesPhysicalDiceAndModifier(): void
    {
        $profile = ['statBlock'=>['hitPoints'=>11,'hitDice'=>'2d8+2']];
        self::assertSame(11,ControlledCreatureProfiles::maximum($profile,null));
        self::assertSame(4,ControlledCreatureProfiles::maximum($profile,2));
        self::assertSame(18,ControlledCreatureProfiles::maximum($profile,16));
        self::assertSame(1,ControlledCreatureProfiles::maximum(['statBlock'=>['hitDice'=>'1d4-2']],1));
        $this->expectException(UnprocessableEntityHttpException::class);
        ControlledCreatureProfiles::maximum($profile,17);
    }

    public function testActionsDoNotAcceptArbitraryJsonOrNegativeAmounts(): void
    {
        self::assertSame(['revision'=>2,'action'=>'damage','value'=>3], ControlledCreatureCommands::individualAction(['revision'=>2,'action'=>'damage','amount'=>3]));
        foreach ([
            ['revision'=>2,'action'=>'damage','amount'=>-1],
            ['revision'=>2,'action'=>'heal','amount'=>0],
            ['revision'=>2,'action'=>'rename','name'=>''],
            ['revision'=>2,'action'=>'set-presence','presence'=>'ended'],
            ['revision'=>2,'action'=>'damage','amount'=>2,'profiles'=>[]],
            ['revision'=>2,'action'=>'set-control','control'=>'other'],
        ] as $invalid) {
            try { ControlledCreatureCommands::individualAction($invalid); self::fail('Invalid action accepted'); }
            catch (UnprocessableEntityHttpException) { self::assertTrue(true); }
        }
        self::assertSame(0, ControlledCreatureCommands::individualAction(['revision'=>2,'action'=>'temporary-hp','amount'=>0])['value']);
    }
}
