<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Payment\YooKassa\YooKassaIpAllowlist;
use DomainException;
use PHPUnit\Framework\TestCase;

final class YooKassaIpAllowlistTest extends TestCase
{
    /**
     * @dataProvider allowedAddresses
     */
    public function testAllowsPublishedRanges(string $ip): void
    {
        self::assertTrue(YooKassaIpAllowlist::contains($ip), $ip);
    }

    /** @return iterable<string,array{string}> */
    public static function allowedAddresses(): iterable
    {
        yield 'ipv4 start /27' => ['185.71.76.0'];
        yield 'ipv4 end /27' => ['185.71.76.31'];
        yield 'ipv4 second /27' => ['185.71.77.12'];
        yield 'ipv4 /25' => ['77.75.153.100'];
        yield 'ipv4 single host 11' => ['77.75.156.11'];
        yield 'ipv4 single host 35' => ['77.75.156.35'];
        yield 'ipv4 /25 alternate' => ['77.75.154.130'];
        yield 'ipv6 /32' => ['2a02:5180::1'];
        yield 'ipv4-mapped ipv6' => ['::ffff:185.71.76.5'];
        yield 'bracketed ipv6' => ['[2a02:5180::abcd]'];
    }

    /**
     * @dataProvider deniedAddresses
     */
    public function testRejectsEverythingElse(string $ip): void
    {
        self::assertFalse(YooKassaIpAllowlist::contains($ip), $ip);
    }

    /** @return iterable<string,array{string}> */
    public static function deniedAddresses(): iterable
    {
        yield 'public dns' => ['8.8.8.8'];
        yield 'just outside /27' => ['185.71.76.32'];
        yield 'next subnet' => ['185.71.78.1'];
        yield 'loopback' => ['127.0.0.1'];
        yield 'ipv6 loopback' => ['::1'];
        yield 'empty' => [''];
        yield 'garbage' => ['not-an-ip'];
    }

    public function testAssertAllowedThrowsForUnknownSource(): void
    {
        $this->expectException(DomainException::class);
        YooKassaIpAllowlist::assertAllowed('203.0.113.9');
    }

    public function testRangesAreExposedForDocumentation(): void
    {
        self::assertCount(7, YooKassaIpAllowlist::ranges());
    }
}
