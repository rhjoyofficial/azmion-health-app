// One support number move (plan-WP-08 decision 37, C-07): a person who lost the old SIM asks to
// move the account to a new number. Two different staff decide: the first marks it checked after a
// video call (with a note), a second approves with a fresh step-up; the checker is never offered the
// approval. No approval before `approvableAt` (CR-33), so the owner has time to stop the move: the
// server sends no address until then and the page says from when, without a running timer (a reload
// brings the button). Refusing closes the request. Each button says what happens and to whom before it works
// and takes a written reason. Phones are masked; the evidence picture opens only on a deliberate
// click (every view is logged by the server), never by loading this page.
import { ExternalLink } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { FormField } from '@/kit/forms/form-field';
import { errorWords } from '@/kit/forms/other-errors';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { PhoneMovePageProps } from '@/types/admin-pages';

/** The reason of a decision: any words, as on the WP-09 pages. */
const REASON = { minLength: 1, maxLength: 300 };
/** The check note, as the server wants it. */
const NOTE = { min: 10, max: 500 };

type Decision = 'check' | 'approve' | 'refuse';

const statusTone: Record<PhoneMovePageProps['move']['status'], BadgeTone> = {
    pending: 'warning',
    verified: 'info',
    completed: 'success',
    rejected: 'danger',
};

