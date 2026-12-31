<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment;

use app\Infrastructure\Accounting\AccountingRepository;
use app\Infrastructure\Notification\NotificationService;
use app\Infrastructure\Payment\YooKassa\YooKassaApiException;
use app\Infrastructure\Payment\YooKassa\YooKassaGateway;
use app\Infrastructure\Payment\YooKassa\YooKassaTransientException;
use DomainException;
use Yii;
use yii\db\Connection;

/**
 * Procesa notificaciones de YooKassa de forma idempotente.
 *
 * El webhook NO se cree a sí mismo: se re-consulta el pago/reembolso por API
 * (`GET /v3/payments/{id}`, `GET /v3/refunds/{id}`) y solo se acredita cuando
 * el estado autoritativo es `succeeded` + `paid: true`.
 */
final class YooKassaWebhookProcessor
{
    private readonly YooKassaDepositRepository $repository;

    public function __construct(
        private readonly Connection $db,
        private readonly YooKassaGateway $gateway,
        int $bankConnectionId
    ) {
        $this->repository = new YooKassaDepositRepository($db, $bankConnectionId);
    }

    /**
     * @param array<string,mixed> $event
     * @return array{outcome:string,event_id:?int}
     */
    public function handle(
        array $event,
        bool $alreadyVerified = false,
        string $verificationMethod = 'ip_allowlist+api_refetch'
    ): array {
        $type = (string) ($event['event'] ?? '');
        $object = $event['object'] ?? null;
        if ($type === '' || !is_array($object)) {
            throw new DomainException('Malformed YooKassa webhook');
        }
        $objectId = (string) ($object['id'] ?? '');
        if ($objectId === '') {
            throw new DomainException('YooKassa webhook object has no id');
        }

        $providerEventId = hash('sha256', $type . '|' . $objectId . '|' . (string) ($object['status'] ?? ''));
        $eventId = $this->repository->beginEvent(
            $type,
            $providerEventId,
            $event,
            $this->toDbDate(isset($object['created_at']) ? (string) $object['created_at'] : null)
        );
        if ($eventId === null) {
            return ['outcome' => 'duplicate', 'event_id' => null];
        }

        try {
            $outcome = match (true) {
                str_starts_with($type, 'payment.') => $this->handlePayment($object, $alreadyVerified),
                $type === 'refund.succeeded' => $this->handleRefund($object, $alreadyVerified),
                default => 'ignored_event',
            };
            $this->repository->markEvent($eventId, 'processed', $verificationMethod, 'verified');

            return ['outcome' => $outcome, 'event_id' => $eventId];
        } catch (YooKassaTransientException $exception) {
            $this->repository->markEvent($eventId, 'failed', $verificationMethod, 'retryable', $exception->getMessage());
            throw $exception;
        } catch (YooKassaApiException $exception) {
            if ($exception->httpStatus === 404) {
                $this->repository->markEvent($eventId, 'rejected', $verificationMethod, 'not_found', $exception->getMessage());

                return ['outcome' => 'rejected', 'event_id' => $eventId];
            }
            $this->repository->markEvent($eventId, 'failed', $verificationMethod, 'retryable', $exception->getMessage());
            throw $exception;
        } catch (DomainException $exception) {
            $this->repository->markEvent($eventId, 'rejected', $verificationMethod, 'invalid', $exception->getMessage());

            return ['outcome' => 'rejected', 'event_id' => $eventId];
        } catch (\Throwable $exception) {
            $this->repository->markEvent($eventId, 'failed', $verificationMethod, 'error', $exception->getMessage());
            throw $exception;
        }
    }

