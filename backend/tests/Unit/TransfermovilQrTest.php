<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Domain\Accounting\TransfermovilQr;
use DomainException;
use PHPUnit\Framework\TestCase;

final class TransfermovilQrTest extends TestCase
{
    public function testBuildsTransfermovilPayload(): void
    {
        self::assertSame(
            'TRANSFERMOVIL_ETECSA,TRANSFERENCIA,920595987777,55820206',
            TransfermovilQr::build('920595987777', '55820206')
        );
    }

    public function testRejectsAccountWithMoreThanTwelveDigits(): void
    {
        $this->expectException(DomainException::class);
        TransfermovilQr::build('9205959877772112', '55820206');
    }

    public function testRejectsAccountWithLessThanTwelveDigits(): void
    {
        $this->expectException(DomainException::class);
        TransfermovilQr::build('92059598777', '55820206');
    }

    public function testRejectsConfirmationPhoneWithWrongLength(): void
    {
        $this->expectException(DomainException::class);
        TransfermovilQr::build('920595987777', '558202060');
    }
}
