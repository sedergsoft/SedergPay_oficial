<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Payment\YooKassa\YooKassaProductionGate;
use DomainException;
use PHPUnit\Framework\TestCase;

final class YooKassaProductionGateTest extends TestCase
{
    public function testSandboxNeverRequiresTheProductionFlag(): void
    {
        YooKassaProductionGate::assertMethodAllowed('sandbox', ['production_enabled' => false]);
        YooKassaProductionGate::assertMethodAllowed('sandbox', null);

        self::assertTrue(true);
    }

    public function testProductionRequiresAnExplicitFlag(): void
    {
        $this->expectException(DomainException::class);
        YooKassaProductionGate::assertMethodAllowed('production', [
            'provider' => 'yookassa',
            'production_enabled' => false,
        ]);
    }

    public function testProductionAcceptsJsonConfigurationWithFlag(): void
    {
        YooKassaProductionGate::assertMethodAllowed(
            'production',
            json_encode(['provider' => 'yookassa', 'production_enabled' => true], JSON_THROW_ON_ERROR)
        );

        self::assertTrue(true);
    }

    public function testProductionAcceptsDoubleEncodedConfiguration(): void
    {
        $inner = json_encode(['production_enabled' => true], JSON_THROW_ON_ERROR);
        $outer = json_encode($inner, JSON_THROW_ON_ERROR);

        self::assertTrue(YooKassaProductionGate::flag($outer));
        self::assertSame(['production_enabled' => true], YooKassaProductionGate::decode($outer));
    }

    public function testTruthyStringsAreNotAcceptedAsFlag(): void
    {
        self::assertFalse(YooKassaProductionGate::flag(['production_enabled' => 'true']));
        self::assertFalse(YooKassaProductionGate::flag(null));
    }
}