export default function PhoneMove({
    move,
    viewerIsChecker,
    actions,
}: PhoneMovePageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const { run, dialog } = useAdminRun();
    const [note, setNote] = useState('');
    const [noteError, setNoteError] = useState<string>();
    const [pending, setPending] = useState<Decision | null>(null);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);
    // The approval is never the checker's (the server refuses it too).
    const approveUrl = viewerIsChecker ? null : actions.approve;
    const [openedAt] = useState(() => Date.now());
    // For the one who may approve the server alone decides: no address yet, so the line stands. For
    // the checker and before the check no address tells it, so the time is compared with
    // the moment the page was opened (no running timer).
    const waiting =
        move.approvableAt !== null &&
        (move.status === 'verified' && !viewerIsChecker
            ? actions.approve === null
            : Date.parse(move.approvableAt) > openedAt);
    const waitingLine =
        waiting && move.approvableAt !== null ? (
            <div className="flex flex-col text-small text-text-secondary">
                <p>
                    {t('accounts.admin.move.approve.from', {
                        time: format.dateTime(move.approvableAt),
                    })}
                </p>
                <p>{t('accounts.admin.move.approve.reload')}</p>
            </div>
        ) : null;
    const removed = t('accounts.admin.move.number_removed');
    const oldPhone = move.oldPhoneMasked ?? removed;
    const newPhone = move.newPhoneMasked ?? removed;

    const startCheck = () => {
        const written = note.trim().length;

        if (written < NOTE.min) {
            setNoteError(
                written === 0
                    ? t('accounts.admin.move.error.note')
                    : t('accounts.admin.move.error.note_short', {
                          min: NOTE.min,
                      }),
            );

            return;
        }

        setNoteError(undefined);
        setPending('check');
    };

    const decide = (reason?: string) => {
        const url =
            pending === 'check'
                ? actions.check
                : pending === 'approve'
                  ? approveUrl
                  : pending === 'refuse'
                    ? actions.refuse
                    : null;

        if (url === null) {
            return;
        }

        setBusy(true);
        setFailure(null);
        run(
            {
                method: 'post',
                url,
                data:
                    pending === 'check'
                        ? { note: note.trim(), reason: reason ?? '' }
                        : { reason: reason ?? '' },
            },
            {
                onSuccess: () => {
                    setPending(null);
                    setNote('');
                },
                onDeferred: () => setPending(null),
                onError: (errors) => {
                    const { note: aboutNote, ...others } = errorWords(errors);

                    setPending(null);
                    setNoteError(aboutNote);
                    setFailure(
                        Object.values(others)[0] ??
                            (aboutNote === undefined
                                ? t('accounts.admin.error.not_done')
                                : null),
                    );
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const matchBadge = (matched: boolean) => (
        <Badge tone={matched ? 'success' : 'warning'}>
            {matched
                ? t('accounts.admin.move.matches')
                : t('accounts.admin.move.no_match')}
        </Badge>
    );

    const words: Record<
        Decision,
        { title: string; body: string; confirm: string }
    > = {
        check: {
            title: t('accounts.admin.move.check.title'),
            body: t('accounts.admin.move.check.body', {
                name: move.accountName,
            }),
            confirm: t('accounts.admin.move.check.confirm'),
        },
        approve: {
            title: t('accounts.admin.move.approve.title', {
                name: move.accountName,
            }),
            body: t('accounts.admin.move.approve.body', {
                old: oldPhone,
                new: newPhone,
            }),
            confirm: t('accounts.admin.move.approve.confirm'),
        },
        refuse: {
            title: t('accounts.admin.move.refuse.title'),
            body: t('accounts.admin.move.refuse.body', {
                name: move.accountName,
            }),
            confirm: t('accounts.admin.move.refuse.confirm'),
        },
    };
    const shown = words[pending ?? 'refuse'];

    return (
        <AdminPage
            title={t('accounts.admin.move.title')}
            description={t('accounts.admin.move.description')}
            back={{ href: actions.back, label: t('admin_common.back') }}
            dialog={dialog}
        >
            {failure ? <Alert tone="danger" title={failure} announce /> : null}
            {move.objectedAt ? (
                <Alert
                    tone="danger"
                    title={t('accounts.admin.move.objected.title')}
                >
                    {t('accounts.admin.move.objected.body', {
                        when: format.dateTime(move.objectedAt),
                    })}
                </Alert>
            ) : null}
            <div className="grid items-start gap-6 lg:grid-cols-2">
                <AdminCard
                    title={move.accountName}
                    actions={
                        <Badge tone={statusTone[move.status]}>
                            {t(`accounts.admin.move.status.${move.status}`)}
                        </Badge>
                    }
                >
                    <dl className="grid gap-x-6 gap-y-2 text-body sm:grid-cols-[max-content_1fr]">
                        <dt className="text-text-secondary">
                            {t('accounts.admin.moves.column.old')}
                        </dt>
                        <dd className="text-mono text-text-primary">
                            {oldPhone}
                        </dd>
                        <dt className="text-text-secondary">
                            {t('accounts.admin.moves.column.new')}
                        </dt>
                        <dd className="text-mono text-text-primary">
                            {newPhone}
                        </dd>
                        <dt className="text-text-secondary">
                            {t('accounts.admin.moves.column.asked')}
                        </dt>
                        <dd className="text-text-primary">
                            {format.dateTime(move.createdAt)}
                        </dd>
                        <dt className="text-text-secondary">
                            {t('accounts.admin.move.typed_name')}
                        </dt>
                        <dd>{matchBadge(move.nameMatched)}</dd>
                        <dt className="text-text-secondary">
                            {t('accounts.admin.move.typed_birth_date')}
                        </dt>
                        <dd>{matchBadge(move.birthDateMatched)}</dd>
                    </dl>
                    <p className="text-small text-text-secondary">
                        {t('accounts.admin.move.typed_note')}
                    </p>
                </AdminCard>
                <AdminCard
                    title={t('accounts.admin.move.evidence.title')}
                    description={t('accounts.admin.move.evidence.logged')}
                >
                    {move.evidence.length === 0 ? (
                        <p className="text-body text-text-secondary">
                            {t('accounts.admin.move.evidence.none')}
                        </p>
                    ) : (
                        <ul className="flex flex-col gap-2">
                            {move.evidence.map((item) => (
                                <li key={item.evidenceId}>
                                    <a
                                        href={item.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="inline-flex min-h-touch items-center gap-2 text-label text-text-link underline-offset-4 hover:underline"
                                    >
                                        <Icon icon={ExternalLink} size="sm" />
                                        {t(
                                            `accounts.admin.move.evidence.${item.kind}`,
                                        )}
                                    </a>
                                </li>
                            ))}
                            <li className="text-small text-text-secondary">
                                {t('accounts.admin.move.evidence.link_life')}
                            </li>
                        </ul>
                    )}
                </AdminCard>
            </div>
            <AdminCard title={t('accounts.admin.move.trail.title')}>
                <dl className="grid gap-x-6 gap-y-2 text-body sm:grid-cols-[max-content_1fr]">
                    <dt className="text-text-secondary">
                        {t('accounts.admin.move.trail.checked_by')}
                    </dt>
                    <dd className="text-text-primary">
                        {move.checkedByName ??
                            t('accounts.admin.move.trail.not_yet')}
                    </dd>
                    {move.checkNote ? (
                        <>
                            <dt className="text-text-secondary">
                                {t('accounts.admin.move.note')}
                            </dt>
                            <dd className="whitespace-pre-wrap text-text-primary">
                                {move.checkNote}
                            </dd>
                        </>
                    ) : null}
                    <dt className="text-text-secondary">
                        {t('accounts.admin.move.trail.approved_by')}
                    </dt>
                    <dd className="text-text-primary">
                        {move.approvedByName === null
                            ? t('accounts.admin.move.trail.not_yet')
                            : move.approvedAt === null
                              ? move.approvedByName
                              : t('admin_common.who_when', {
                                    who: move.approvedByName,
                                    when: format.dateTime(move.approvedAt),
                                })}
                    </dd>
                    {move.completedAt ? (
                        <>
                            <dt className="text-text-secondary">
                                {t('accounts.admin.move.trail.completed')}
                            </dt>
                            <dd className="text-text-primary">
                                {format.dateTime(move.completedAt)}
                            </dd>
                        </>
                    ) : null}
                </dl>
            </AdminCard>
            {actions.check ? (
                <AdminCard
                    title={t('accounts.admin.move.step1.title')}
                    description={t('accounts.admin.move.step1.body')}
                >
                    <FormField
                        label={t('accounts.admin.move.note')}
                        hint={t('accounts.admin.move.note_hint', {
                            min: NOTE.min,
                        })}
                        error={noteError}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={NOTE.max}
                                value={note}
                                onChange={(event) =>
                                    setNote(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button className="self-start" onClick={startCheck}>
                        {t('accounts.admin.move.check.confirm')}
                    </Button>
                    {waitingLine}
                </AdminCard>
            ) : null}
            {move.status === 'verified' || approveUrl ? (
                <AdminCard
                    title={t('accounts.admin.move.step2.title')}
                    description={t('accounts.admin.move.step2.body')}
                >
                    {viewerIsChecker ? (
                        <Alert
                            tone="info"
                            title={t('accounts.admin.move.checker.title')}
                        >
                            {t('accounts.admin.move.checker.body')}
                        </Alert>
                    ) : null}
                    {approveUrl ? (
                        <Button
                            className="self-start"
                            onClick={() => setPending('approve')}
                        >
                            {t('accounts.admin.move.approve.confirm')}
                        </Button>
                    ) : (
                        waitingLine
                    )}
                </AdminCard>
            ) : null}
            {actions.refuse ? (
                <div>
                    <Button
                        variant="danger"
                        onClick={() => setPending('refuse')}
                    >
                        {t('accounts.admin.move.refuse.confirm')}
                    </Button>
                </div>
            ) : null}
            <ConfirmDialog
                open={pending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPending(null);
                    }
                }}
                tone={pending === 'check' ? 'confirm' : 'danger'}
                title={shown.title}
                description={shown.body}
                confirmLabel={shown.confirm}
                reasonRequired={{
                    ...REASON,
                    label: t('admin_common.reason.label'),
                }}
                busy={busy}
                onConfirm={decide}
            />
        </AdminPage>
    );
}
