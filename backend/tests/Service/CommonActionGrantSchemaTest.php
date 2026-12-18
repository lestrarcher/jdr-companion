<?php
declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\CommonActionGrantSchema;
use PHPUnit\Framework\TestCase;

final class CommonActionGrantSchemaTest extends TestCase
{
    private function grant(array $overrides = []): array
    {
        return array_replace(['action'=>'dash', 'section'=>'bonus', 'cost'=>0, 'condition'=>'', 'effect'=>''], $overrides);
    }

    public function testValidatesJsonObjectsAndEmptyConfiguration(): void
    {
        $config = ['hideParent'=>true, 'grants'=>[$this->grant(['cost'=>1, 'effect'=>' Saut doublé '])]];
        $normalized = CommonActionGrantSchema::validate(json_decode(json_encode($config, JSON_THROW_ON_ERROR)));
        self::assertTrue(CommonActionGrantSchema::requiresCounter($normalized));
        self::assertSame('Saut doublé', $normalized['grants'][0]['effect']);
        self::assertNull(CommonActionGrantSchema::validate(['hideParent'=>false, 'grants'=>[]]));
    }

    public function testRejectsInvalidConfigurations(): void
    {
        foreach ([
            [['hideParent'=>true, 'grants'=>[$this->grant(['action'=>'unknown'])]], true],
            [['hideParent'=>true, 'grants'=>[$this->grant(['section'=>'unknown'])]], true],
            [['hideParent'=>true, 'grants'=>[$this->grant(['cost'=>-1])]], true],
            [['hideParent'=>true, 'grants'=>[$this->grant(), $this->grant()]], true],
            [['hideParent'=>true, 'grants'=>[$this->grant(['action'=>'attack'])]], true],
            [['hideParent'=>false, 'grants'=>[$this->grant(['cost'=>1])]], false],
            [['hideParent'=>true, 'grants'=>[$this->grant()]], false],
        ] as [$configuration, $feature]) {
            try {
                CommonActionGrantSchema::validate($configuration, $feature);
                self::fail('Configuration accepted incorrectly');
            } catch (\InvalidArgumentException $expected) {
                self::assertNotEmpty($expected->getMessage());
            }
        }
    }
}
