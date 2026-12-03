<?php

declare(strict_types=1);

namespace app\Infrastructure\Security;

use Yii;
use yii\db\Connection;
use yii\db\JsonExpression;

/**
 * M-02: Registro de auditoría con encadenamiento de hash (hash chain).
 *
 * Cada entrada almacena el hash SHA-256 de la entrada anterior, formando una
 * cadena criptográfica inmutable. Cualquier alteración de un registro rompe
 * la cadena y es detectable al ejecutar verifyIntegrity().
 */
final class AuditLog
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function insert(
        string $action,
        string $entityType,
        ?int $actorUserId,
        ?string $entityId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?string $correlationId = null,
        array $beforeData = [],
        array $afterData = [],
    ): void {
        $write = function () use (
            $action, $entityType, $actorUserId, $entityId, $ipAddress, $userAgent, $correlationId, $beforeData, $afterData
        ): void {
            $this->acquireChainLock();
            $previousHash = $this->getLastHash();
            $payload = [
                'action' => $action,
                'entity_type' => $entityType,
                'actor_user_id' => $actorUserId,
                'entity_id' => $entityId,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'correlation_id' => $correlationId,
                'before_data' => $this->canonicalize($beforeData),
                'after_data' => $this->canonicalize($afterData),
                'previous_hash' => $previousHash,
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ];
            $payload['hash_chain'] = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            $this->db->createCommand()->insert('{{%audit_logs}}', [
                'actor_user_id' => $actorUserId,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'correlation_id' => $correlationId,
                'before_data' => !empty($beforeData) ? new JsonExpression($beforeData) : null,
                'after_data' => !empty($afterData) ? new JsonExpression($afterData) : null,
                'previous_hash' => $previousHash,
                'hash_chain' => $payload['hash_chain'],
                'created_at' => $payload['created_at'],
            ])->execute();
        };

        if ($this->db->getTransaction() !== null) {
            $write();
            return;
        }

        $transaction = $this->db->beginTransaction();
        try {
            $write();
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Verifica la integridad de la cadena de hash de todos los registros.
     * Retorna true si la cadena está completa y no tiene roturas.
     */
    public function verifyIntegrity(): bool
    {
        $report = $this->inspectIntegrity();
        return $report['ok'] === true;
    }

    /**
     * @return array{ok:bool,total:int,chained:int,legacy:int,first_bad_id:?int,reason:?string,from_id:?int}
     */
    public function inspectIntegrity(?int $fromId = null): array
    {
        $sql = 'SELECT id, previous_hash, hash_chain, action, entity_type, entity_id,
                    actor_user_id, ip_address, user_agent, correlation_id,
                    before_data, after_data, created_at
             FROM {{%audit_logs}}';
        $params = [];
        if ($fromId !== null) {
            $sql .= ' WHERE id >= :fromId';
            $params[':fromId'] = $fromId;
        }
        $sql .= ' ORDER BY id ASC';
        $rows = $this->db->createCommand($sql, $params)->queryAll();

        $expectedPrevious = null;
        $chained = 0;
        $legacy = 0;
        $chainStarted = false;
        foreach ($rows as $row) {
            $hasChain = is_string($row['hash_chain']) && $row['hash_chain'] !== '';
            if (!$hasChain) {
                if ($chainStarted) {
                    return ['ok' => false, 'total' => count($rows), 'chained' => $chained, 'legacy' => $legacy, 'first_bad_id' => (int) $row['id'], 'reason' => 'legacy_row_after_chain_started', 'from_id' => $fromId];
                }
                $legacy++;
                continue;
            }
            $chainStarted = true;
            $before = $this->canonicalize($this->normalizeJsonColumn($row['before_data'] ?? null));
            $after = $this->canonicalize($this->normalizeJsonColumn($row['after_data'] ?? null));
            $payload = [
                'action' => $row['action'],
                'entity_type' => $row['entity_type'],
                'actor_user_id' => $row['actor_user_id'] === null ? null : (int) $row['actor_user_id'],
                'entity_id' => $row['entity_id'],
                'ip_address' => $row['ip_address'],
                'user_agent' => $row['user_agent'],
                'correlation_id' => $row['correlation_id'],
                'before_data' => $before,
                'after_data' => $after,
                'previous_hash' => $row['previous_hash'],
                'created_at' => is_string($row['created_at']) ? $row['created_at'] : (string) $row['created_at'],
            ];
            $expectedHash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            if ($row['hash_chain'] !== $expectedHash) {
                // Backward compat: pre-canonicalization rows were hashed with raw jsonb-decoded arrays.
                $legacyPayload = $payload;
                $legacyPayload['before_data'] = $this->normalizeJsonColumn($row['before_data'] ?? null);
                $legacyPayload['after_data'] = $this->normalizeJsonColumn($row['after_data'] ?? null);
                $expectedHash = hash('sha256', json_encode($legacyPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }

            if ($row['previous_hash'] !== $expectedPrevious) {
                return ['ok' => false, 'total' => count($rows), 'chained' => $chained, 'legacy' => $legacy, 'first_bad_id' => (int) $row['id'], 'reason' => 'previous_hash_mismatch', 'from_id' => $fromId];
            }
            if ($row['hash_chain'] !== $expectedHash) {
                return ['ok' => false, 'total' => count($rows), 'chained' => $chained, 'legacy' => $legacy, 'first_bad_id' => (int) $row['id'], 'reason' => 'hash_mismatch', 'from_id' => $fromId];
            }
            $expectedPrevious = $row['hash_chain'];
            $chained++;
        }

        return ['ok' => true, 'total' => count($rows), 'chained' => $chained, 'legacy' => $legacy, 'first_bad_id' => null, 'reason' => null, 'from_id' => $fromId];
    }

    /** @return mixed */
    private function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if ($value === []) {
            return $value;
        }
        $isList = array_keys($value) === range(0, count($value) - 1);
        if ($isList) {
            return array_map(fn ($v) => $this->canonicalize($v), $value);
        }
        $keys = array_keys($value);
        sort($keys);
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = $this->canonicalize($value[$k]);
        }
        return $out;
    }

    /** @return array<mixed> */
    private function normalizeJsonColumn(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    private function acquireChainLock(): void
    {
        if ($this->db->getDriverName() !== 'pgsql') {
            return;
        }
        $this->db->createCommand(
            "SELECT pg_advisory_xact_lock(hashtext('sederg_audit_logs_chain'))"
        )->execute();
    }

    private function getLastHash(): ?string
    {
        $hash = $this->db->createCommand(
            'SELECT hash_chain FROM {{%audit_logs}} ORDER BY id DESC LIMIT 1'
        )->queryScalar();
        return is_string($hash) ? $hash : null;
    }
}
