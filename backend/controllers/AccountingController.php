<?php

declare(strict_types=1);

namespace app\controllers;

use app\Domain\Accounting\DepositPolicy;
use app\Domain\Remittance\RemittanceStateMachine;
use app\Infrastructure\Accounting\AccountingRepository;
use app\Infrastructure\Auth\UserAuthenticator;
use app\Infrastructure\Notification\NotificationService;
use app\Infrastructure\Security\AuditLog;
use DomainException;
use Yii;
use yii\filters\ContentNegotiator;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\UnprocessableEntityHttpException;

/**
 * API de solo lectura contable + auditoría activa.
 *
 * Acceso: administradores y gestores de remesas (remittance_manager).
 * Solo el reporte de recepción TransferMóvil puede avanzar una remesa a revisión.
 */
final class AccountingController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return ['contentNegotiator' => [
            'class' => ContentNegotiator::class,
            'formats' => ['application/json' => Response::FORMAT_JSON],
        ]];
    }

    public function actionOverview(): array
    {
        $this->requireAccountingAccess();

        return (new AccountingRepository(Yii::$app->db))->overview();
    }

    /**
     * Deposita dinero desde fuera de la plataforma en una cuenta de la empresa.
     * El asiento aumenta el saldo de la cuenta elegida y se registra en el ledger.
     */
    public function actionDeposit(): array
    {
        $auth = $this->requireAccountingAccess();
        $payload = $this->body();
        $accountCode = trim((string) ($payload['account_code'] ?? ''));
        $amount = trim((string) ($payload['amount'] ?? ''));
        $description = trim((string) ($payload['description'] ?? ''));
        if (!in_array($accountCode, DepositPolicy::DEPOSITABLE_ACCOUNTS, true)) {
            throw new UnprocessableEntityHttpException('La cuenta seleccionada no admite depósitos');
        }
        if (mb_strlen($description) > 255) {
            throw new UnprocessableEntityHttpException('La descripción no puede superar 255 caracteres');
        }

        try {
            return (new AccountingRepository(Yii::$app->db))->deposit(
                $accountCode,
                $amount,
                $description,
                $auth->userId()
            );
        } catch (DomainException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage());
        }
    }

    public function actionMovements(): array
    {
        $this->requireAccountingAccess();
        $query = Yii::$app->request->queryParams;
        $limit = isset($query['limit']) ? (int) $query['limit'] : 50;
        $offset = isset($query['offset']) ? (int) $query['offset'] : 0;

        return ['items' => (new AccountingRepository(Yii::$app->db))->movements(
            $limit,
            $offset,
            trim((string) ($query['event_type'] ?? '')),
            trim((string) ($query['remittance'] ?? '')),
            trim((string) ($query['from'] ?? '')),
            trim((string) ($query['to'] ?? ''))
        )];
    }

    public function actionAudit(): array
    {
        $this->requireAccountingAccess();

        return ['items' => (new AccountingRepository(Yii::$app->db))->auditQueue()];
    }

    public function actionAddNote(): array
    {
        $auth = $this->requireAccountingAccess();
        $payload = $this->body();
        $remittanceId = $this->remittanceId($payload);
        $note = trim((string) ($payload['note'] ?? ''));
        if ($note === '' || mb_strlen($note) > 1000) {
            throw new UnprocessableEntityHttpException('A note between 1 and 1000 characters is required');
        }
        $noteId = (new AccountingRepository(Yii::$app->db))->addNote($remittanceId, $auth->userId(), $note);

        return ['id' => $noteId, 'note' => $note];
    }

    public function actionFlag(): array
    {
        $auth = $this->requireAccountingAccess();
        $payload = $this->body();
        $remittanceId = $this->remittanceId($payload);
        $reason = trim((string) ($payload['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw new UnprocessableEntityHttpException('A reason between 1 and 255 characters is required');
        }
        (new AccountingRepository(Yii::$app->db))->setReviewFlag($remittanceId, $auth->userId(), $reason);

        return ['ok' => true];
    }

    public function actionUnflag(): array
    {
        $auth = $this->requireAccountingAccess();
        $payload = $this->body();
        $remittanceId = $this->remittanceId($payload);
        (new AccountingRepository(Yii::$app->db))->clearReviewFlag($remittanceId, $auth->userId());

        return ['ok' => true];
    }

    /**
     * Transferencias pendientes de Cuba → Rusia que el gestor debe revisar.
     *
     * @return array<string,mixed>
     */
    public function actionTransfers(): array
    {
        $this->requireAccountingAccess();

        $items = Yii::$app->db->createCommand(
            'SELECT d.public_id, d.payment_reference, d.expected_amount, d.currency_code,
                    d.status, d.created_at, d.expires_at, d.account_snapshot->>\'qr_type\' AS qr_type,
                    d.sender_transfer_reference, d.sender_reported_amount, d.sender_reported_transfer_date, d.sender_reported_at,
                    d.transfer_reference, d.reported_amount, d.reported_transfer_date, d.reported_at,
                    r.public_id AS remittance_public_id, r.reference AS remittance_reference,
                    r.status AS remittance_status, u.email AS sender_email
             FROM {{%deposit_requests}} d
             INNER JOIN {{%remittances}} r ON r.id = d.remittance_id
             LEFT JOIN {{%users}} u ON u.id = r.sender_user_id
             WHERE r.direction = :direction AND d.funding_method_code = :method
             ORDER BY CASE WHEN d.status = \'sender_reported\' THEN 0 WHEN d.status = \'pending\' THEN 1 ELSE 2 END, d.created_at DESC
             LIMIT 100',
            [':direction' => 'cu_to_ru', ':method' => 'cu_bank_transfer']
        )->queryAll();

        return ['items' => $items];
    }

    /**
     * El gestor/admin confirma la recepción de la transferencia TransferMóvil.
     * Debe comparar los datos ingresados contra el reporte del remitente; solo si
     * coinciden (monto, número y fecha) se marca como recibida y la remesa avanza.
     *
     * @return array<string,mixed>
     */
    public function actionReportTransferReceived(string $publicId): array
    {
        $auth = $this->requireAccountingAccess();
        $payload = $this->body();
        $transferNumber = trim((string) ($payload['transfer_number'] ?? ''));
        $amount = trim((string) ($payload['amount'] ?? ''));
        $transferDate = trim((string) ($payload['transfer_date'] ?? ''));

        if ($transferNumber === '' || mb_strlen($transferNumber) > 120) {
            throw new UnprocessableEntityHttpException('El número de transferencia debe tener entre 1 y 120 caracteres');
        }
        if (preg_match('/^\d{1,12}(\.\d{1,2})?$/', $amount) !== 1 || (float) $amount <= 0) {
            throw new UnprocessableEntityHttpException('El importe informado debe ser un número positivo con hasta 2 decimales');
        }
        try {
            $date = new \DateTimeImmutable($transferDate);
        } catch (\Throwable $exception) {
            throw new UnprocessableEntityHttpException('La fecha de la transferencia no es válida', 0, $exception);
        }
        if ($date->format('Y-m-d') !== $transferDate || $date > new \DateTimeImmutable('+1 day')) {
            throw new UnprocessableEntityHttpException('La fecha de la transferencia debe ser válida y no estar en el futuro');
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $row = $db->createCommand(
                'SELECT d.id, d.status, d.payment_reference, d.expected_amount, d.currency_code,
                        d.transfer_reference, d.reported_amount, d.reported_transfer_date,
                        d.sender_transfer_reference, d.sender_reported_amount, d.sender_reported_transfer_date,
                        d.remittance_id, r.public_id AS remittance_public_id,
                        r.status AS remittance_status, r.sender_user_id
                 FROM {{%deposit_requests}} d
                 INNER JOIN {{%remittances}} r ON r.id = d.remittance_id
                 WHERE d.public_id = :id AND r.direction = :direction
                   AND d.funding_method_code = :method
                 FOR UPDATE OF d, r',
                [':id' => $publicId, ':direction' => 'cu_to_ru', ':method' => 'cu_bank_transfer']
            )->queryOne();
            if ($row === false) {
                throw new NotFoundHttpException('Transferencia Cuba → Rusia no encontrada');
            }
            $result = [
                'deposit_public_id' => $publicId,
                'remittance_public_id' => $row['remittance_public_id'],
                'payment_reference' => $row['payment_reference'],
                'status' => 'received',
                'transfer_number' => $row['transfer_reference'] ?? $transferNumber,
                'amount' => $row['reported_amount'] ?? $amount,
                'transfer_date' => $row['reported_transfer_date'] ?? $transferDate,
            ];
            if ($row['status'] === 'received') {
                $transaction->commit();
                $result['already_received'] = true;
                return $result;
            }
            if ($row['status'] !== 'sender_reported') {
                throw new UnprocessableEntityHttpException('La transferencia debe ser reportada primero por el remitente antes de la confirmación del gestor');
            }

            $expectedAmount = bcadd((string) $row['expected_amount'], '0.00', 2);
            $reportedAmount = bcadd($amount, '0.00', 2);
            if (bccomp($reportedAmount, $expectedAmount, 2) !== 0) {
                throw new UnprocessableEntityHttpException(sprintf(
                    'El importe informado (%s %s) debe coincidir con el importe esperado (%s %s)',
                    $reportedAmount,
                    $row['currency_code'],
                    $expectedAmount,
                    $row['currency_code']
                ));
            }

            $senderAmount = bcadd((string) ($row['sender_reported_amount'] ?? '0'), '0.00', 2);
            $senderTransferNumber = trim((string) ($row['sender_transfer_reference'] ?? ''));
            $senderTransferDate = trim((string) ($row['sender_reported_transfer_date'] ?? ''));
            $matches = $senderTransferNumber !== ''
                && hash_equals($senderTransferNumber, $transferNumber)
                && bccomp($senderAmount, $reportedAmount, 2) === 0
                && $senderTransferDate === $transferDate;
            if (!$matches) {
                throw new UnprocessableEntityHttpException('Los datos ingresados no coinciden con el reporte del remitente. Verifica número, importe y fecha antes de confirmar.');
            }

            try {
                (new RemittanceStateMachine())->assertCanTransition((string) $row['remittance_status'], 'compliance_review');
            } catch (\DomainException $exception) {
                throw new UnprocessableEntityHttpException('La remesa no puede pasar a revisión desde su estado actual', 0, $exception);
            }

            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $db->createCommand()->update('{{%deposit_requests}}', [
                'status' => 'received',
                'transfer_reference' => $transferNumber,
                'reported_amount' => $amount,
                'reported_transfer_date' => $transferDate,
                'reported_by_user_id' => $auth->userId(),
                'reported_at' => $now,
                'confirmed_at' => $now,
            ], ['id' => $row['id']])->execute();
            $db->createCommand()->update('{{%remittances}}', [
                'status' => 'compliance_review',
            ], ['id' => $row['remittance_id']])->execute();
            $db->createCommand()->insert('{{%remittance_state_events}}', [
                'remittance_id' => $row['remittance_id'],
                'from_status' => $row['remittance_status'],
                'to_status' => 'compliance_review',
                'actor_user_id' => $auth->userId(),
                'reason' => 'Transferencia TransferMóvil confirmada por gestor; datos coinciden con reporte del remitente',
            ])->execute();
            (new AuditLog($db))->insert(
                action: 'accounting.transfer_received',
                entityType: 'deposit',
                actorUserId: $auth->userId(),
                entityId: $publicId,
                ipAddress: Yii::$app->request->userIP,
                userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
                afterData: $result,
            );
            (new AccountingRepository($db))->postFundsReceived((int) $row['remittance_id'], $transaction);
            $transaction->commit();
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }

        $result['already_received'] = false;
        try {
            (new NotificationService($db))->notifyUser(
                (int) $row['sender_user_id'],
                'deposit.transfer_received',
                'Transferencia recibida',
                sprintf(
                    'Recibimos y confirmamos tu transferencia TransferMóvil por %s %s. Número de operación: %s. Fecha: %s. Los datos coinciden con tu reporte.',
                    $amount,
                    $row['currency_code'],
                    $transferNumber,
                    $transferDate
                ),
                [
                    'remittance_public_id' => $row['remittance_public_id'],
                    'deposit_public_id' => $publicId,
                    'payment_reference' => $row['payment_reference'],
                    'transfer_number' => $transferNumber,
                    'amount' => $amount,
                    'currency_code' => $row['currency_code'],
                    'transfer_date' => $transferDate,
                    'status' => 'received',
                ]
            );
        } catch (\Throwable $exception) {
            Yii::warning('Transfer received notification failed: ' . $exception->getMessage(), __METHOD__);
        }

        return $result;
    }

    /**
     * Cola de remesas pendientes de revisión de cumplimiento.
     *
     * @return array<string,mixed>
     */
    public function actionComplianceQueue(): array
    {
        $this->requireAccountingAccess();

        return ['items' => (new \app\Infrastructure\Compliance\ComplianceRepository(Yii::$app->db))->listComplianceQueue()];
    }

    public function actionPendingDeliveries(): array
    {
        $this->requireAccountingAccess();

        return ['items' => (new \app\Infrastructure\Compliance\ComplianceRepository(Yii::$app->db))->listPendingDeliveries()];
    }

    /**
     * Revisión de cumplimiento por admin/gestor de remesas.
     *
     * @return array<string,mixed>
     */
    public function actionComplianceReview(string $publicId): array
    {
        $auth = $this->requireAccountingAccess();
        $request = Yii::$app->request;
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{16,100}$/', $key)) {
            throw new BadRequestHttpException('A valid Idempotency-Key is required');
        }
        $payload = $request->bodyParams;
        if (!is_array($payload)
            || !isset($payload['decision'], $payload['reason'])
            || !is_string($payload['decision'])
            || !is_string($payload['reason'])) {
            throw new UnprocessableEntityHttpException('Decision and reason are required');
        }
        if (!in_array($payload['decision'], ['approved', 'rejected'], true)) {
            throw new UnprocessableEntityHttpException('Decision must be approved or rejected');
        }
        $reason = trim($payload['reason']);
        if (mb_strlen($reason) > 500) {
            throw new UnprocessableEntityHttpException('Reason must be at most 500 characters');
        }
        if ($payload['decision'] === 'rejected' && $reason === '') {
            throw new UnprocessableEntityHttpException('A reason is required when rejecting a remittance');
        }
        if ($payload['decision'] === 'approved' && $reason === '') {
            $reason = 'Aprobada en revisión de cumplimiento';
        }

        $repository = new \app\Infrastructure\Compliance\ComplianceRepository(Yii::$app->db);
        $remittance = $repository->findRemittanceByPublicId($publicId);
        if ($remittance === null) {
            throw new NotFoundHttpException('Remittance not found');
        }

        $scope = "compliance:review:accounting:user:{$auth->userId()}";
        $requestHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $existing = $repository->findIdempotency($scope, $key);
        if ($existing !== null) {
            if (!hash_equals($existing['request_hash'], $requestHash)) {
                throw new \yii\web\ConflictHttpException('Idempotency-Key was already used with another request');
            }
            $response = json_decode($existing['response_body'], true, 512, JSON_THROW_ON_ERROR);
            return is_string($response)
                ? json_decode($response, true, 512, JSON_THROW_ON_ERROR)
                : $response;
        }
        if ($remittance['status'] !== 'compliance_review') {
            throw new UnprocessableEntityHttpException('Remittance is not awaiting compliance review');
        }

        $response = [
            'remittance_public_id' => $publicId,
            'decision' => $payload['decision'],
            'status' => $payload['decision'] === 'approved' ? 'approved' : 'rejected',
            'compliance_status' => $payload['decision'],
        ];
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $repository->saveDecision($remittance, $auth->userId(), $payload['decision'], $reason, $transaction);
            $repository->saveIdempotency($scope, $key, $requestHash, $response, $transaction);
            $transaction->commit();
        } catch (\DomainException $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }

        try {
            $senderUserId = (int) ($remittance['sender_user_id'] ?? 0);
            if ($senderUserId > 0) {
                (new NotificationService(Yii::$app->db))->notifyUser(
                    $senderUserId,
                    'remittance.compliance.' . $payload['decision'],
                    $payload['decision'] === 'approved' ? 'Remesa aprobada en cumplimiento' : 'Remesa rechazada en cumplimiento',
                    $payload['decision'] === 'approved'
                        ? 'Tu remesa fue aprobada en revisión de cumplimiento y continúa su proceso.'
                        : 'Tu remesa fue rechazada en revisión de cumplimiento. Motivo: ' . $reason,
                    ['remittance_public_id' => $publicId, 'decision' => $payload['decision'], 'status' => $response['status']]
                );
            }
        } catch (\Throwable $exception) {
            Yii::warning('Compliance review notification failed: ' . $exception->getMessage(), __METHOD__);
        }

        return $response;
    }

    /**
     * Cola de remesas bloqueadas por falta de liquidez en el país de destino.
     *
     * @return array<string,mixed>
     */
    public function actionLiquidityQueue(): array
    {
        $this->requireAccountingAccess();

        return ['items' => (new \app\Infrastructure\Remittance\LiquidityRepository(Yii::$app->db))->listQueue()];
    }

    /**
     * Decisión de administración sobre una remesa bloqueada por liquidez.
     *
     * @return array<string,mixed>
     */
    public function actionLiquidityReview(string $publicId): array
    {
        $auth = $this->requireAccountingAccess();
        $request = Yii::$app->request;
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{16,100}$/', $key)) {
            throw new BadRequestHttpException('A valid Idempotency-Key is required');
        }
        $payload = $request->bodyParams;
        if (!is_array($payload)
            || !isset($payload['decision'], $payload['reason'])
            || !is_string($payload['decision'])
            || !is_string($payload['reason'])) {
            throw new UnprocessableEntityHttpException('Decision and reason are required');
        }
        if (!in_array($payload['decision'], ['approved', 'rejected'], true)) {
            throw new UnprocessableEntityHttpException('Decision must be approved or rejected');
        }
        $reason = trim($payload['reason']);
        if (mb_strlen($reason) > 500) {
            throw new UnprocessableEntityHttpException('Reason must be at most 500 characters');
        }
        if ($payload['decision'] === 'rejected' && $reason === '') {
            throw new UnprocessableEntityHttpException('A reason is required when rejecting a remittance');
        }
        if ($payload['decision'] === 'approved' && $reason === '') {
            $reason = 'Aprobada por administración tras revisión de liquidez';
        }

        $repository = new \app\Infrastructure\Remittance\LiquidityRepository(Yii::$app->db);
        $remittance = $repository->findRemittanceByPublicId($publicId);
        if ($remittance === null) {
            throw new NotFoundHttpException('Remittance not found');
        }

        $scope = "liquidity:review:accounting:user:{$auth->userId()}";
        $requestHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $existing = $repository->findIdempotency($scope, $key);
        if ($existing !== null) {
            if (!hash_equals($existing['request_hash'], $requestHash)) {
                throw new \yii\web\ConflictHttpException('Idempotency-Key was already used with another request');
            }
            $response = json_decode($existing['response_body'], true, 512, JSON_THROW_ON_ERROR);

            return is_string($response)
                ? json_decode($response, true, 512, JSON_THROW_ON_ERROR)
                : $response;
        }

        if ($remittance['status'] !== 'liquidity_review') {
            throw new UnprocessableEntityHttpException('Remittance is not awaiting a liquidity decision');
        }

        $response = [
            'remittance_public_id' => $publicId,
            'decision' => $payload['decision'],
            'status' => $payload['decision'] === 'approved' ? 'awaiting_payment' : 'rejected',
        ];
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $response['status'] = $repository->saveDecision(
                $remittance,
                $auth->userId(),
                $payload['decision'],
                $reason,
                $transaction
            );
            $repository->saveIdempotency($scope, $key, $requestHash, $response, $transaction);
            $transaction->commit();
        } catch (\DomainException $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }

        try {
            $senderUserId = (int) ($remittance['sender_user_id'] ?? 0);
            if ($senderUserId > 0) {
                $approved = $payload['decision'] === 'approved';
                (new NotificationService(Yii::$app->db))->notifyUser(
                    $senderUserId,
                    'remittance.liquidity.' . $payload['decision'],
                    $approved ? 'Remesa aprobada por liquidez' : 'Remesa rechazada por liquidez',
                    $approved
                        ? 'Tu remesa fue aprobada tras la revisión de liquidez y ya puedes continuar con el pago.'
                        : 'Tu remesa fue rechazada tras la revisión de liquidez. Motivo: ' . $reason,
                    ['remittance_public_id' => $publicId, 'decision' => $payload['decision'], 'status' => $response['status']]
                );
            }
        } catch (\Throwable $exception) {
            Yii::warning('Liquidity review notification failed: ' . $exception->getMessage(), __METHOD__);
        }

        return $response;
    }

    /** @return array<string,mixed> */
    private function body(): array
    {
        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload)) {
            throw new BadRequestHttpException('JSON object is required');
        }

        return $payload;
    }

    /** @param array<string,mixed> $payload */
    private function remittanceId(array $payload): int
    {
        $publicId = trim((string) ($payload['remittance_public_id'] ?? ''));
        if (preg_match('/^[0-9a-fA-F-]{36}$/', $publicId) !== 1) {
            throw new BadRequestHttpException('A valid remittance_public_id is required');
        }
        $id = (new AccountingRepository(Yii::$app->db))->findRemittanceId($publicId);
        if ($id === null) {
            throw new NotFoundHttpException('Remittance not found');
        }

        return $id;
    }

    private function requireAccountingAccess(): UserAuthenticator
    {
        $auth = new UserAuthenticator(Yii::$app->db);
        $auth->requireAnyRole(
            ['admin', 'remittance_manager'],
            'Este módulo solo está disponible para administradores y gestores de remesas'
        );

        return $auth;
    }
}
