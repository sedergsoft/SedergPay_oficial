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
            'TRANSFERMOVIL_ETECSA,TRANSFERENCIA,9205959877771234,55820206',
            TransfermovilQr::build('9205959877771234', '55820206')
        );
    }

    public function testBuildsTransfermovilPayloadWithAmountAndCurrency(): void
    {
        // Formato principal: siempre TRANSFERMOVIL_ETECSA,TRANSFERENCIA,cuenta,móvil
        self::assertSame(
            'TRANSFERMOVIL_ETECSA,TRANSFERENCIA,9205959877771234,55820206',
            TransfermovilQr::build('9205959877771234', '55820206', '150.50', 'CUP')
        );
    }

    public function testNormalizesCurrency(): void
    {
        self::assertSame(
            'TRANSFERMOVIL_ETECSA,TRANSFERENCIA,9205959877771234,55820206',
            TransfermovilQr::build('9205959877771234', '55820206', '150', 'cup')
        );
    }

    public function testRejectsInvalidAmount(): void
    {
        $this->expectException(DomainException::class);
        TransfermovilQr::build('9205959877771234', '55820206', '-1', 'CUP');
    }

    public function testRejectsAccountWithMoreThanSixteenDigits(): void
    {
        $this->expectException(DomainException::class);
        TransfermovilQr::build('92059598777712345', '55820206');
    }

    public function testRejectsAccountWithLessThanSixteenDigits(): void
    {
        $this->expectException(DomainException::class);
        TransfermovilQr::build('920595987777123', '55820206');
    }

    public function testRejectsConfirmationPhoneWithWrongLength(): void
    {
        $this->expectException(DomainException::class);
        TransfermovilQr::build('9205959877771234', '558202060');
    }
}
