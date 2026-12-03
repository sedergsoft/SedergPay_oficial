<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Security\TotpService;
use PHPUnit\Framework\TestCase;

final class TotpServiceTest extends TestCase
{
    public function testGeneratesHighEntropyRecoveryCodes(): void
    {
        $result = (new TotpService())->generateRecoveryCodes(8);

        self::assertCount(8, $result['plain']);
        self::assertCount(8, $result['hashed']);
        self::assertSame($result['plain'], array_values(array_unique($result['plain'])));

        foreach ($result['plain'] as $index => $code) {
            self::assertMatchesRegularExpression('/^[A-F0-9]{4}(?:-[A-F0-9]{4}){3}$/', $code);
            self::assertSame(hash('sha256', $code), $result['hashed'][$index]);
        }
    }

    public function testConsumesMatchingRecoveryCodeExactlyOnce(): void
    {
        $service = new TotpService();
        $generated = $service->generateRecoveryCodes(2);
        $target = $generated['plain'][0];

        $remaining = $service->consumeRecoveryCode($target, $generated['hashed']);
        self::assertNotNull($remaining);
        self::assertCount(1, $remaining);
        self::assertSame([$generated['hashed'][1]], $remaining);

        self::assertNull($service->consumeRecoveryCode($target, $remaining));
    }

    public function testRecoveryCodeComparisonIsCaseInsensitive(): void
    {
        $service = new TotpService();
        $generated = $service->generateRecoveryCodes(1);
        $lowercase = strtolower($generated['plain'][0]);

        self::assertNotNull($service->consumeRecoveryCode($lowercase, $generated['hashed']));
    }

    public function testStillAcceptsLegacyTenCharacterRecoveryCodes(): void
    {
        $legacy = 'ABCDE-FGHIJ';
        $stored = [hash('sha256', $legacy)];

        self::assertSame([], (new TotpService())->consumeRecoveryCode($legacy, $stored));
    }

    public function testRejectsUnknownRecoveryCode(): void
    {
        $generated = (new TotpService())->generateRecoveryCodes(1);

        self::assertNull((new TotpService())->consumeRecoveryCode('AAAA-BBBB-CCCC-DDDD', $generated['hashed']));
    }
}
