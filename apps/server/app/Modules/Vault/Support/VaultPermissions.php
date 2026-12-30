<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/** The permission keys of the vault routes (permission-matrix.php, M07). Holding one is necessary, never enough. */
final class VaultPermissions
{
    public const string READ = 'vault.records.read';

    public const string UPLOAD = 'vault.items.upload';

    public const string DELETE = 'vault.items.delete_own';

    public const string SHARE = 'vault.shares.create';

    public const string STOP_SHARE = 'vault.shares.revoke';

    public const string LOG_VALUE = 'vault.wellness.log';

    public const string CONFIRM_VALUE = 'vault.report_values.confirm';

    /** Of the doctors on duty and the supervisors. */
    public const string ANSWER_ALERT = 'vault.critical_alerts.acknowledge';
}
