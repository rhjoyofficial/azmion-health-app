<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/** The permission keys of this module (`database/data/permission-matrix.php`, M06, and the closing of a consult from M10). */
final class RxPermissions
{
    public const string WRITE = 'prescriptions.drafts.edit';

    public const string SIGN = 'prescriptions.prescriptions.sign';

    public const string CHANGE = 'prescriptions.prescriptions.amend';

    public const string CANCEL = 'prescriptions.prescriptions.cancel';

    public const string READ = 'prescriptions.prescriptions.read';

    public const string SEARCH = 'prescriptions.medicines.search';

    public const string CONTENTS = 'prescriptions.medicine_rules.edit';

    public const string CLOSE = 'doctor_portal.consults.close';

    public const string ANSWER_REPORT = 'doctor_portal.chats.answer';

    public const string CLOSE_FOR_DOCTOR = 'prescriptions.consults.close_for_doctor';
}