    /** @param array<string,mixed> $object */
    private function handlePayment(array $object, bool $alreadyVerified): string
    {
        $payment = $alreadyVerified ? $object : $this->gateway->getPayment((string) $object['id']);
        $status = (string) ($payment['status'] ?? '');

        if (in_array($status, ['pending', 'waiting_for_capture'], true)) {
            return 'pending';
        }
        if ($status === 'canceled') {
            return $this->cancelPayment($payment);
        }
        if ($status !== 'succeeded') {
            return 'unknown_status';
        }
        if (($payment['paid'] ?? false) !== true) {
            return 'not_paid';
        }

        $deposit = $this->findDeposit($payment);
        if ($deposit === null) {
            $transactionId = $this->repository->recordPaymentTransaction($payment);
            $this->repository->openReconciliationCase('orphan_payment', $transactionId, null, null, [
                'reason' => 'Payment has no matching deposit_reference',
                'payment_id' => (string) ($payment['id'] ?? ''),
                'amount' => $payment['amount'] ?? null,
                'metadata' => $payment['metadata'] ?? null,
            ]);

            return 'orphan_payment';
        }

        $transaction = $this->db->beginTransaction();
        try {
            $locked = $this->repository->lockDeposit((int) $deposit['id']);
            if ($locked === null) {
                throw new DomainException('Deposit request disappeared during webhook processing');
            }
            if ($locked['status'] === 'confirmed') {
                $transaction->commit();

                return 'already_confirmed';
            }
            if ($locked['status'] === 'pending'
                && !empty($locked['expires_at'])
                && strtotime((string) $locked['expires_at'] . ' UTC') <= time()
            ) {
                $transactionId = $this->repository->recordPaymentTransaction($payment);
                $this->repository->openReconciliationCase('late_payment', $transactionId, (int) $locked['id'], (int) $locked['remittance_id'], [
                    'reason' => 'Payment arrived after the deposit request expired',
                    'deposit_status' => 'expired',
                    'payment_id' => (string) ($payment['id'] ?? ''),
                ]);
                $transaction->commit();

                return 'late_payment';
            }

            if ($locked['status'] !== 'pending') {
                $transactionId = $this->repository->recordPaymentTransaction($payment);
                $this->repository->openReconciliationCase('late_payment', $transactionId, (int) $locked['id'], (int) $locked['remittance_id'], [
                    'reason' => 'Payment arrived after the deposit left pending state',
                    'deposit_status' => (string) $locked['status'],
                    'payment_id' => (string) ($payment['id'] ?? ''),
                ]);
                $transaction->commit();

                return 'late_payment';
            }

            $remittanceStatus = $this->repository->lockRemittanceStatus((int) $locked['remittance_id']);
            if ($remittanceStatus !== 'awaiting_payment') {
                $transactionId = $this->repository->recordPaymentTransaction($payment);
                $this->repository->openReconciliationCase('remittance_state_mismatch', $transactionId, (int) $locked['id'], (int) $locked['remittance_id'], [
                    'reason' => 'Remittance is not awaiting payment',
                    'remittance_status' => $remittanceStatus,
                    'payment_id' => (string) ($payment['id'] ?? ''),
                ]);
                $transaction->commit();

                return 'remittance_state_mismatch';
            }

            $paidAmount = (string) ($payment['amount']['value'] ?? '');
            $paidCurrency = strtoupper((string) ($payment['amount']['currency'] ?? ''));
            $expectedAmount = (string) $locked['expected_amount'];
            $expectedCurrency = strtoupper((string) $locked['currency_code']);
            if ($paidAmount === '' || bccomp($paidAmount, $expectedAmount, 2) !== 0 || $paidCurrency !== $expectedCurrency) {
                $transactionId = $this->repository->recordPaymentTransaction($payment);
                $this->repository->openReconciliationCase('amount_mismatch', $transactionId, (int) $locked['id'], (int) $locked['remittance_id'], [
                    'reason' => 'Amount or currency does not match the deposit request',
                    'expected' => ['amount' => $expectedAmount, 'currency' => $expectedCurrency],
                    'received' => ['amount' => $paidAmount, 'currency' => $paidCurrency],
                    'payment_id' => (string) ($payment['id'] ?? ''),
                ]);
                $transaction->commit();

                return 'amount_mismatch';
            }

            $transactionId = $this->repository->recordPaymentTransaction($payment);
            $this->repository->confirmDeposit((int) $locked['id'], $transactionId);
            $this->repository->transitionRemittance(
                (int) $locked['remittance_id'],
                'awaiting_payment',
                'compliance_review',
                'YooKassa payment confirmed; pending compliance review'
            );
            $this->repository->postDepositLedger(
                (int) $locked['remittance_id'],
                $expectedCurrency,
                $expectedAmount,
                (string) ($payment['id'] ?? ''),
                $transactionId
            );
            (new AccountingRepository($this->db))->postFundsReceived((int) $locked['remittance_id'], $transaction);
            $transaction->commit();
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }

        $this->notifyDepositConfirmed((int) $deposit['remittance_id'], (string) $locked['public_id']);

        return 'confirmed';
    }

    /** @param array<string,mixed> $payment */
    private function cancelPayment(array $payment): string
    {
        $deposit = $this->findDeposit($payment);
        if ($deposit === null) {
            $transactionId = $this->repository->recordPaymentTransaction($payment);
            $this->repository->openReconciliationCase('orphan_payment', $transactionId, null, null, [
                'reason' => 'Canceled payment has no matching deposit request',
                'payment_id' => (string) ($payment['id'] ?? ''),
            ]);

            return 'orphan_payment';
        }

        $this->repository->failDeposit((int) $deposit['id']);

        return 'canceled';
    }

