<?php

declare(strict_types=1);

namespace app\commands;

use app\Infrastructure\Security\AuditLog;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

final class AuditController extends Controller
{
    public ?int $fromId = null;

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'verify-chain') {
            $options[] = 'fromId';
        }
        return $options;
    }

    /**
     * Read-only verification of the audit_logs hash chain.
     * Reports legacy pre-chain rows separately; fails if the chain is broken.
     */
    public function actionVerifyChain(): int
    {
        $fromId = $this->fromId;
        if ($fromId === null) {
            $envBaseline = getenv('SEDERG_AUDIT_CHAIN_BASELINE_ID');
            if (is_string($envBaseline) && preg_match('/^[0-9]+$/', $envBaseline)) {
                $fromId = (int) $envBaseline;
            }
        }
        $report = (new AuditLog(Yii::$app->db))->inspectIntegrity($fromId);
        $this->stdout('Audit log chain verification' . PHP_EOL);
        if ($report['from_id'] !== null) {
            $this->stdout('  from id:    ' . $report['from_id'] . PHP_EOL);
        }
        $this->stdout('  total rows: ' . $report['total'] . PHP_EOL);
        $this->stdout('  chained:    ' . $report['chained'] . PHP_EOL);
        $this->stdout('  legacy:     ' . $report['legacy'] . PHP_EOL);
        if ($report['ok']) {
            $this->stdout('  status:     OK' . PHP_EOL);
            return ExitCode::OK;
        }
        $this->stderr('  status:     BROKEN' . PHP_EOL);
        $this->stderr('  first bad:  ' . (string) $report['first_bad_id'] . PHP_EOL);
        $this->stderr('  reason:     ' . (string) $report['reason'] . PHP_EOL);
        return ExitCode::DATAERR;
    }
}
