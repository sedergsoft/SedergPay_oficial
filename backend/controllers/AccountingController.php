<?php

declare(strict_types=1);

namespace app\controllers;

use app\Domain\Accounting\DepositPolicy;
use app\Infrastructure\Accounting\AccountingRepository;
use app\Infrastructure\Auth\UserAuthenticator;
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
 * Ningún endpoint permite cambiar importes, tasas ni estados de remesas.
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
        $role = $auth->role();
        if (!in_array($role, ['admin', 'remittance_manager'], true)) {
            throw new ForbiddenHttpException('Este módulo solo está disponible para administradores y gestores de remesas');
        }

        return $auth;
    }
}
