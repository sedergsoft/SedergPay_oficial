<?php

declare(strict_types=1);

namespace app\controllers;

use app\Domain\Accounting\TransfermovilQr;
use app\Domain\Remittance\RemittanceStateMachine;
use app\Infrastructure\Accounting\AccountingRepository;
use app\Infrastructure\Auth\UserAuthenticator;
use app\Infrastructure\Payment\FundingPaymentProviderFactory;
use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use app\Infrastructure\Payment\YooKassa\YooKassaProductionGate;
use app\Infrastructure\Remittance\RemittanceExpiryService;
use app\Infrastructure\Security\AuditLog;
use DomainException;
use Yii;
use yii\filters\ContentNegotiator;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\Controller;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\HttpException;
use yii\web\TooManyRequestsHttpException;
use yii\web\UnprocessableEntityHttpException;
use yii\db\Connection;
use yii\db\IntegrityException;
use yii\db\JsonExpression;

final class FundingController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return ['contentNegotiator' => [
            'class' => ContentNegotiator::class,
            'formats' => ['application/json' => Response::FORMAT_JSON],
        ]];
    }

    private function throttle(string $action, int $limit, int $windowSeconds, ?int $userId = null): void
    {
        \app\Infrastructure\Security\RateLimiter::enforce($action, $limit, $windowSeconds, $userId);
    }

    public function actionMethods(string $countryCode, ?string $direction = null): array
    {
        $this->authenticatedUserId();
        $country = strtoupper($countryCode);
        if (!in_array($country, ['RU', 'CU'], true)) {
            throw new BadRequestHttpException('Unsupported funding country');
        }
        // TransferMóvil/ETECSA pertenece exclusivamente al corredor Cuba → Rusia.
        $hideCubaTransfer = $country === 'CU' && $direction === 'ru_to_cu';
        // El catálogo debe seguir el mismo entorno que usará la creación del
        // pago: YooKassa según YOOKASSA_ENVIRONMENT y el resto en sandbox. Si
        // aquí se fijara "sandbox" siempre, en producción se listarían métodos
        // cuya cuenta activa pertenece a otro entorno y el depósito fallaría.
        $yookassaEnvironment = YooKassaConfig::environmentFromEnv();
        $rows = Yii::$app->db->createCommand(
            'SELECT m.code,m.name,m.method_type,m.provider_code,m.supports_dynamic_qr,m.requires_reference,m.configuration
             FROM {{%funding_payment_methods}} m
             INNER JOIN {{%countries}} c ON c.id=m.country_id
             WHERE c.iso2=:country AND m.is_active = TRUE
               AND EXISTS (
                 SELECT 1 FROM {{%funding_account_methods}} fam
                 INNER JOIN {{%platform_funding_accounts}} a ON a.id=fam.funding_account_id
                 WHERE fam.payment_method_code=m.code AND a.status=:active
                   AND a.environment=CASE WHEN m.provider_code = \'yookassa\' THEN :yookassa_environment ELSE \'sandbox\' END
                   AND a.account_holder_name=:holder AND a.currency_code=m.currency_code AND a.country_id=m.country_id
                   AND (a.valid_from IS NULL OR a.valid_from<=CURRENT_TIMESTAMP)
                   AND (a.valid_until IS NULL OR a.valid_until>CURRENT_TIMESTAMP)
               )' . ($hideCubaTransfer ? " AND m.code <> 'cu_bank_transfer'" : '') . '
             ORDER BY m.name',
            [':country' => $country, ':active' => 'active', ':yookassa_environment' => $yookassaEnvironment, ':holder' => 'SEDERG_PAY']
        )->queryAll();
        // Un método YooKassa sin production_enabled=true se rechazaría al crear
        // el pago; ocultarlo evita que el usuario elija algo que va a fallar.
        // Lo mismo aplica si faltan credenciales o no hay conexión activa: antes
        // se listaba el método y el 503 aparecía después de elegirlo.
        $yookassaError = null;
        $hasYooKassa = false;
        foreach ($rows as $row) {
            if ((string) ($row['provider_code'] ?? '') === 'yookassa') {
                $hasYooKassa = true;
                break;
            }
        }
        if ($hasYooKassa) {
            try {
                $yookassaConfig = YooKassaConfig::fromEnv();
                $connectionId = Yii::$app->db->createCommand(
                    "SELECT id FROM {{%bank_connections}}
                     WHERE bank_code = 'yookassa' AND environment = :environment AND status = 'active'
                     ORDER BY id DESC LIMIT 1",
                    [':environment' => $yookassaConfig->environment]
                )->queryScalar();
                if ($connectionId === false) {
                    $yookassaError = 'no hay conexión YooKassa activa para el entorno ' . $yookassaConfig->environment;
                }
            } catch (DomainException $exception) {
                $yookassaError = $exception->getMessage();
            }
            if ($yookassaError !== null) {
                Yii::warning('Se ocultan los métodos YooKassa del catálogo: ' . $yookassaError, __METHOD__);
            }
        }
        $methods = [];
        foreach ($rows as $row) {
            if ((string) ($row['provider_code'] ?? '') === 'yookassa') {
                if ($yookassaError !== null) {
                    continue;
                }
                try {
                    YooKassaProductionGate::assertMethodAllowed($yookassaEnvironment, $row['configuration'] ?? null);
                } catch (DomainException $exception) {
                    Yii::warning('Se oculta el método YooKassa ' . $row['code'] . ': ' . $exception->getMessage(), __METHOD__);
                    continue;
                }
            }
            unset($row['configuration']);
            $methods[] = $row;
        }

        return ['methods' => $methods, 'environment' => $yookassaEnvironment];
    }

    public function actionAdminMethods(): array
    {
        $this->requireAdmin();
        $rows = Yii::$app->db->createCommand(
            'SELECT m.code,m.name,m.method_type,m.provider_code,m.supports_dynamic_qr,m.requires_reference,m.is_active,
                    c.iso2 AS country_code,m.currency_code,m.configuration
             FROM {{%funding_payment_methods}} m
             INNER JOIN {{%countries}} c ON c.id=m.country_id ORDER BY c.iso2,m.name'
        )->queryAll();
        foreach ($rows as &$row) {
            if (array_key_exists('configuration', $row)) {
                $cfg = $row['configuration'];
                if (is_string($cfg) && $cfg !== '') {
                    $decoded = json_decode($cfg, true);
                    if (is_string($decoded)) {
                        $decoded2 = json_decode($decoded, true);
                        $decoded = is_array($decoded2) ? $decoded2 : $decoded;
                    }
                    $row['configuration'] = is_array($decoded) ? $decoded : $cfg;
                } elseif ($cfg === null) {
                    $row['configuration'] = null;
                }
            }
        }
        unset($row);
        return ['methods' => $rows];
    }

    public function actionAdminUpdateMethod(string $code): array
    {
        $userId = $this->requireAdmin();
        $payload = Yii::$app->request->bodyParams;
        if (!array_key_exists('is_active', $payload) || !is_bool($payload['is_active'])) {
            throw new BadRequestHttpException('is_active must be a boolean');
        }
        $db = Yii::$app->db;
        $method = $db->createCommand(
            'SELECT code,is_active,configuration FROM {{%funding_payment_methods}} WHERE code=:code',
            [':code' => $code]
        )->queryOne();
        if (!$method) {
            throw new NotFoundHttpException('Funding method not found');
        }

        // Solo YooKassa puede operar en producción en esta fase; el resto de
        // métodos sigue anclado a sandbox.
        $isYooKassa = str_starts_with($code, 'ru_yookassa_');
        $environment = $isYooKassa
            ? YooKassaConfig::environmentFromEnv()
            : 'sandbox';
        if (array_key_exists('configuration', $payload) && is_array($payload['configuration'])) {
            foreach (['cup_account_number', 'confirmation_phone'] as $legacyKey) {
                if (array_key_exists($legacyKey, $payload['configuration'])) {
                    throw new UnprocessableEntityHttpException(
                        $legacyKey . ' must be configured on the active CUP receiving account, not on the payment method'
                    );
                }
            }
        }
        $configuration = array_replace(
            YooKassaProductionGate::decode($method['configuration'] ?? null),
            array_key_exists('configuration', $payload) && is_array($payload['configuration'])
                ? $payload['configuration']
                : []
        );
        unset($configuration['cup_account_number'], $configuration['confirmation_phone']);

        if ($code === 'cu_bank_transfer' && array_key_exists('qr_format', $configuration)) {
            $qrFormat = strtolower(trim((string) $configuration['qr_format']));
            if (!in_array($qrFormat, TransfermovilQr::FORMATS, true)) {
                throw new UnprocessableEntityHttpException('qr_format no es válido para Transfermóvil');
            }
            $configuration['qr_format'] = $qrFormat;
        }
        if ($code === 'cu_bank_transfer' && array_key_exists('show_open_app_button', $configuration)) {
            $showOpenAppButton = filter_var($configuration['show_open_app_button'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($showOpenAppButton === null) {
                throw new UnprocessableEntityHttpException('show_open_app_button debe ser booleano');
            }
            $configuration['show_open_app_button'] = $showOpenAppButton;
        }

        if ($payload['is_active']) {
            try {
                YooKassaProductionGate::assertMethodAllowed($environment, $configuration);
            } catch (\DomainException $exception) {
                throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
            }
            $accounts = (int) $db->createCommand(
                'SELECT COUNT(*) FROM {{%funding_account_methods}} fam
                 INNER JOIN {{%platform_funding_accounts}} a ON a.id=fam.funding_account_id
                 INNER JOIN {{%funding_payment_methods}} m ON m.code=fam.payment_method_code
                 WHERE fam.payment_method_code=:code AND a.status=:status AND a.environment=:env
                   AND a.account_holder_name=:holder AND a.currency_code=m.currency_code AND a.country_id=m.country_id',
                [':code' => $code, ':status' => 'active', ':env' => $environment, ':holder' => 'SEDERG_PAY']
            )->queryScalar();
            if ($accounts < 1) {
                throw new UnprocessableEntityHttpException(
                    'Configure at least one active SEDERG_PAY ' . $environment . ' account for this method first'
                );
            }
        }

        $updateColumns = ['is_active' => $payload['is_active']];
        if (array_key_exists('configuration', $payload) && is_array($payload['configuration'])) {
            $updateColumns['configuration'] = json_encode($configuration, JSON_THROW_ON_ERROR);
        }
        $db->createCommand()->update('{{%funding_payment_methods}}', $updateColumns, ['code' => $code])->execute();
        $this->audit($userId, 'funding_method.updated', 'funding_method', $code, [
            'is_active' => $payload['is_active'],
            'environment' => $environment,
            'configuration' => $configuration,
        ]);
        $response = ['code' => $code, 'is_active' => $payload['is_active'], 'environment' => $environment];
        if (array_key_exists('configuration', $payload) && is_array($payload['configuration'])) {
            $response['configuration'] = $configuration;
        }
        return $response;
    }

    public function actionAdminAccounts(): array
    {
        $this->requireAdmin();
        return ['accounts' => Yii::$app->db->createCommand(
            "SELECT a.public_id,a.country_id,c.iso2 AS country_code,a.currency_code,a.bank_code,a.bank_name,
                    a.account_holder_name,a.legal_entity_name,a.account_type,a.account_mask,a.routing_mask,
                    a.confirmation_phone,a.tm_provider_number,a.environment,a.status,a.valid_from,a.valid_until,a.notes,a.created_at,a.updated_at,
                    STRING_AGG(fam.payment_method_code, ',' ORDER BY fam.payment_method_code) AS methods
             FROM {{%platform_funding_accounts}} a
             INNER JOIN {{%countries}} c ON c.id=a.country_id
             LEFT JOIN {{%funding_account_methods}} fam ON fam.funding_account_id=a.id
             GROUP BY a.id, c.iso2 ORDER BY a.created_at DESC"
        )->queryAll()];
    }

    public function actionAdminCreateAccount(): array
    {
        $userId = $this->requireAdmin();
        $p = Yii::$app->request->bodyParams;
        foreach (['country_code','currency_code','bank_code','bank_name','account_identifier','methods'] as $field) {
            if (!isset($p[$field])) throw new BadRequestHttpException("{$field} is required");
        }
        $countryCode = strtoupper((string) $p['country_code']);
        $currency = strtoupper((string) $p['currency_code']);
        $environment = (string) ($p['environment'] ?? 'sandbox');
        if (!in_array($countryCode, ['RU','CU'], true) || !in_array($environment, ['sandbox'], true)) {
            throw new UnprocessableEntityHttpException('Only RU/CU sandbox accounts can be configured in this phase');
        }
        if ($currency !== ($countryCode === 'RU' ? 'RUB' : 'CUP')) {
            throw new UnprocessableEntityHttpException('Currency does not match the selected country');
        }
        $holder = strtoupper(trim((string) ($p['account_holder_name'] ?? 'SEDERG_PAY')));
        if ($holder !== 'SEDERG_PAY') {
            throw new UnprocessableEntityHttpException('Receiving accounts must be registered under SEDERG_PAY');
        }
        if (!is_array($p['methods']) || count($p['methods']) < 1) {
            throw new BadRequestHttpException('Select at least one compatible funding method');
        }
        $identifier = $this->normalizeAccountIdentifier($p['account_identifier'], $currency);
        $confirmationPhone = $this->normalizeConfirmationPhone($p['confirmation_phone'] ?? null);
        $tmProviderNumber = $this->normalizeTmProviderNumber($p['tm_provider_number'] ?? null);
        $this->assertAccountEncryptionKey();
        $db = Yii::$app->db;
        $countryId = $db->createCommand('SELECT id FROM {{%countries}} WHERE iso2=:code AND is_active = TRUE', [':code' => $countryCode])->queryScalar();
        if (!$countryId) throw new UnprocessableEntityHttpException('Country is not configured');
        $methodCodes = $this->validatedFundingMethods($db, $countryCode, $currency, $p['methods']);
        $publicId = $this->uuid();
        $mask = $this->accountMask($identifier);
        $encrypted = $this->encryptAccountValue($identifier);
        $routingIdentifier = preg_replace('/\\s+/', '', (string) ($p['routing_identifier'] ?? ''));
        $routingCiphertext = null;
        $routingMask = null;
        if ($routingIdentifier !== '') {
            if (strlen($routingIdentifier) > 160) {
                throw new UnprocessableEntityHttpException('Invalid bank routing identifier');
            }
            $routingCiphertext = $this->encryptAccountValue($routingIdentifier);
            $routingMask = '••••' . substr(preg_replace('/\\D/', '', $routingIdentifier) ?: $routingIdentifier, -4);
        }
        $tx = $db->beginTransaction();
        try {
            $db->createCommand()->insert('{{%platform_funding_accounts}}', [
                'public_id' => $publicId, 'country_id' => (int) $countryId, 'currency_code' => $currency,
                'bank_code' => trim((string) $p['bank_code']), 'bank_name' => trim((string) $p['bank_name']),
                'account_holder_name' => 'SEDERG_PAY', 'legal_entity_name' => trim((string) ($p['legal_entity_name'] ?? '')) ?: null,
                'account_type' => (string) ($p['account_type'] ?? 'bank_account'),
                'account_identifier_ciphertext' => $encrypted, 'account_mask' => $mask,
                'routing_identifier_ciphertext' => $routingCiphertext, 'routing_mask' => $routingMask,
                'confirmation_phone' => $confirmationPhone,
                'tm_provider_number' => $tmProviderNumber,
                'environment' => 'sandbox', 'status' => 'active', 'notes' => trim((string) ($p['notes'] ?? '')) ?: null,
                'created_by_user_id' => $userId, 'updated_by_user_id' => $userId,
            ])->execute();
            $id = (int) $db->createCommand("SELECT currval(pg_get_serial_sequence('platform_funding_accounts', 'id'))")->queryScalar();
            foreach ($methodCodes as $method) {
                $db->createCommand()->insert('{{%funding_account_methods}}', ['funding_account_id' => $id, 'payment_method_code' => $method])->execute();
            }
            $this->audit($userId, 'funding_account.created', 'funding_account', $publicId, ['country' => $countryCode, 'currency' => $currency, 'bank' => $p['bank_code'], 'mask' => $mask]);
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) $tx->rollBack();
            throw $e;
        }
        Yii::$app->response->statusCode = 201;
        return [
            'public_id' => $publicId, 'account_mask' => $mask, 'routing_mask' => $routingMask,
            'confirmation_phone' => $confirmationPhone, 'tm_provider_number' => $tmProviderNumber, 'account_holder_name' => 'SEDERG_PAY',
            'methods' => implode(',', $methodCodes), 'status' => 'active', 'environment' => 'sandbox',
        ];
    }

    public function actionAdminUpdateAccount(string $publicId): array
    {
        $userId = $this->requireAdmin();
        $p = Yii::$app->request->bodyParams;
        if (!is_array($p)) {
            throw new BadRequestHttpException('JSON object is required');
        }
        $db = Yii::$app->db;
        $account = $db->createCommand(
            'SELECT a.*, c.iso2 AS country_code
             FROM {{%platform_funding_accounts}} a
             INNER JOIN {{%countries}} c ON c.id=a.country_id
             WHERE a.public_id=:id FOR UPDATE',
            [':id' => $publicId]
        )->queryOne();
        if (!$account) throw new NotFoundHttpException('Funding account not found');

        $updates = [];
        $changes = [];
        if (array_key_exists('status', $p)) {
            $status = (string) $p['status'];
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new BadRequestHttpException('status must be active or inactive');
            }
            if ($status === 'active' && $account['account_holder_name'] !== 'SEDERG_PAY') {
                throw new UnprocessableEntityHttpException('Account holder is not SEDERG_PAY');
            }
            $updates['status'] = $status;
            $changes['status'] = $status;
        }
        foreach (['bank_code' => 50, 'bank_name' => 120, 'account_type' => 30] as $field => $maxLength) {
            if (!array_key_exists($field, $p)) continue;
            $value = trim((string) $p[$field]);
            if ($value === '' || mb_strlen($value) > $maxLength) {
                throw new UnprocessableEntityHttpException('Invalid value for ' . $field);
            }
            $updates[$field] = $value;
            $changes[$field] = $value;
        }
        foreach (['legal_entity_name' => 200, 'notes' => 2000] as $field => $maxLength) {
            if (!array_key_exists($field, $p)) continue;
            $value = trim((string) $p[$field]);
            if (mb_strlen($value) > $maxLength) {
                throw new UnprocessableEntityHttpException('Invalid value for ' . $field);
            }
            $updates[$field] = $value !== '' ? $value : null;
            $changes[$field] = $updates[$field];
        }
        if (array_key_exists('account_identifier', $p)) {
            $identifier = $this->normalizeAccountIdentifier($p['account_identifier'], (string) $account['currency_code']);
            $updates['account_identifier_ciphertext'] = $this->encryptAccountValue($identifier);
            $updates['account_mask'] = $this->accountMask($identifier);
            $changes['account_mask'] = $updates['account_mask'];
        }
        if (array_key_exists('routing_identifier', $p)) {
            $routing = preg_replace('/\s+/', '', (string) $p['routing_identifier']) ?? '';
            if (strlen($routing) > 160) {
                throw new UnprocessableEntityHttpException('Invalid bank routing identifier');
            }
            if ($routing === '') {
                $updates['routing_identifier_ciphertext'] = null;
                $updates['routing_mask'] = null;
            } else {
                $updates['routing_identifier_ciphertext'] = $this->encryptAccountValue($routing);
                $updates['routing_mask'] = $this->accountMask($routing);
            }
            $changes['routing_mask'] = $updates['routing_mask'];
        }
        if (array_key_exists('confirmation_phone', $p)) {
            $updates['confirmation_phone'] = $this->normalizeConfirmationPhone($p['confirmation_phone']);
            $changes['confirmation_phone'] = $updates['confirmation_phone'];
        }
        if (array_key_exists('tm_provider_number', $p)) {
            $updates['tm_provider_number'] = $this->normalizeTmProviderNumber($p['tm_provider_number']);
            $changes['tm_provider_number'] = $updates['tm_provider_number'];
        }
        $methodCodes = null;
        if (array_key_exists('methods', $p)) {
            $methodCodes = $this->validatedFundingMethods(
                $db,
                (string) $account['country_code'],
                (string) $account['currency_code'],
                $p['methods']
            );
            $changes['methods'] = implode(',', $methodCodes);
        }

        $tx = $db->beginTransaction();
        try {
            if ($updates !== []) {
                $updates['updated_by_user_id'] = $userId;
                $db->createCommand()->update('{{%platform_funding_accounts}}', $updates, ['id' => $account['id']])->execute();
            }
            if ($methodCodes !== null) {
                $db->createCommand()->delete('{{%funding_account_methods}}', ['funding_account_id' => $account['id']])->execute();
                foreach ($methodCodes as $methodCode) {
                    $db->createCommand()->insert('{{%funding_account_methods}}', [
                        'funding_account_id' => $account['id'], 'payment_method_code' => $methodCode,
                    ])->execute();
                }
            }
            $this->audit($userId, 'funding_account.updated', 'funding_account', $publicId, $changes);
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) $tx->rollBack();
            throw $e;
        }

        $currentMethods = $methodCodes ?? $db->createCommand(
            'SELECT STRING_AGG(payment_method_code, \',\' ORDER BY payment_method_code)
             FROM {{%funding_account_methods}} WHERE funding_account_id=:id',
            [':id' => $account['id']]
        )->queryScalar();

        return [
            'public_id' => $publicId,
            'status' => $updates['status'] ?? $account['status'],
            'account_mask' => $updates['account_mask'] ?? $account['account_mask'],
            'routing_mask' => $updates['routing_mask'] ?? $account['routing_mask'],
            'confirmation_phone' => $updates['confirmation_phone'] ?? $account['confirmation_phone'],
            'tm_provider_number' => $updates['tm_provider_number'] ?? $account['tm_provider_number'],
            'methods' => $currentMethods === false ? null : $currentMethods,
        ];
    }

    /** Lista conexiones de pasarela para permitir la activación controlada de producción. */
    public function actionAdminConnections(): array
    {
        $this->requireAdmin();
        $rows = Yii::$app->db->createCommand(
            'SELECT id,bank_code,connection_name,environment,status,account_mask,account_currency,configuration
             FROM {{%bank_connections}} ORDER BY bank_code,environment'
        )->queryAll();
        foreach ($rows as &$row) {
            $row['configuration'] = YooKassaProductionGate::decode($row['configuration'] ?? null);
        }
        unset($row);

        return ['connections' => $rows];
    }

    /**
     * Activa o desactiva una conexión. YooKassa producción solo puede activarse
     * si la configuración lleva production_enabled=true y el proceso va a
     * operar con YOOKASSA_ENVIRONMENT=production.
     */
    public function actionAdminUpdateConnection(int $id): array
    {
        $userId = $this->requireAdmin();
        $p = Yii::$app->request->bodyParams;
        $status = $p['status'] ?? null;
        if (!in_array($status, ['active','inactive'], true)) {
            throw new BadRequestHttpException('status must be active or inactive');
        }
        $db = Yii::$app->db;
        $connection = $db->createCommand(
            'SELECT id,bank_code,environment,status,configuration FROM {{%bank_connections}} WHERE id=:id',
            [':id' => $id]
        )->queryOne();
        if (!$connection) {
            throw new NotFoundHttpException('Bank connection not found');
        }

        $configuration = YooKassaProductionGate::decode($connection['configuration'] ?? null);
        $hasConfiguration = array_key_exists('configuration', $p) && is_array($p['configuration']);
        if ($hasConfiguration) {
            $configuration = array_replace($configuration, $p['configuration']);
        }

        if ($connection['bank_code'] === 'yookassa' && $connection['environment'] === 'production' && $status === 'active') {
            try {
                YooKassaProductionGate::assertMethodAllowed('production', $configuration);
            } catch (\DomainException $exception) {
                throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
            }
            $requestedEnvironment = YooKassaConfig::environmentFromEnv();
            if ($requestedEnvironment !== 'production') {
                throw new UnprocessableEntityHttpException(
                    'YOOKASSA_ENVIRONMENT must be production before activating the production connection'
                );
            }
        }

        $update = ['status' => $status, 'updated_at' => date('Y-m-d H:i:s')];
        if ($hasConfiguration) {
            $update['configuration'] = json_encode($configuration, JSON_THROW_ON_ERROR);
        }
        $db->createCommand()->update('{{%bank_connections}}', $update, ['id' => $id])->execute();
        $this->audit($userId, 'bank_connection.status_changed', 'bank_connection', (string) $id, [
            'bank_code' => $connection['bank_code'],
            'environment' => $connection['environment'],
            'status' => $status,
        ]);

        return ['id' => $id, 'status' => $status, 'environment' => $connection['environment']];
    }

    /**
     * Responde 405 en lugar de 404 cuando se abre la URL de depósito con un
     * método distinto de POST (por ejemplo, al navegar a ella en el navegador).
     */
    public function actionDepositMethodNotAllowed(): array
    {
        throw new MethodNotAllowedHttpException(
            'Este endpoint solo admite POST con JSON {"method_code":"..."} y la cabecera Idempotency-Key.'
        );
    }

    public function actionCreateDeposit(string $publicId): array
    {
        $userId = $this->authenticatedUserId();
        $this->throttle('deposit-create', 30, 600, $userId);
        $p = Yii::$app->request->bodyParams;
        $methodCode = (string) ($p['method_code'] ?? '');
        if ($methodCode === '') throw new BadRequestHttpException('method_code is required');
        $key = trim((string) Yii::$app->request->headers->get('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{16,100}$/', $key)) throw new BadRequestHttpException('A valid Idempotency-Key is required');
        $db = Yii::$app->db;
        $remittance = $db->createCommand(
            'SELECT r.id,r.reference,r.direction,r.total_debit_amount,r.send_currency,r.status,r.created_at
             FROM {{%remittances}} r WHERE r.public_id=:public_id AND r.sender_user_id=:user_id LIMIT 1',
            [':public_id' => $publicId, ':user_id' => $userId]
        )->queryOne();
        if (!$remittance) throw new NotFoundHttpException('Remittance not found');
        if ($methodCode === 'cu_bank_transfer' && $remittance['direction'] !== 'cu_to_ru') {
            throw new UnprocessableEntityHttpException('TransferMóvil/ETECSA solo está disponible para Cuba → Rusia');
        }
        if ($remittance['status'] !== 'awaiting_payment') throw new UnprocessableEntityHttpException('Remittance is not awaiting payment');
        $expiry = new RemittanceExpiryService($db);
        if ($expiry->isOverdue((string) $remittance['created_at'])) {
            $expiry->cancelIfOverdue((int) $remittance['id']);
            throw new UnprocessableEntityHttpException(sprintf(
                'La remesa fue cancelada automáticamente porque no se recibió el depósito dentro de las %d horas de la ventana de pago.',
                $expiry->windowHours()
            ));
        }
        $scope = "funding:deposit:user:{$userId}";
        $hash = hash('sha256', $publicId . '|' . $methodCode);
        // Se busca la clave sin filtrar por vigencia: si la clave existe pero
        // expiró, se reutiliza la fila (update) en lugar de insertar, porque la
        // restricción única (scope, idempotency_key) sigue vigente y el INSERT
        // provocaría un error 500 de integridad.
        $existing = $db->createCommand(
            'SELECT request_hash,response_body,
                    CASE WHEN expires_at IS NULL OR expires_at>CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS is_live
             FROM {{%idempotency_keys}} WHERE scope=:scope AND idempotency_key=:key LIMIT 1',
            [':scope' => $scope, ':key' => $key]
        )->queryOne();
        if ($existing && (int) $existing['is_live'] === 1) {
            if (!hash_equals($existing['request_hash'], $hash)) throw new ConflictHttpException('Idempotency-Key was already used with another request');
            return json_decode($existing['response_body'], true, 512, JSON_THROW_ON_ERROR);
        }
        // Una remesa solo admite una orden de pago: si ya se generó una (aunque
        // haya expirado), no se permite emitir otra para la misma transferencia.
        $existingDeposit = $db->createCommand(
            'SELECT public_id,payment_reference,status FROM {{%deposit_requests}}
             WHERE remittance_id=:id ORDER BY created_at ASC LIMIT 1',
            [':id' => $remittance['id']]
        )->queryOne();
        if ($existingDeposit) {
            throw new ConflictHttpException(
                'Ya se generó una orden de pago para esta remesa (referencia '
                . $existingDeposit['payment_reference']
                . '). No es posible generar una nueva; si no se recibe el depósito dentro de la ventana de pago, la remesa se cancelará automáticamente.'
            );
        }
        // Los métodos YooKassa siguen el entorno del proceso; el resto de métodos
        // permanece en sandbox hasta que exista contrato bancario.
        $accountEnvironment = str_starts_with($methodCode, 'ru_yookassa_')
            ? YooKassaConfig::environmentFromEnv()
            : 'sandbox';
        $account = $db->createCommand(
            'SELECT a.id,a.public_id,a.bank_code,a.bank_name,a.account_holder_name,a.account_mask,a.routing_mask,a.currency_code,a.environment,
                    a.account_identifier_ciphertext,a.confirmation_phone,a.tm_provider_number,c.iso2 AS country_code,
                    m.code,m.name,m.method_type,m.supports_dynamic_qr,m.provider_code,m.configuration
             FROM {{%funding_payment_methods}} m
             INNER JOIN {{%funding_account_methods}} fam ON fam.payment_method_code=m.code
             INNER JOIN {{%platform_funding_accounts}} a ON a.id=fam.funding_account_id
             INNER JOIN {{%countries}} c ON c.id=a.country_id
             WHERE m.code=:method AND m.is_active = TRUE AND a.status=:status AND a.environment=:env
               AND a.account_holder_name=:holder AND a.currency_code=:currency
               AND (a.valid_from IS NULL OR a.valid_from<=CURRENT_TIMESTAMP)
               AND (a.valid_until IS NULL OR a.valid_until>CURRENT_TIMESTAMP)
             ORDER BY a.updated_at DESC LIMIT 1',
            [':method' => $methodCode, ':status' => 'active', ':env' => $accountEnvironment, ':holder' => 'SEDERG_PAY', ':currency' => $remittance['send_currency']]
        )->queryOne();
        if (!$account) throw new UnprocessableEntityHttpException('No active SEDERG_PAY account is configured for this payment method and currency');
        $providerCode = (string) ($account['provider_code'] ?? '');
        $environment = (string) $account['environment'];
        if ($providerCode === 'yookassa') {
            try {
                YooKassaProductionGate::assertMethodAllowed($environment, $account['configuration'] ?? null);
            } catch (\DomainException $exception) {
                throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
            }
            // Distinguir un fallo de configuración del servidor (faltan
            // credenciales/URL) de un rechazo real de la pasarela. Sin esto el
            // usuario veía un 422 como si YooKassa hubiera rechazado su pago.
            try {
                YooKassaConfig::fromEnv();
            } catch (\DomainException $exception) {
                $problems = YooKassaConfig::configurationProblems();
                Yii::error(
                    'YooKassa deposit requested but the gateway is not configured: '
                    . ($problems === [] ? $exception->getMessage() : implode('; ', $problems)),
                    __METHOD__
                );
                throw new HttpException(
                    503,
                    'La pasarela YooKassa no está configurada en el servidor. Contacta al administrador.',
                    0,
                    $exception
                );
            }
            $connectionId = $db->createCommand(
                "SELECT id FROM {{%bank_connections}}
                 WHERE bank_code = 'yookassa' AND environment = :environment AND status = 'active'
                 ORDER BY id DESC LIMIT 1",
                [':environment' => $environment]
            )->queryScalar();
            if ($connectionId === false) {
                Yii::error('YooKassa bank connection is not active for environment ' . $environment, __METHOD__);
                throw new HttpException(503, 'YooKassa is not configured for this environment');
            }
        } else {
            $connectionId = $db->createCommand("SELECT id FROM {{%bank_connections}} WHERE bank_code='simulator' AND environment='sandbox' AND status='active' LIMIT 1")->queryScalar();
            if (!$connectionId) throw new HttpException(503, 'Sandbox payment simulator is not configured');
        }
        $reference = 'PAY-' . strtoupper(bin2hex(random_bytes(5)));
        $depositId = $this->uuid();
        $expires = (new \DateTimeImmutable('+24 hours'))->format('Y-m-d H:i:s');
        $qrPayload = null;
        $qrType = 'none';
        $providerPaymentId = null;
        $confirmationUrl = null;
        $payeePhone = '';
        $configuration = $this->decodeConfiguration($account['configuration'] ?? null);
        $cupAccountNumber = '';
        $confirmationPhone = '';
        $tmProviderNumber = '';
        $qrFormat = '';
        $showOpenAppButton = true;
        try {
            if ($providerCode === 'yookassa' && $account['method_type'] === 'hosted_redirect') {
                // La URL de retorno la decide el servidor: nunca se acepta un
                // return_url enviado por el cliente (open redirect). Se añaden
                // dos parámetros opacos para que el SPA sepa qué depósito verificar
                // al volver de YooKassa.
                $returnUrl = YooKassaConfig::fromEnv()->returnUrl;
                if ($returnUrl === '') {
                    throw new \DomainException('YOOKASSA_RETURN_URL is not configured');
                }
                $returnUrl .= (str_contains($returnUrl, '?') ? '&' : '?') . http_build_query([
                    'yookassa_return' => '1',
                    'deposit' => $depositId,
                ]);
                $issued = (new FundingPaymentProviderFactory())->createHosted($providerCode, $environment)->createPayment(
                    (string) $remittance['total_debit_amount'],
                    (string) $remittance['send_currency'],
                    $reference,
                    $returnUrl,
                    ['deposit_public_id' => $depositId, 'remittance_public_id' => $publicId]
                );
                $confirmationUrl = $issued['confirmation_url'];
                $providerPaymentId = $issued['provider_payment_id'];
                $qrType = 'hosted_redirect';
            } elseif ($methodCode === 'cu_bank_transfer' && $remittance['direction'] === 'cu_to_ru'
                && $remittance['send_currency'] === 'CUP' && ($account['country_code'] ?? '') === 'CU') {
                $showOpenAppButton = true;
                $qrFormat = strtolower(trim((string) ($configuration['qr_format'] ?? TransfermovilQr::FORMAT_TRANSFERMOVIL_ETECSA)));
                if (!in_array($qrFormat, TransfermovilQr::FORMATS, true)) {
                    $qrFormat = TransfermovilQr::FORMAT_TRANSFERMOVIL_ETECSA;
                }
                $showOpenAppButton = !array_key_exists('show_open_app_button', $configuration)
                    || filter_var($configuration['show_open_app_button'], FILTER_VALIDATE_BOOLEAN);
                // TransferMóvil: cuenta y teléfono de la cuenta receptora CUP activa; monto/moneda de la remesa.
                // El formato QR y la visibilidad del botón "Abrir en Transfermóvil" son configurables.
                $amount = (string) ($remittance['total_debit_amount'] ?? '');
                if ($amount !== '' && is_numeric($amount)) {
                    $amount = rtrim(rtrim(number_format((float) $amount, 2, '.', ''), '0'), '.');
                }
                $tmProviderNumber = preg_replace('/\D/', '', (string) ($account['tm_provider_number'] ?? '')) ?? '';
                $qrData = $this->resolveTransfermovilQrData(
                    $account,
                    $amount,
                    (string) ($remittance['send_currency'] ?? 'CUP'),
                    $qrFormat,
                    $tmProviderNumber
                );
                $cupAccountNumber = $qrData['account'];
                $confirmationPhone = $qrData['phone'];
                $qrPayload = $qrData['payload'];
                $qrType = 'transfermovil_etecsa';
                $payeePhone = $confirmationPhone;
            } elseif (filter_var($account['supports_dynamic_qr'], FILTER_VALIDATE_BOOLEAN) && $account['method_type'] === 'instant_qr') {
                if ($providerCode === 'yookassa') {
                    $issued = (new FundingPaymentProviderFactory())->create($providerCode, $environment)->createDynamicQr(
                        (string) $remittance['total_debit_amount'],
                        (string) $remittance['send_currency'],
                        $reference,
                        $expires,
                        'SEDERG_PAY'
                    );
                    $qrPayload = $issued['payload'];
                    $providerPaymentId = $issued['provider_payment_id'];
                    $qrType = 'yookassa_sbp';
                } elseif ($providerCode === 'sbp_c2b_sandbox') {
                    $issued = (new FundingPaymentProviderFactory())->create((string) $account['provider_code'], (string) $account['environment'])->createDynamicQr(
                        (string) $remittance['total_debit_amount'],
                        (string) $remittance['send_currency'],
                        $reference,
                        $expires,
                        'SEDERG_PAY'
                    );
                    $qrPayload = $issued['payload'];
                    $providerPaymentId = $issued['provider_payment_id'];
                    $qrType = 'sbp_c2b_sandbox';
                } elseif ($providerCode === 'sbp_c2p_sandbox') {
                    $payeePhone = (string) preg_replace('/\D/', '', (string) ($configuration['payee_phone'] ?? ''));
                    $purpose = trim((string) ($configuration['purpose'] ?? 'Fondeo SEDERG_PAY'));
                    if ($payeePhone === '') {
                        throw new UnprocessableEntityHttpException('SBP C2P payee phone is not configured for this funding method');
                    }
                    $issued = (new FundingPaymentProviderFactory())->createPersonalQr('sbp_c2p_sandbox', 'sandbox')->createPersonalQr(
                        (string) $remittance['total_debit_amount'],
                        (string) $remittance['send_currency'],
                        $reference,
                        $expires,
                        'SEDERG_PAY',
                        $payeePhone,
                        $purpose
                    );
                    $qrPayload = $issued['payload'];
                    $providerPaymentId = $issued['provider_payment_id'];
                    $qrType = 'sbp_c2p_sandbox';
                } else {
                    $qrPayload = 'sedergpay-sandbox://cuba-instant-qr?reference=' . rawurlencode($reference)
                        . '&amount=' . rawurlencode((string) $remittance['total_debit_amount'])
                        . '&currency=' . rawurlencode((string) $remittance['send_currency'])
                        . '&account=' . rawurlencode((string) $account['account_mask']);
                    $qrType = 'sedergpay_sandbox';
                }
            }
        } catch (\app\Infrastructure\Payment\YooKassa\YooKassaTransientException $exception) {
            throw new HttpException(503,'La pasarela de pago no está disponible. Inténtalo de nuevo.', 0, $exception);
        } catch (\app\Infrastructure\Payment\YooKassa\YooKassaApiException | \DomainException $exception) {
            throw new UnprocessableEntityHttpException('La pasarela rechazó la creación del pago: ' . $exception->getMessage(), 0, $exception);
        }
        $isTransfermovil = $qrType === 'transfermovil_etecsa';
        $shownPhone = $isTransfermovil || $providerCode === 'sbp_c2p_sandbox' ? $payeePhone : null;
        $shownAccount = $isTransfermovil ? $cupAccountNumber : (string) $account['account_mask'];
        $snapshot = [
            'platform' => 'SEDERG_PAY', 'provider' => $providerCode !== '' ? $providerCode : 'simulator',
            'bank_code' => $account['bank_code'], 'bank_name' => $account['bank_name'],
            'account_holder_name' => 'SEDERG_PAY', 'account_mask' => $shownAccount, 'routing_mask' => $account['routing_mask'],
            'currency_code' => $remittance['send_currency'], 'amount' => $remittance['total_debit_amount'],
            'method_code' => $methodCode, 'method_name' => $account['name'], 'reference' => $reference,
            'environment' => $environment, 'qr_type' => $qrType, 'provider_payment_id' => $providerPaymentId,
            'confirmation_url' => $confirmationUrl,
            'payee_phone' => $shownPhone,
            'confirmation_phone' => $isTransfermovil ? $confirmationPhone : null,
            'cup_account_number' => $isTransfermovil ? $cupAccountNumber : null,
            'tm_provider_number' => $isTransfermovil && $tmProviderNumber !== '' ? $tmProviderNumber : null,
            'numero_proveedor' => $isTransfermovil && $tmProviderNumber !== '' ? $tmProviderNumber : null,
            'qr_format' => $isTransfermovil && $qrFormat !== '' ? $qrFormat : null,
            'show_open_app_button' => $isTransfermovil ? $showOpenAppButton : null,
            'operation' => $isTransfermovil ? TransfermovilQr::OPERATION : null,
        ];
        $response = [
            'public_id' => $depositId, 'provider' => $providerCode !== '' ? $providerCode : 'simulator', 'status' => 'pending',
            'expected_amount' => $remittance['total_debit_amount'], 'currency_code' => $remittance['send_currency'],
            'payment_reference' => $reference, 'expires_at' => (new \DateTimeImmutable($expires))->format(DATE_ATOM),
            'method_code' => $methodCode, 'method_name' => $account['name'], 'bank_name' => $account['bank_name'],
            'account_holder_name' => 'SEDERG_PAY', 'account_mask' => $shownAccount, 'routing_mask' => $account['routing_mask'],
            'qr_payload' => $qrPayload, 'qr_type' => $qrType, 'provider_payment_id' => $providerPaymentId,
            'confirmation_url' => $confirmationUrl,
            'payee_phone' => $shownPhone,
            'confirmation_phone' => $isTransfermovil ? $confirmationPhone : null,
            'cup_account_number' => $isTransfermovil ? $cupAccountNumber : null,
            'tm_provider_number' => $isTransfermovil && $tmProviderNumber !== '' ? $tmProviderNumber : null,
            'numero_proveedor' => $isTransfermovil && $tmProviderNumber !== '' ? $tmProviderNumber : null,
            'qr_format' => $isTransfermovil && $qrFormat !== '' ? $qrFormat : null,
            'show_open_app_button' => $isTransfermovil ? $showOpenAppButton : null,
        ];
        $tx = $db->beginTransaction();
        try {
            $active = (int) $db->createCommand("SELECT COUNT(*) FROM {{%deposit_requests}} WHERE remittance_id=:id AND status IN ('pending','confirmed','received') AND (expires_at IS NULL OR expires_at>CURRENT_TIMESTAMP)", [':id' => $remittance['id']])->queryScalar();
            if ($active > 0) throw new ConflictHttpException('An active payment instruction already exists for this remittance');
            $db->createCommand()->insert('{{%deposit_requests}}', [
                'public_id' => $depositId, 'remittance_id' => $remittance['id'], 'bank_connection_id' => (int) $connectionId,
                'funding_account_id' => $account['id'], 'funding_method_code' => $methodCode,
                'account_snapshot' => new JsonExpression($snapshot), 'qr_payload' => $qrPayload, 'qr_expires_at' => $expires, 'provider_payment_id' => $providerPaymentId,
                'expected_amount' => $remittance['total_debit_amount'], 'currency_code' => $remittance['send_currency'],
                'payment_reference' => $reference, 'status' => 'pending', 'expires_at' => $expires,
            ])->execute();
            $idempotency = [
                'request_hash' => $hash, 'response_status' => 201,
                'response_body' => new JsonExpression($response),
                'resource_type' => 'deposit_request', 'resource_id' => $depositId,
                'expires_at' => $expires,
            ];
            try {
                if ($existing) {
                    // Clave reutilizada tras expirar: actualizar en sitio.
                    $db->createCommand()->update(
                        '{{%idempotency_keys}}',
                        $idempotency,
                        ['scope' => $scope, 'idempotency_key' => $key]
                    )->execute();
                } else {
                    $db->createCommand()->insert(
                        '{{%idempotency_keys}}',
                        ['scope' => $scope, 'idempotency_key' => $key] + $idempotency
                    )->execute();
                }
            } catch (IntegrityException $exception) {
                throw new ConflictHttpException(
                    'La clave de idempotencia ya está en uso. Actualiza la remesa e inténtalo de nuevo.'
                );
            }
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive) $tx->rollBack();
            throw $e;
        }

        try {
            (new \app\Infrastructure\Notification\NotificationService(Yii::$app->db))->notifyUser(
                $userId,
                'deposit.instruction_created',
                'Instrucción de pago generada',
                'Se generó la instrucción de pago para tu remesa. Referencia: ' . $reference . '.',
                ['remittance_public_id' => $publicId, 'deposit_public_id' => $depositId, 'payment_reference' => $reference, 'status' => 'pending'],
                false
            );
            $sender = $db->createCommand(
                'SELECT u.email, p.first_name
                 FROM {{%users}} u LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
                 WHERE u.id = :id LIMIT 1',
                [':id' => $userId]
            )->queryOne();
            if ($sender !== false && !empty($sender['email'])) {
                (new \app\Infrastructure\Identity\VerificationMailer())->sendDepositInstruction(
                    (string) $sender['email'],
                    (string) ($sender['first_name'] ?? ''),
                    [
                        'payment_reference' => $reference,
                        'expected_amount' => $remittance['total_debit_amount'],
                        'currency_code' => $remittance['send_currency'],
                        'bank_name' => $account['bank_name'],
                        'account_holder_name' => 'SEDERG_PAY',
                        'account_mask' => $response['account_mask'] ?? $account['account_mask'],
                        'confirmation_phone' => $response['payee_phone'] ?? null,
                        'method_name' => $account['name'],
                        'method_code' => $methodCode,
                        'expires_at' => $response['expires_at'] ?? $expires,
                        'qr_payload' => $qrPayload,
                    ]
                );
            }
        } catch (\Throwable $exception) {
            Yii::warning('Deposit instruction notification/email failed: ' . $exception->getMessage(), __METHOD__);
        }

        Yii::$app->response->statusCode = 201;
        return $response;
    }

    private function assertAccountEncryptionKey(): string
    {
        $key = (string) getenv('SEDERG_ACCOUNT_ENCRYPTION_KEY');
        if (strlen($key) < 32) {
            throw new HttpException(503, 'Configure SEDERG_ACCOUNT_ENCRYPTION_KEY (at least 32 characters) before saving bank account details');
        }
        return $key;
    }

    private function normalizeAccountIdentifier(mixed $value, ?string $currency = null): string
    {
        $identifier = preg_replace('/\s+/', '', (string) $value) ?? '';
        if ($currency === 'CUP') {
            $digits = preg_replace('/\D/', '', $identifier) ?? '';
            if (!preg_match('/^\d{16}$/', $digits)) {
                throw new UnprocessableEntityHttpException('La cuenta CUP debe tener exactamente 16 dígitos');
            }
            return $digits;
        }
        if (strlen($identifier) < 4 || strlen($identifier) > 160) {
            throw new UnprocessableEntityHttpException('Invalid account identifier');
        }
        return $identifier;
    }

    private function normalizeConfirmationPhone(mixed $value): ?string
    {
        $phone = preg_replace('/\D/', '', (string) ($value ?? '')) ?? '';
        if ($phone === '') {
            return null;
        }
        if (!preg_match('/^\d{8}$/', $phone)) {
            throw new UnprocessableEntityHttpException('El teléfono de confirmación debe tener exactamente 8 dígitos');
        }
        return $phone;
    }

    private function normalizeTmProviderNumber(mixed $value): ?string
    {
        $number = preg_replace('/\D/', '', (string) ($value ?? '')) ?? '';
        if ($number === '') {
            return null;
        }
        if (!preg_match('/^\d{1,12}$/', $number)) {
            throw new UnprocessableEntityHttpException('El número de proveedor Transfermóvil debe ser un entero de 1 a 12 dígitos');
        }
        return (string) ((int) $number);
    }

    /** @param mixed $methods */
    private function validatedFundingMethods(Connection $db, string $countryCode, string $currency, $methods): array
    {
        if (!is_array($methods) || count($methods) < 1) {
            throw new BadRequestHttpException('Select at least one compatible funding method');
        }
        $codes = [];
        foreach ($methods as $methodCode) {
            if (!is_string($methodCode) || !preg_match('/^[a-z0-9_]{2,40}$/', $methodCode)) {
                throw new BadRequestHttpException('Invalid funding method code');
            }
            if (!in_array($methodCode, $codes, true)) {
                $codes[] = $methodCode;
            }
        }
        $params = [':country' => $countryCode, ':currency' => $currency];
        $placeholders = [];
        foreach ($codes as $index => $code) {
            $placeholder = ':method_' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $code;
        }
        $rows = $db->createCommand(
            'SELECT m.code FROM {{%funding_payment_methods}} m
             INNER JOIN {{%countries}} c ON c.id=m.country_id
             WHERE c.iso2=:country AND m.currency_code=:currency AND m.code IN (' . implode(',', $placeholders) . ')',
            $params
        )->queryColumn();
        if (count($rows) !== count($codes)) {
            throw new UnprocessableEntityHttpException('One or more methods do not match the selected country/currency');
        }
        return $codes;
    }

    private function accountMask(string $identifier): string
    {
        $digits = preg_replace('/\D/', '', $identifier) ?: $identifier;
        return '••••' . substr($digits, -4);
    }

    private function encryptAccountValue(string $value): string
    {
        return base64_encode(Yii::$app->security->encryptByKey($value, $this->assertAccountEncryptionKey()));
    }

    private function decryptAccountValue(mixed $ciphertext): ?string
    {
        if (!is_string($ciphertext) || $ciphertext === '') {
            return null;
        }
        $key = (string) getenv('SEDERG_ACCOUNT_ENCRYPTION_KEY');
        if (strlen($key) < 32) {
            return null;
        }
        $raw = base64_decode($ciphertext, true);
        if ($raw === false) {
            return null;
        }
        $plain = Yii::$app->security->decryptByKey($raw, $key);
        if ($plain === false || $plain === '') {
            return null;
        }
        return $plain;
    }

    /**
     * @param array<string,mixed> $account
     * @return array{account:string,phone:string,payload:string}
     */
    private function resolveTransfermovilQrData(
        array $account,
        ?string $amount = null,
        ?string $currency = null,
        ?string $format = null,
        ?string $providerNumber = null
    ): array
    {
        $cupAccountNumber = preg_replace('/\D/', '', (string) ($this->decryptAccountValue($account['account_identifier_ciphertext'] ?? null) ?? '')) ?? '';
        $confirmationPhone = preg_replace('/\D/', '', (string) ($account['confirmation_phone'] ?? '')) ?? '';
        if ($cupAccountNumber === '' || $confirmationPhone === '') {
            throw new UnprocessableEntityHttpException(
                'Configura la cuenta CUP (16 dígitos) y el teléfono de confirmación (8 dígitos) en la cuenta receptora CUP activa antes de generar el QR'
            );
        }
        $format = $format ?: (string) (($account['configuration_decoded']['qr_format'] ?? $account['qr_format'] ?? '') ?: TransfermovilQr::FORMAT_TRANSFERMOVIL_ETECSA);
        $providerNumber = $providerNumber ?: (string) ($account['tm_provider_number'] ?? '');
        try {
            $payload = TransfermovilQr::build(
                $cupAccountNumber,
                $confirmationPhone,
                $amount,
                $currency,
                $format,
                $providerNumber
            );
        } catch (\DomainException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage(), 0, $exception);
        }
        return ['account' => $cupAccountNumber, 'phone' => $confirmationPhone, 'payload' => $payload];
    }

    /** @return array<string,mixed> */
    private function decodeConfiguration(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * El remitente reporta que ya realizó la transferencia TransferMóvil/ETECSA.
     * Solo aplica al corredor Cuba → Rusia con método cu_bank_transfer.
     *
     * @return array<string,mixed>
     */
    public function actionReportDeposit(string $publicId): array
    {
        $userId = $this->authenticatedUserId();
        $this->throttle('deposit-report', 20, 600, $userId);
        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload)) {
            throw new BadRequestHttpException('JSON object is required');
        }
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
                 WHERE d.public_id = :id AND r.sender_user_id = :user_id
                   AND r.direction = :direction AND d.funding_method_code = :method
                 FOR UPDATE OF d, r',
                [':id' => $publicId, ':user_id' => $userId, ':direction' => 'cu_to_ru', ':method' => 'cu_bank_transfer']
            )->queryOne();
            if ($row === false) {
                throw new NotFoundHttpException('Depósito no encontrado');
            }
            if ($row['status'] === 'received') {
                $transaction->commit();
                return [
                    'deposit_public_id' => $publicId,
                    'remittance_public_id' => $row['remittance_public_id'],
                    'payment_reference' => $row['payment_reference'],
                    'status' => 'received',
                    'transfer_number' => $row['transfer_reference'] ?? $transferNumber,
                    'amount' => $row['reported_amount'] ?? $amount,
                    'transfer_date' => $row['reported_transfer_date'] ?? $transferDate,
                    'already_received' => true,
                ];
            }
            if (!in_array($row['status'], ['pending', 'sender_reported'], true)) {
                throw new UnprocessableEntityHttpException('La transferencia no puede ser reportada en su estado actual');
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

            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $db->createCommand()->update('{{%deposit_requests}}', [
                'status' => 'sender_reported',
                'sender_transfer_reference' => $transferNumber,
                'sender_reported_amount' => $amount,
                'sender_reported_transfer_date' => $transferDate,
                'sender_reported_by_user_id' => $userId,
                'sender_reported_at' => $now,
            ], ['id' => $row['id']])->execute();
            (new AuditLog($db))->insert(
                action: 'deposit.sender_reported',
                entityType: 'deposit',
                actorUserId: $userId,
                entityId: $publicId,
                ipAddress: Yii::$app->request->userIP,
                userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
                afterData: [
                    'transfer_number' => $transferNumber,
                    'amount' => $amount,
                    'transfer_date' => $transferDate,
                    'status' => 'sender_reported',
                ],
            );
            $transaction->commit();
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }

        $result = [
            'deposit_public_id' => $publicId,
            'remittance_public_id' => $row['remittance_public_id'],
            'payment_reference' => $row['payment_reference'],
            'status' => 'sender_reported',
            'transfer_number' => $transferNumber,
            'amount' => $amount,
            'transfer_date' => $transferDate,
            'already_received' => false,
        ];
        try {
            (new \app\Infrastructure\Notification\NotificationService($db))->notifyUser(
                (int) $row['sender_user_id'],
                'deposit.sender_reported',
                'Pago reportado, pendiente de confirmación',
                sprintf(
                    'Recibimos el reporte de tu transferencia TransferMóvil por %s %s. Número de operación: %s. Fecha: %s. Un gestor verificará la recepción antes de continuar la remesa.',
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
                    'status' => 'sender_reported',
                ]
            );
        } catch (\Throwable $exception) {
            Yii::warning('Deposit sender report notification failed: ' . $exception->getMessage(), __METHOD__);
        }

        return $result;
    }

    private function requireAdmin(): int
    {
        $auth = new UserAuthenticator(Yii::$app->db);
        $id = $auth->userId();
        $auth->requireRole('admin');
        return $id;
    }

    private function authenticatedUserId(): int
    {
        return (new UserAuthenticator(Yii::$app->db))->userId();
    }

    private function audit(int $userId, string $action, string $type, string $id, array $data): void
    {
        (new AuditLog(Yii::$app->db))->insert(
            action: $action,
            entityType: $type,
            actorUserId: $userId,
            entityId: $id,
            ipAddress: Yii::$app->request->userIP,
            userAgent: substr((string) Yii::$app->request->userAgent, 0, 500),
            afterData: $data,
        );
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
