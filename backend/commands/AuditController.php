<?php

declare(strict_types=1);

namespace app\commands;

use app\Infrastructure\Security\AuditLog;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

final class AuditController extends Controller
{
    /**
     * Read-only verification of the audit_logs hash chain.
     * Reports legacy pre-chain rows separately; fails if the chain is broken.
     */
    public function actionVerifyChain(): int
    {
        $report = (new AuditLog(Yii::$app->db))->inspectIntegrity();
        $this->stdout('Audit log chain verification' . PHP_EOL);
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
