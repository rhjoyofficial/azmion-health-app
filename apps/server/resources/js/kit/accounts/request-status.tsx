// RequestStatus (plan-WP-08 decisions 29, 30, 35): the state of one data rights request in words,
// for the patient's "My data rights" page and for the AD-23 queue alike. A badge names the status
// (colour is never the only signal); an open request also says when the answer is due and whether
// that day has passed; an export says where its file stands. The server decides `overdue`: the
// browser never compares dates. `switched_off` (CR-28) is an accepted deletion that waits for its
// day: the answer was given, so it has no due day and is never overdue. Dates are Dhaka dates through the kit formatters.
import {
    Ban,
    Check,
    CircleDashed,
    Clock,
    Inbox,
    PowerOff,
    X,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export type RequestStatusCode =
    | 'received'
    | 'in_progress'
    | 'waiting_patient'
    | 'switched_off'
    | 'done'
    | 'refused'
    | 'cancelled';

export type RequestExportFile = {
    status: 'queued' | 'running' | 'ready' | 'failed' | 'expired';
    expiresAt: string | null;
};

export type RequestStatusProps = {
    status: RequestStatusCode;
    /** Who reads it: a patient is told "we need an answer from you" and "we answer by ...", staff "waiting for the patient" and "due ...". */
    viewer?: 'patient' | 'staff';
    /** When the answer is due; shown while the request is open. */
    dueAt?: string | null;
    /** The due day has passed, as the server says. */
    overdue?: boolean;
    /** When the request was closed; shown once it is. */
    closedAt?: string | null;
    /** An export's file (null or left out for the other types). */
    exportFile?: RequestExportFile | null;
    className?: string;
};

const styles: Record<RequestStatusCode, { tone: BadgeTone; icon: LucideIcon }> =
    {
        received: { tone: 'neutral', icon: Inbox },
        in_progress: { tone: 'info', icon: CircleDashed },
        waiting_patient: { tone: 'warning', icon: Clock },
        switched_off: { tone: 'warning', icon: PowerOff },
        done: { tone: 'success', icon: Check },
        refused: { tone: 'danger', icon: X },
        cancelled: { tone: 'neutral', icon: Ban },
    };

/** A status that this page does not know yet (the server is newer): said plainly, never a broken page. */
const unknownStyle = { tone: 'neutral', icon: CircleDashed } as const;

const OPEN: readonly RequestStatusCode[] = [
    'received',
    'in_progress',
    'waiting_patient',
];

/** True while the request still waits for an answer. */
export function isOpenRequest(status: RequestStatusCode): boolean {
    return OPEN.includes(status);
}

export function RequestStatus({
    status,
    viewer = 'patient',
    dueAt,
    overdue = false,
    closedAt,
    exportFile,
    className,
}: RequestStatusProps) {
    const { t } = useI18n();
    const format = useFormat();
    const open = isOpenRequest(status);
    const known = Object.hasOwn(styles, status);
    const style = known ? styles[status] : unknownStyle;
    const label = !known
        ? t('accounts.data_request.status.other')
        : status === 'waiting_patient' && viewer === 'staff'
          ? t('accounts.data_request.status.waiting_patient.staff')
          : t(`accounts.data_request.status.${status}`);

    return (
        <span
            className={cn(
                'inline-flex flex-wrap items-center gap-x-2 gap-y-1',
                className,
            )}
        >
            <Badge tone={style.tone} icon={style.icon}>
                {label}
            </Badge>
            {open && overdue ? (
                <Badge tone="danger">
                    {t('accounts.data_request.overdue')}
                </Badge>
            ) : null}
            {open && dueAt ? (
                <span className="text-small text-text-secondary">
                    {t(
                        viewer === 'staff'
                            ? 'accounts.data_request.due'
                            : 'accounts.data_request.due.patient',
                        { date: format.date(dueAt) },
                    )}
                </span>
            ) : null}
            {!open && closedAt ? (
                <span className="text-small text-text-secondary">
                    {t('accounts.data_request.closed', {
                        date: format.date(closedAt),
                    })}
                </span>
            ) : null}
            {exportFile ? (
                <span className="text-small text-text-secondary">
                    {exportFile.status === 'ready' && exportFile.expiresAt
                        ? t('accounts.data_request.file.ready_until', {
                              date: format.dateTime(exportFile.expiresAt),
                          })
                        : t(`accounts.data_request.file.${exportFile.status}`)}
                </span>
            ) : null}
        </span>
    );
}
