<?php

declare(strict_types=1);

namespace app\controllers;

use app\Infrastructure\Auth\UserAuthenticator;
use app\Infrastructure\Configuration\PlatformSettings;
use app\Infrastructure\Identity\VerificationMailer;
use app\Infrastructure\Pricing\ExchangeRateService;
use app\Infrastructure\Security\AuditLog;
use DomainException;
use Yii;
use yii\filters\ContentNegotiator;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\UnprocessableEntityHttpException;
use yii\web\Response;

final class AdminController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return ['contentNegotiator' => [
            'class' => ContentNegotiator::class,
            'formats' => ['application/json' => Response::FORMAT_JSON],
        ]];
    }

    public function actionOperations(): array
    {
        (new UserAuthenticator(Yii::$app->db))->requireRole('admin');

        return Yii::$app->db->createCommand(
            'SELECT r.public_id, r.reference, r.direction,
                    r.send_amount, r.send_currency, r.receive_amount,
                    r.receive_currency, r.status, r.compliance_status,
                    r.created_at, r.updated_at, u.email AS customer_email,
                    CONCAT(COALESCE(p.first_name, \'\'), \' \', COALESCE(p.last_name, \'\')) AS customer_name,
                    b.payout_method_code,
                    po.public_id AS payout_public_id,
                    po.status AS payout_status,
                    po.delivery_confirmed_at AS payout_delivery_confirmed_at
             FROM {{%remittances}} r
             INNER JOIN {{%users}} u ON u.id = r.sender_user_id
             INNER JOIN {{%beneficiaries}} b ON b.id = r.beneficiary_id
             LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
             LEFT JOIN LATERAL (
                 SELECT public_id, status, delivery_confirmed_at
                 FROM {{%payout_orders}}
                 WHERE remittance_id = r.id
                 ORDER BY created_at DESC
                 LIMIT 1
             ) po ON TRUE
             ORDER BY r.created_at DESC
             LIMIT 200'
        )->queryAll();
    }

    public function actionUsers(): array
    {
        (new UserAuthenticator(Yii::$app->db))->requireRole('admin');

        return Yii::$app->db->createCommand(
            'SELECT u.public_id, u.email, u.phone_e164, u.role, u.status,
                    u.email_verified_at, u.created_at, u.last_login_at,
                    CONCAT(COALESCE(p.first_name, \'\'), \' \', COALESCE(p.last_name, \'\')) AS full_name,
                    COUNT(DISTINCT r.id) AS remittance_count
             FROM {{%users}} u
             LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
             LEFT JOIN {{%remittances}} r ON r.sender_user_id = u.id
             WHERE u.deleted_at IS NULL
             GROUP BY u.id, u.public_id, u.email, u.phone_e164, u.role, u.status,
                      u.email_verified_at, u.created_at, u.last_login_at, p.first_name, p.last_name
             ORDER BY u.created_at DESC LIMIT 500'
        )->queryAll();
    }

    public function actionRateHistory(): array
    {
        (new UserAuthenticator(Yii::$app->db))->requireRole('admin');
        $request = Yii::$app->request;
        $base = strtoupper(trim($request->get('base', 'RUB')));
        $quote = strtoupper(trim($request->get('quote', 'CUP')));
        if (!in_array($base, ['RUB', 'CUP'], true) || !in_array($quote, ['RUB', 'CUP'], true) || $base === $quote) {
            throw new BadRequestHttpException('Par de monedas no soportado.');
        }

        return ['rates' => Yii::$app->db->createCommand(
            'SELECT e.rate, e.source, e.valid_from, e.valid_until, e.created_at,
                    u.email AS created_by_email
             FROM {{%exchange_rates}} e
             LEFT JOIN {{%users}} u ON u.id = e.created_by_user_id
             WHERE e.base_currency = :base AND e.quote_currency = :quote
             ORDER BY e.valid_from DESC, e.id DESC LIMIT 500',
            [':base' => $base, ':quote' => $quote]
        )->queryAll()];
    }

    public function actionDashboard(): array
    {
        (new UserAuthenticator(Yii::$app->db))->requireRole('admin');

        $directions = Yii::$app->db->createCommand(
            'SELECT direction, send_currency AS currency, COUNT(*) AS operations,
                    COALESCE(SUM(send_amount), 0) AS sent_amount,
                    receive_currency, COALESCE(SUM(receive_amount), 0) AS received_amount
             FROM {{%remittances}}
             GROUP BY direction, send_currency, receive_currency
             ORDER BY direction'
        )->queryAll();
        $statuses = Yii::$app->db->createCommand(
            'SELECT status, COUNT(*) AS operations,
                    COALESCE(SUM(send_amount), 0) AS send_amount,
                    send_currency AS currency
             FROM {{%remittances}}
             GROUP BY status, send_currency
             ORDER BY status, send_currency'
        )->queryAll();

        return [
            'directions' => $directions,
            'statuses' => $statuses,
            'total_users' => (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%users}} WHERE deleted_at IS NULL'
            )->queryScalar(),
            'total_remittances' => (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%remittances}}'
            )->queryScalar(),
        ];
    }

    /**
     * Resumen global del portal para el módulo "Resumen" de los administradores.
     * A diferencia del listado del cliente, aquí se agregan los datos de todas
     * las entidades de la plataforma sin filtrar por usuario.
     */
    public function actionSummary(): array
    {
        (new UserAuthenticator(Yii::$app->db))->requireRole('admin');
        $db = Yii::$app->db;

        $totals = $db->createCommand(
            "SELECT
                (SELECT COUNT(*) FROM {{%users}} WHERE deleted_at IS NULL) AS total_users,
                (SELECT COUNT(*) FROM {{%users}} WHERE deleted_at IS NULL AND status = 'active') AS active_users,
                (SELECT COUNT(*) FROM {{%users}} WHERE deleted_at IS NULL AND role = 'customer') AS customer_users,
                (SELECT COUNT(*) FROM {{%users}} WHERE deleted_at IS NULL AND role = 'admin') AS admin_users,
                (SELECT COUNT(*) FROM {{%users}} WHERE deleted_at IS NULL AND role = 'remittance_manager') AS manager_users,
                (SELECT COUNT(*) FROM {{%beneficiaries}}) AS total_beneficiaries,
                (SELECT COUNT(*) FROM {{%remittance_quotes}}) AS total_quotes,
                (SELECT COUNT(*) FROM {{%remittances}}) AS total_remittances,
                (SELECT COUNT(*) FROM {{%remittances}} WHERE status = 'completed') AS completed_remittances,
                (SELECT COUNT(*) FROM {{%remittances}} WHERE status NOT IN ('completed', 'cancelled', 'rejected')) AS pending_remittances,
                (SELECT COUNT(*) FROM {{%deposit_requests}}) AS total_deposits,
                (SELECT COUNT(*) FROM {{%deposit_requests}} WHERE status = 'confirmed') AS confirmed_deposits,
                (SELECT COUNT(*) FROM {{%payout_orders}}) AS total_payouts,
                (SELECT COUNT(*) FROM {{%payout_orders}} WHERE status = 'paid') AS paid_payouts,
                (SELECT COUNT(*) FROM {{%kyc_cases}}) AS total_kyc_cases,
                (SELECT COUNT(*) FROM {{%kyc_cases}} WHERE status = 'pending_review') AS pending_kyc_cases,
                (SELECT COUNT(*) FROM {{%kyc_cases}} WHERE status = 'approved') AS approved_kyc_cases,
                (SELECT COUNT(*) FROM {{%kyc_documents}}) AS total_kyc_documents,
                (SELECT COUNT(*) FROM {{%compliance_checks}}) AS total_compliance_checks,
                (SELECT COUNT(*) FROM {{%notifications}}) AS total_notifications,
                (SELECT COUNT(*) FROM {{%notifications}} WHERE is_read = FALSE) AS unread_notifications,
                (SELECT COUNT(*) FROM {{%accounting_postings}}) AS total_accounting_postings,
                (SELECT COUNT(*) FROM {{%accounting_review_flags}}) AS total_review_flags,
                (SELECT COUNT(*) FROM {{%reconciliation_cases}}) AS total_reconciliation_cases,
                (SELECT COUNT(*) FROM {{%reconciliation_cases}} WHERE status = 'open') AS open_reconciliation_cases,
                (SELECT COUNT(*) FROM {{%audit_logs}}) AS total_audit_logs,
                (SELECT COUNT(*) FROM {{%funding_payment_methods}} WHERE is_active = TRUE) AS active_funding_methods,
                (SELECT COUNT(*) FROM {{%platform_funding_accounts}} WHERE status = 'active') AS active_funding_accounts,
                (SELECT COUNT(*) FROM {{%bank_connections}} WHERE status = 'active') AS active_bank_connections"
        )->queryOne() ?: [];
        $totals = array_map(static fn ($value): int => (int) $value, $totals);

        $usersByRole = $db->createCommand(
            'SELECT role, COUNT(*) AS total FROM {{%users}} WHERE deleted_at IS NULL GROUP BY role ORDER BY role'
        )->queryAll();

        $directions = $db->createCommand(
            'SELECT direction, send_currency AS currency, COUNT(*) AS operations,
                    COALESCE(SUM(send_amount), 0) AS sent_amount,
                    receive_currency, COALESCE(SUM(receive_amount), 0) AS received_amount
             FROM {{%remittances}}
             GROUP BY direction, send_currency, receive_currency
             ORDER BY direction'
        )->queryAll();
        $statuses = $db->createCommand(
            'SELECT status, COUNT(*) AS operations,
                    COALESCE(SUM(send_amount), 0) AS send_amount,
                    send_currency AS currency
             FROM {{%remittances}}
             GROUP BY status, send_currency
             ORDER BY status, send_currency'
        )->queryAll();

        $amounts = [];
        $amountColumns = [
            'sent' => ['send_currency', 'send_amount'],
            'received' => ['receive_currency', 'receive_amount'],
            'fees' => ['fee_currency', 'fee_amount'],
        ];
        foreach ($amountColumns as $key => [$currencyColumn, $amountColumn]) {
            $amounts[$key] = array_map(
                static fn (array $row): array => [
                    'currency' => $row['currency'],
                    'amount' => (string) $row['amount'],
                ],
                $db->createCommand(
                    "SELECT {$currencyColumn} AS currency, COALESCE(SUM({$amountColumn}), 0) AS amount
                     FROM {{%remittances}}
                     GROUP BY {$currencyColumn}
                     ORDER BY {$currencyColumn}"
                )->queryAll()
            );
        }

        $recentOperations = $db->createCommand(
            "SELECT r.public_id, r.reference, r.send_amount, r.send_currency,
                    r.receive_amount, r.receive_currency, r.status, r.created_at,
                    u.email AS customer_email,
                    CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, '')) AS customer_name
             FROM {{%remittances}} r
             INNER JOIN {{%users}} u ON u.id = r.sender_user_id
             LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
             ORDER BY r.created_at DESC
             LIMIT 5"
        )->queryAll();

        return [
            'scope' => 'platform',
            'totals' => $totals,
            'users_by_role' => array_map(
                static fn (array $row): array => ['role' => $row['role'], 'total' => (int) $row['total']],
                $usersByRole
            ),
            'amounts' => $amounts,
            'directions' => $directions,
            'statuses' => $statuses,
            'recent_operations' => $recentOperations,
        ];
    }

    public function actionSetExchangeRate(): array
    {
        $authenticator = new UserAuthenticator(Yii::$app->db);
        $userId = $authenticator->userId();
        $authenticator->requireRole('admin');
        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload) || !isset($payload['rate']) || !is_string($payload['rate'])) {
            throw new BadRequestHttpException('La tasa es requerida.');
        }
        $base = strtoupper(trim($payload['base'] ?? 'RUB'));
        $quote = strtoupper(trim($payload['quote'] ?? 'CUP'));
        if (!in_array($base, ['RUB', 'CUP'], true) || !in_array($quote, ['RUB', 'CUP'], true) || $base === $quote) {
            throw new BadRequestHttpException('Par de monedas no soportado.');
        }

        try {
            return (new ExchangeRateService(Yii::$app->db))->saveAdminOverride($payload['rate'], $userId, $base, $quote);
        } catch (DomainException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
        }
    }

    public function actionSetExchangeRateSource(): array
    {
        $authenticator = new UserAuthenticator(Yii::$app->db);
        $userId = $authenticator->userId();
        $authenticator->requireRole('admin');
        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload) || !is_string($payload['source'] ?? null)) {
            throw new BadRequestHttpException('La fuente de tasa es obligatoria.');
        }
        $base = strtoupper(trim($payload['base'] ?? 'RUB'));
        $quote = strtoupper(trim($payload['quote'] ?? 'CUP'));
        if (!in_array($base, ['RUB', 'CUP'], true) || !in_array($quote, ['RUB', 'CUP'], true) || $base === $quote) {
            throw new BadRequestHttpException('Par de monedas no soportado.');
        }
        $pairKey = "{$base}/{$quote}";
        try {
            $rate = (new ExchangeRateService(Yii::$app->db))->setActiveSource($payload['source'], $userId, $base, $quote);
            (new AuditLog(Yii::$app->db))->insert(
                action: 'exchange_rate.source.changed',
                entityType: 'exchange_rate',
                actorUserId: $userId,
                entityId: $pairKey,
                ipAddress: Yii::$app->request->userIP,
                userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
                afterData: ['source' => $payload['source'], 'rate' => $rate['rate']],
            );
            return $rate;
        } catch (DomainException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
        }
    }

    public function actionKycIndex(): array
    {
        (new UserAuthenticator(Yii::$app->db))->requireRole('admin');
        return ['cases' => Yii::$app->db->createCommand(
            'SELECT k.public_id, k.status, k.submitted_at, k.reviewed_at, k.review_reason,
                    u.public_id AS user_public_id, u.email,
                    p.first_name, p.last_name,
                    (SELECT COUNT(*) FROM {{%kyc_documents}} d WHERE d.kyc_case_id=k.id) AS document_count
             FROM {{%kyc_cases}} k
             INNER JOIN {{%users}} u ON u.id=k.user_id
             LEFT JOIN {{%user_profiles}} p ON p.user_id=u.id
             ORDER BY CASE k.status
                        WHEN \'pending_review\' THEN 0
                        WHEN \'draft\' THEN 1
                        WHEN \'rejected\' THEN 2
                        WHEN \'approved\' THEN 3
                        ELSE 4
                      END, k.updated_at DESC
             LIMIT 300'
        )->queryAll()];
    }

    public function actionKycReview(string $publicId): array
    {
        $auth = new UserAuthenticator(Yii::$app->db);
        $reviewerId = $auth->userId();
        $auth->requireRole('admin');
        if (!preg_match('/^[0-9a-f-]{36}$/i', $publicId)) {
            throw new BadRequestHttpException('Invalid KYC case identifier');
        }

        $payload = Yii::$app->request->bodyParams;
        $decision = $payload['decision'] ?? null;
        $reason = trim((string) ($payload['reason'] ?? ''));
        if (!in_array($decision, ['approved', 'rejected', 'more_information'], true)) {
            throw new BadRequestHttpException('Invalid KYC decision');
        }
        if ($decision !== 'approved' && ($reason === '' || mb_strlen($reason) > 1000)) {
            throw new BadRequestHttpException('A reason of at most 1000 characters is required for this decision');
        }

        $db = Yii::$app->db;
        $tx = $db->beginTransaction();
        try {
            $case = $db->createCommand(
                'SELECT id,user_id,status FROM {{%kyc_cases}} WHERE public_id=:id LIMIT 1 FOR UPDATE',
                [':id' => $publicId]
            )->queryOne();
            if ($case === false || $case['status'] !== 'pending_review') {
                throw new UnprocessableEntityHttpException('KYC case is not awaiting review');
            }

            if ($decision === 'approved') {
                $profile = $db->createCommand(
                    'SELECT date_of_birth,address_line,city,residence_country_id FROM {{%user_profiles}} WHERE user_id=:id LIMIT 1',
                    [':id' => $case['user_id']]
                )->queryOne();
                $types = $db->createCommand(
                    'SELECT DISTINCT document_type FROM {{%kyc_documents}} WHERE kyc_case_id=:id',
                    [':id' => $case['id']]
                )->queryColumn();
                if ($profile === false || empty($profile['date_of_birth']) || empty($profile['address_line'])
                    || empty($profile['city']) || empty($profile['residence_country_id'])
                    || !in_array('identity', $types, true) || !in_array('address', $types, true)) {
                    throw new UnprocessableEntityHttpException('KYC requirements are incomplete; approval is blocked');
                }
            }

            $status = $decision === 'more_information' ? 'requires_action' : $decision;
            $db->createCommand()->update('{{%kyc_cases}}', [
                'status' => $status,
                'reviewed_at' => gmdate('Y-m-d H:i:s'),
                'reviewed_by_user_id' => $reviewerId,
                'review_reason' => $reason !== '' ? $reason : null,
            ], ['id' => $case['id'], 'status' => 'pending_review'])->execute();

            (new AuditLog(Yii::$app->db))->insert(
                action: 'kyc.case.reviewed',
                entityType: 'kyc_case',
                actorUserId: $reviewerId,
                entityId: $publicId,
                ipAddress: Yii::$app->request->userIP,
                userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
                afterData: ['status' => $status, 'reason' => $reason],
            );
            $tx->commit();
        } catch (\Throwable $exception) {
            if ($tx->getIsActive()) {
                $tx->rollBack();
            }
            throw $exception;
        }

        // Aviso al cliente del cambio de estado (aprobado / denegado / mas datos).
        $this->notifyKycStatusChange((int) $case['user_id'], $status, $reason);
        $this->notifyUserKycReviewed((int) $case['user_id'], $status, $reason, $publicId);

        return ['public_id' => $publicId, 'status' => $status, 'review_reason' => $reason];
    }

    /**
     * Avisa por correo al cliente del cambio de estado de su expediente KYC.
     * Un fallo del correo no debe romper la revision ya confirmada.
     */
    private function notifyKycStatusChange(int $userId, string $status, string $reason): void
    {
        try {
            $user = Yii::$app->db->createCommand(
                'SELECT u.email, p.first_name FROM {{%users}} u
                 LEFT JOIN {{%user_profiles}} p ON p.user_id=u.id
                 WHERE u.id=:id LIMIT 1',
                [':id' => $userId]
            )->queryOne();
            if ($user === false || empty($user['email'])) {
                return;
            }
            (new VerificationMailer())->sendKycStatusChange(
                (string) $user['email'],
                (string) ($user['first_name'] ?: 'usuario'),
                $status,
                $reason
            );
        } catch (\Throwable $exception) {
            Yii::warning('KYC status notification failed: ' . $exception->getMessage(), __METHOD__);
        }
    }

    private function notifyUserKycReviewed(int $userId, string $status, string $reason, string $casePublicId): void
    {
        $titles = [
            'approved' => 'Verificación KYC aprobada',
            'rejected' => 'Verificación KYC rechazada',
            'requires_action' => 'Acción requerida en tu verificación KYC',
        ];
        $bodies = [
            'approved' => 'Tu verificación de identidad fue aprobada. Ya puedes operar sin las restricciones del límite diario para usuarios no verificados.',
            'rejected' => 'Tu verificación de identidad fue rechazada.',
            'requires_action' => 'Tu verificación de identidad requiere información o documentos adicionales.',
        ];
        $title = $titles[$status] ?? 'Actualización de verificación KYC';
        $body = $bodies[$status] ?? 'El estado de tu verificación de identidad ha cambiado.';
        $reason = trim($reason);
        if ($reason !== '' && $status !== 'approved') {
            $body .= ' Motivo: ' . $reason;
        }
        (new \app\Infrastructure\Notification\NotificationService(Yii::$app->db))->notifyUser(
            $userId,
            'kyc.status_changed',
            $title,
            $body,
            ['status' => $status, 'reason' => $reason !== '' ? $reason : null, 'kyc_case_public_id' => $casePublicId]
        );
    }

    public function actionKycDocuments(string $publicId): array
    {
        (new UserAuthenticator(Yii::$app->db))->requireRole('admin');
        if (!preg_match('/^[0-9a-f-]{36}$/i', $publicId)) {
            throw new BadRequestHttpException('Invalid KYC case identifier');
        }
        $case = Yii::$app->db->createCommand(
            'SELECT id FROM {{%kyc_cases}} WHERE public_id=:id LIMIT 1',
            [':id' => $publicId]
        )->queryOne();
        if ($case === false) {
            throw new BadRequestHttpException('KYC case not found');
        }
        return ['documents' => Yii::$app->db->createCommand(
            'SELECT public_id,document_type,original_name,mime_type,file_size,created_at
             FROM {{%kyc_documents}} WHERE kyc_case_id=:id ORDER BY created_at',
            [':id' => $case['id']]
        )->queryAll()];
    }

    /** Descargar un documento KYC específico (archivo descifrado). */
    public function actionKycDownload(string $publicId): array
    {
        $auth = new UserAuthenticator(Yii::$app->db);
        $reviewerId = $auth->userId();
        $auth->requireRole('admin');
        if (!preg_match('/^[0-9a-f-]{36}$/i', $publicId)) {
            throw new BadRequestHttpException('Invalid KYC document identifier');
        }

        $doc = Yii::$app->db->createCommand(
            'SELECT d.id,d.storage_key,d.original_name,d.mime_type,d.file_size,d.sha256,k.public_id AS case_public_id
             FROM {{%kyc_documents}} d
             INNER JOIN {{%kyc_cases}} k ON k.id=d.kyc_case_id
             WHERE d.public_id=:id LIMIT 1',
            [':id' => $publicId]
        )->queryOne();
        if ($doc === false) {
            throw new BadRequestHttpException('KYC document not found');
        }

        $root = realpath((string) getenv('SEDERG_PRIVATE_STORAGE_PATH'));
        $path = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $doc['storage_key']);
        if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new BadRequestHttpException('KYC file is unavailable');
        }

        $key = (string) getenv('SEDERG_PII_KEY');
        if (strlen($key) < 32) {
            throw new \yii\web\ServerErrorHttpException('KYC encryption key is not configured');
        }
        $encrypted = file_get_contents($path);
        $content = $encrypted === false ? false : Yii::$app->security->decryptByKey($encrypted, $key);
        if ($content === false || strlen($content) !== (int) $doc['file_size'] || !hash_equals((string) $doc['sha256'], hash('sha256', $content))) {
            throw new \yii\web\ServerErrorHttpException('KYC document integrity or decryption check failed');
        }

        (new AuditLog(Yii::$app->db))->insert(
            action: 'kyc.document.downloaded',
            entityType: 'kyc_document',
            actorUserId: $reviewerId,
            entityId: $publicId,
            ipAddress: Yii::$app->request->userIP,
            userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
            afterData: ['case_public_id' => $doc['case_public_id']],
        );

        Yii::$app->response->headers->set('X-Content-Type-Options', 'nosniff');
        Yii::$app->response->headers->set('Cache-Control', 'no-store, private');
        return Yii::$app->response->sendContentAsFile(
            $content,
            basename((string) $doc['original_name']),
            ['mimeType' => $doc['mime_type'], 'inline' => false]
        );
    }

    public function actionUserToggle(string $publicId): array
    {
        $auth = new UserAuthenticator(Yii::$app->db);
        $actorId = $auth->userId();
        $auth->requireRole('admin');
        if (!preg_match('/^[0-9a-f-]{36}$/i', $publicId)) {
            throw new BadRequestHttpException('Invalid user identifier');
        }

        $user = Yii::$app->db->createCommand(
            'SELECT public_id, email, role, status FROM {{%users}} WHERE public_id=:id LIMIT 1',
            [':id' => $publicId]
        )->queryOne();
        if ($user === false) {
            throw new NotFoundHttpException('User not found');
        }
        if (($user['role'] ?? '') === 'admin') {
            throw new ForbiddenHttpException('Cannot change the status of an administrator account');
        }

        $before = (string) ($user['status'] ?? 'active');
        $newStatus = $before === 'active' ? 'suspended' : 'active';
        Yii::$app->db->createCommand()
            ->update('{{%users}}', [
                'status' => $newStatus,
                'auth_version' => new \yii\db\Expression('COALESCE(auth_version, 1) + 1'),
            ], ['public_id' => $publicId])
            ->execute();
        (new AuditLog(Yii::$app->db))->insert(
            action: 'admin.user.status_changed',
            entityType: 'user',
            actorUserId: $actorId,
            entityId: $publicId,
            ipAddress: Yii::$app->request->userIP,
            userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
            beforeData: ['status' => $before],
            afterData: ['status' => $newStatus],
        );

        return ['public_id' => $publicId, 'status' => $newStatus];
    }

    /**
     * Cambia el rol de un usuario. Solo administradores. El rol
     * `remittance_manager` habilita el módulo de contabilidad en modo auditor.
     */
    public function actionUserRole(string $publicId): array
    {
        $auth = new UserAuthenticator(Yii::$app->db);
        $actorId = $auth->userId();
        $auth->requireRole('admin');
        if (!preg_match('/^[0-9a-f-]{36}$/i', $publicId)) {
            throw new BadRequestHttpException('Invalid user identifier');
        }
        $payload = Yii::$app->request->bodyParams;
        $role = is_array($payload) ? trim((string) ($payload['role'] ?? '')) : '';
        if (!in_array($role, ['customer', 'admin', 'remittance_manager'], true)) {
            throw new UnprocessableEntityHttpException('Role must be customer, admin or remittance_manager');
        }

        $user = Yii::$app->db->createCommand(
            'SELECT id, public_id, role FROM {{%users}} WHERE public_id=:id AND deleted_at IS NULL LIMIT 1',
            [':id' => $publicId]
        )->queryOne();
        if ($user === false) {
            throw new NotFoundHttpException('User not found');
        }
        if ((int) $user['id'] === $actorId && $role !== 'admin') {
            throw new ForbiddenHttpException('No puedes cambiar tu propio rol de administrador');
        }

        $before = (string) $user['role'];
        Yii::$app->db->createCommand()
            ->update('{{%users}}', [
                'role' => $role,
                'auth_version' => new \yii\db\Expression('COALESCE(auth_version, 1) + 1'),
            ], ['public_id' => $publicId])
            ->execute();
        (new AuditLog(Yii::$app->db))->insert(
            action: 'admin.user.role_changed',
            entityType: 'user',
            actorUserId: $actorId,
            entityId: $publicId,
            ipAddress: Yii::$app->request->userIP,
            userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
            beforeData: ['role' => $before],
            afterData: ['role' => $role],
        );

        return ['public_id' => $publicId, 'role' => $role];
    }

    public function actionKycDocument(string $publicId)
    {
        $auth = new UserAuthenticator(Yii::$app->db);
        $reviewerId = $auth->userId();
        $auth->requireRole('admin');
        if (!preg_match('/^[0-9a-f-]{36}$/i', $publicId)) {
            throw new BadRequestHttpException('Invalid KYC document identifier');
        }

        $doc = Yii::$app->db->createCommand(
            'SELECT d.id,d.storage_key,d.original_name,d.mime_type,d.file_size,d.sha256,k.public_id AS case_public_id
             FROM {{%kyc_documents}} d
             INNER JOIN {{%kyc_cases}} k ON k.id=d.kyc_case_id
             WHERE d.public_id=:id LIMIT 1',
            [':id' => $publicId]
        )->queryOne();
        if ($doc === false) {
            throw new BadRequestHttpException('KYC document not found');
        }

        $root = realpath((string) getenv('SEDERG_PRIVATE_STORAGE_PATH'));
        $path = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $doc['storage_key']);
        if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new BadRequestHttpException('KYC file is unavailable');
        }

        $key = (string) getenv('SEDERG_PII_KEY');
        if (strlen($key) < 32) {
            throw new \yii\web\ServerErrorHttpException('KYC encryption key is not configured');
        }
        $encrypted = file_get_contents($path);
        $content = $encrypted === false ? false : Yii::$app->security->decryptByKey($encrypted, $key);
        if ($content === false || strlen($content) !== (int) $doc['file_size'] || !hash_equals((string) $doc['sha256'], hash('sha256', $content))) {
            throw new \yii\web\ServerErrorHttpException('KYC document integrity or decryption check failed');
        }

        (new AuditLog(Yii::$app->db))->insert(
            action: 'kyc.document.downloaded',
            entityType: 'kyc_document',
            actorUserId: $reviewerId,
            entityId: $publicId,
            ipAddress: Yii::$app->request->userIP,
            userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
            afterData: ['case_public_id' => $doc['case_public_id']],
        );

        Yii::$app->response->headers->set('X-Content-Type-Options', 'nosniff');
        Yii::$app->response->headers->set('Cache-Control', 'no-store, private');
        return Yii::$app->response->sendContentAsFile(
            $content,
            basename((string) $doc['original_name']),
            ['mimeType' => $doc['mime_type'], 'inline' => false]
        );
    }

        public function actionSettings(): array
    {
        (new UserAuthenticator(Yii::$app->db))->requireRole('admin');

        return ['settings' => PlatformSettings::all(Yii::$app->db)];
    }

    public function actionUpdateSettings(): array
    {
        $authenticator = new UserAuthenticator(Yii::$app->db);
        $userId = $authenticator->userId();
        $authenticator->requireRole('admin');
        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload) || !is_array($payload['settings'] ?? null)) {
            throw new BadRequestHttpException('Settings object is required');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $result = PlatformSettings::save(Yii::$app->db, $userId, $payload['settings']);
            (new AuditLog(Yii::$app->db))->insert(
                action: 'platform.settings.updated',
                entityType: 'platform_settings',
                actorUserId: $userId,
                entityId: 'platform',
                ipAddress: Yii::$app->request->userIP,
                userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
                beforeData: $result['before'],
                afterData: $result['after'],
            );
            $transaction->commit();
        } catch (DomainException $exception) {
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

        return ['settings' => $result['settings']];
    }
}
