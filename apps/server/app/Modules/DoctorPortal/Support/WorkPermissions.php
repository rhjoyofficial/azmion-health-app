<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

/** The permission keys of the doctor's working place (`database/data/permission-matrix.php`, M10). Whose consult it is, is asked behind each. */
final class WorkPermissions
{
    public const string NOTES = 'doctor_portal.notes.write';

    /** Only with a seat on a running shift, for a patient of that shift (OpenEmergencyAccess). */
    public const string EMERGENCY_OPEN = 'foundation.emergency_access.open';

    /** M11: "something went wrong" (plan-WP-19 decision 26); whose consult it is, ReportIncident asks. */
    public const string INCIDENT = 'admin.incidents.report';

    public const string TEMPLATES = 'doctor_portal.templates.manage_own';

    public const string HISTORY = 'doctor_portal.patient_history.read';

    public const string QUEUE = 'doctor_portal.queue.read_own';

    public const string PERFORMANCE = 'doctor_portal.performance.read';

    /** M12: the proposals of the AI beside the consult. */
    public const string AI = 'ai.consult_aids.read';

    public const string CHAT_CLAIM = 'doctor_portal.chat_cases.claim';

    public const string CHAT_ANSWER = 'doctor_portal.chats.answer';

    public const string NUMBERS = 'doctor_portal.performance.read';
}
