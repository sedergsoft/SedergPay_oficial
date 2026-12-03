<?php

declare(strict_types=1);

namespace app\commands;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

final class SecurityController extends Controller
{
    /**
     * Reports 2FA enrollment status for privileged roles (admin, remittance_manager).
     * Use before enabling SEDERG_REQUIRE_ADMIN_MFA=1.
     */
    public function actionPrivilegedMfaStatus(): int
    {
        $rows = Yii::$app->db->createCommand(
            "SELECT public_id, email, role, status, two_factor_enabled, two_factor_confirmed_at
             FROM {{%users}}
             WHERE role IN ('admin', 'remittance_manager') AND deleted_at IS NULL
             ORDER BY role, email"
        )->queryAll();

        $missing = 0;
        $this->stdout("Privileged MFA status\n");
        foreach ($rows as $row) {
            $enabled = (bool) $row['two_factor_enabled'] && $row['two_factor_confirmed_at'] !== null;
            if (!$enabled && $row['status'] === 'active') {
                $missing++;
            }
            $state = $enabled ? 'OK' : 'MISSING_2FA';
            $this->stdout(sprintf("  [%s] %s role=%s status=%s public_id=%s\n", $state, $row['email'], $row['role'], $row['status'], $row['public_id']));
        }
        $flag = getenv('SEDERG_REQUIRE_ADMIN_MFA') === '1' ? '1' : '0';
        $this->stdout("  SEDERG_REQUIRE_ADMIN_MFA={$flag}\n");
        if ($missing > 0) {
            $this->stderr("  WARNING: {$missing} active privileged account(s) without confirmed 2FA.\n");
            return ExitCode::DATAERR;
        }
        $this->stdout("  status: OK\n");
        return ExitCode::OK;
    }
}