    /** @param array<string,mixed> $object */
    private function handleRefund(array $object, bool $alreadyVerified): string
    {
        $refund = $alreadyVerified ? $object : $this->gateway->getRefund((string) $object['id']);
        if (($refund['status'] ?? '') !== 'succeeded') {
            return 'refund_pending';
        }

        $paymentId = (string) ($refund['payment_id'] ?? '');
        if ($paymentId === '') {
            throw new DomainException('YooKassa refund without payment_id');
        }

        $deposit = $this->repository->findDepositByPaymentTransaction($paymentId);
        $transactionId = $this->repository->recordPaymentTransaction($refund, 'refund');
        if ($deposit === null) {
            $this->repository->openReconciliationCase('orphan_refund', $transactionId, null, null, [
                'reason' => 'Refund has no matching confirmed deposit',
                'refund_id' => (string) ($refund['id'] ?? ''),
                'payment_id' => $paymentId,
            ]);

            return 'orphan_refund';
        }

        $amount = trim((string) ($refund['amount']['value'] ?? ''));
        $currency = strtoupper(trim((string) ($refund['amount']['currency'] ?? '')));

        $transaction = $this->db->beginTransaction();
        try {
            $locked = $this->repository->lockDeposit((int) $deposit['id']);
            if ($locked === null) {
                throw new DomainException('Deposit request disappeared during refund processing');
            }
            if ($locked['status'] !== 'confirmed') {
                $this->repository->openReconciliationCase('refund_not_applicable', $transactionId, (int) $locked['id'], (int) $locked['remittance_id'], [
                    'reason' => 'Refund received for a deposit that is not confirmed',
                    'deposit_status' => (string) $locked['status'],
                    'refund_id' => (string) ($refund['id'] ?? ''),
                    'payment_id' => $paymentId,
                    'amount' => $amount,
                    'currency' => $currency,
                ]);
                $transaction->commit();

                return 'refund_not_applicable';
            }

            $expectedAmount = (string) $locked['expected_amount'];
            $expectedCurrency = strtoupper((string) $locked['currency_code']);
            $validFormat = preg_match('/^\d{1,12}(\.\d{1,2})?$/', $amount) === 1;
            if (!$validFormat || $currency === '' || $currency !== $expectedCurrency
                || bccomp($amount, $expectedAmount, 2) !== 0
            ) {
                $this->repository->openReconciliationCase('refund_mismatch', $transactionId, (int) $locked['id'], (int) $locked['remittance_id'], [
                    'reason' => 'Refund amount or currency does not match the confirmed deposit',
                    'expected' => ['amount' => $expectedAmount, 'currency' => $expectedCurrency],
                    'received' => ['amount' => $amount, 'currency' => $currency],
                    'refund_id' => (string) ($refund['id'] ?? ''),
                    'payment_id' => $paymentId,
                ]);
                $transaction->commit();

                return 'refund_mismatch';
            }

            $this->repository->markDepositRefunded((int) $locked['id']);
            $this->repository->postRefundLedger(
                (int) $locked['remittance_id'],
                $expectedCurrency,
                $amount,
                (string) ($refund['id'] ?? ''),
                $transactionId
            );
            $this->repository->openReconciliationCase('refund_succeeded', $transactionId, (int) $locked['id'], (int) $locked['remittance_id'], [
                'reason' => 'Refund succeeded after the deposit was confirmed',
                'refund_id' => (string) ($refund['id'] ?? ''),
                'payment_id' => $paymentId,
                'amount' => $amount,
            ]);
            (new AccountingRepository($this->db))->reverseAll(
                (int) $locked['remittance_id'],
                $transaction,
                'Reembolso YooKassa'
            );
            $transaction->commit();
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }

        return 'refunded';
    }

    /**
     * @param array<string,mixed> $payment
     * @return array<string,mixed>|null
     */
    private function findDeposit(array $payment): ?array
    {
        $metadata = is_array($payment['metadata'] ?? null) ? $payment['metadata'] : [];
        $reference = (string) ($metadata['payment_reference'] ?? '');
        $publicId = (string) ($metadata['deposit_public_id'] ?? '');

        $deposit = $reference !== '' ? $this->repository->findDepositByReference($reference) : null;
        if ($deposit === null && $publicId !== '') {
            $deposit = $this->repository->findDepositByPublicId($publicId);
        }

        return $deposit;
    }

    private function notifyDepositConfirmed(int $remittanceId, string $depositPublicId): void
    {
        try {
            $target = $this->repository->findNotificationTarget($remittanceId);
            if ($target === null) {
                return;
            }
            (new NotificationService($this->db))->notifyUser(
                (int) $target['user_id'],
                'deposit.confirmed',
                'Pago confirmado',
                'Tu pago fue confirmado y la remesa pasó a revisión de cumplimiento.',
                [
                    'remittance_public_id' => (string) $target['remittance_public_id'],
                    'deposit_public_id' => $depositPublicId,
                    'status' => 'confirmed',
                    'remittance_status' => 'compliance_review',
                ]
            );
        } catch (\Throwable $exception) {
            Yii::warning('YooKassa deposit notification failed: ' . $exception->getMessage(), __METHOD__);
        }
    }

    private function toDbDate(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return null;
        }
    }
}
