// One support number move (plan-WP-08 decision 37, C-07): a person who lost the old SIM asks to
// move the account to a new number, or the holder of a number the account left asks for it back.
// This page is where a thief is stopped, so what to DO stands first: the signs of trouble, the step
// that is due, the refusal; the facts stand below. Two different staff decide: the first calls both
// numbers and writes down the face and the answer, a second approves with a fresh step-up. The server
// decides who may approve and when (CR-33) and sends no address before; the page then says every fact
// that blocks the approval where the button would be, without a running timer. The approval sends
// the time of the check it was read with, taken when its dialog opens, so a check made meanwhile is
// never approved unread. Phones are masked; both full numbers come on a press that is logged. A
// picture opens only on a deliberate click (every view is logged), never by loading this page.
import { useState } from 'react';
import { useIntoView } from '@/kit/accounts/account-page';
import {
    BackStory,
    CheckFacts,
    EvidenceLinks,
    Facts,
    FirstMoveCard,
    MatchBadge,
    NumbersForCalls,
    ReadFirst,
    useNumberNames,
} from '@/kit/accounts/phone-move-parts';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { errorWords } from '@/kit/forms/other-errors';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type { PhoneMovePageProps } from '@/types/admin-pages';

/** The reason of a decision: any words, as on the WP-09 pages. */
const REASON = { minLength: 1, maxLength: 300 };
/** The check note, as the server wants it. */
const NOTE = { min: 10, max: 500 };
/** The answers of the person on the number the account has, in the order of a normal call. */
const ANSWERS = ['knows', 'does_not_know', 'no_answer'] as const;
/** The fields of the check that show their own error. */
const CHECK_FIELDS = ['note', 'face_matched', 'old_number_answer'] as const;

type Decision = 'check' | 'approve' | 'refuse';
type CheckErrors = Partial<Record<(typeof CHECK_FIELDS)[number], string>>;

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
    const names = useNumberNames(move.returns);
    const [note, setNote] = useState('');
    const [face, setFace] = useState(false);
    const [said, setSaid] = useState<(typeof ANSWERS)[number] | null>(null);
    const [errors, setErrors] = useState<CheckErrors>({});
    const [pending, setPending] = useState<Decision | null>(null);
    /** The check the approver read: the one on the page when the dialog opened. */
    const [readCheck, setReadCheck] = useState<string | null>(null);
    const [busy, setBusy] = useState<Decision | 'warn' | null>(null);
    const [failure, setFailure] = useState<string | null>(null);
    const failureBox = useIntoView(failure);
    const [openedAt] = useState(() => Date.now());

    const { returns, firstMove } = move;
    const open = move.status === 'pending' || move.status === 'verified';
    // The server gives the numbers of every open request until its time is over.
    const expired = open && actions.numbers === null;
    // The approval is never the checker's (the server refuses it too).
    const approveUrl = viewerIsChecker ? null : actions.approve;
    const firstChecker = firstMove?.viewerChecked ?? false;
    const denied =
        move.status === 'pending' &&
        !returns &&
        move.oldNumberAnswer === 'does_not_know';
    // In a way back both sides are heard and no answer stops the check. Where one does, nothing is
    // checked: the server asks for no face and no note, the reason says it all.
    const stops = !returns && said === 'does_not_know';
    // For the one who may approve the server alone decides: no address yet, so the line stands. When
    // something else keeps the address away it tells nothing about the time, so the time is
    // compared with the moment the page was opened (no running timer).
    const otherReason =
        move.status !== 'verified' ||
        viewerIsChecker ||
        firstChecker ||
        move.needsAdmin ||
        returns;
    const waiting =
        open &&
        move.approvableAt !== null &&
        (otherReason
            ? Date.parse(move.approvableAt) > openedAt
            : approveUrl === null);
    const removed = t('accounts.admin.move.number_removed');
    const oldPhone = move.oldPhoneMasked ?? removed;
    const newPhone = move.newPhoneMasked ?? removed;

    const ask = (decision: Decision) => {
        setReadCheck(move.checkedAt);
        setPending(decision);
    };

    const startCheck = () => {
        const written = note.trim().length;
        const next: CheckErrors = {};

        // The owner can say that before anybody was seen on video, and nobody ticks what is not true.
        if (!face && !stops) {
            next.face_matched = t('accounts.admin.move.error.face');
        }

        if (said === null) {
            next.old_number_answer = t('accounts.admin.move.error.answer');
        }

        if (!stops && written < NOTE.min) {
            next.note =
                written === 0
                    ? t('accounts.admin.move.error.note')
                    : t('accounts.admin.move.error.note_short', {
                          min: NOTE.min,
                      });
        }

        setErrors(next);

        if (Object.keys(next).length === 0) {
            ask('check');
        }
    };

    const refused = (sent: Record<string, unknown>) => {
        const all = errorWords(sent);
        const atFields = Object.fromEntries(
            CHECK_FIELDS.filter(
                (field) =>
                    all[field] !== undefined && (field !== 'note' || !stops),
            ).map((field) => [field, all[field]]),
        ) as CheckErrors;
        const other = Object.entries(all).find(
            ([field]) => !(field in atFields),
        )?.[1];

        setPending(null);
        setErrors(atFields);
        setFailure(
            other ??
                (Object.keys(atFields).length === 0
                    ? t('accounts.admin.error.not_done')
                    : null),
        );
    };

    const decide = (reason = '') => {
        const url =
            pending === 'check'
                ? actions.check
                : pending === 'approve'
                  ? approveUrl
                  : actions.refuse;

        // The request changed while the dialog was open: say so, a press is never silent.
        if (pending === null || url === null) {
            refused({});

            return;
        }

        setBusy(pending);
        setFailure(null);
        run(
            {
                method: 'post',
                url,
                data:
                    pending === 'check'
                        ? {
                              ...(stops ? {} : { note: note.trim() }),
                              reason,
                              face_matched: face,
                              old_number_answer: said,
                          }
                        : pending === 'approve'
                          ? { reason, checked_at: readCheck }
                          : { reason },
            },
            {
                onSuccess: () => {
                    setPending(null);
                    setNote('');
                    setFace(false);
                    setSaid(null);
                    setErrors({});
                },
                onDeferred: () => setPending(null),
                onError: refused,
                onFinish: () => setBusy(null),
            },
        );
    };

    const sendWarning = (url: string) => {
        setBusy('warn');
        setFailure(null);
        run(
            { method: 'post', url },
            { onError: refused, onFinish: () => setBusy(null) },
        );
    };

    const words: Record<
        Decision,
        { title: string; body: string; more?: string; confirm: string }
    > = {
        check: stops
            ? {
                  title: t('accounts.admin.move.answer.save_title'),
                  body: t('accounts.admin.move.answer.save_body'),
                  confirm: t('accounts.admin.move.answer.save'),
              }
            : {
                  title: t('accounts.admin.move.check.title'),
                  body: t('accounts.admin.move.check.body', {
                      name: move.accountName,
                  }),
                  confirm: t('accounts.admin.move.check.confirm'),
              },
        approve: returns
            ? {
                  title: t('accounts.admin.move.approve.title_return', {
                      name: move.accountName,
                  }),
                  body: t('accounts.admin.move.approve.body_return', {
                      old: oldPhone,
                      new: newPhone,
                  }),
                  more: t('accounts.admin.move.before.unclear'),
                  confirm: t('accounts.admin.move.approve.confirm_return'),
              }
            : {
                  title: t('accounts.admin.move.approve.title', {
                      name: move.accountName,
                  }),
                  body: t('accounts.admin.move.approve.body', {
                      old: oldPhone,
                      new: newPhone,
                  }),
                  more: t('accounts.admin.move.approve.after'),
                  confirm: t('accounts.admin.move.approve.confirm'),
              },
        refuse: {
            title: t('accounts.admin.move.refuse.title'),
            body: returns
                ? t('accounts.admin.move.refuse.body_return', {
                      name: move.accountName,
                  })
                : t('accounts.admin.move.refuse.body', {
                      name: move.accountName,
                  }),
            confirm: t('accounts.admin.move.refuse.confirm'),
        },
    };
    const shown = words[pending ?? 'refuse'];

    const refuseNow = actions.refuse ? (
        <Button
            variant="danger"
            className="mt-2 self-start"
            onClick={() => ask('refuse')}
        >
            {t('accounts.admin.move.denied.refuse')}
        </Button>
    ) : null;

    // Every fact that keeps the approval away, each in its own sentence.
    const blockers = expired
        ? [
              move.closesAt === null
                  ? t('accounts.admin.move.expired.title')
                  : t('accounts.admin.move.before.expired', {
                        when: format.dateTime(move.closesAt),
                    }),
          ]
        : [
              move.status === 'pending' &&
                  t('accounts.admin.move.before.check'),
              move.ownerWarnedAt === null &&
                  t('accounts.admin.move.before.warning'),
              // While the check is due, step 1 says this already.
              firstChecker &&
                  move.status === 'verified' &&
                  t('accounts.admin.move.first_checker'),
              move.needsAdmin &&
                  (move.otherClaims > 0
                      ? t('accounts.admin.move.before.admin_claims')
                      : move.earlier.lastObjectedAt !== null
                        ? t('accounts.admin.move.before.admin_objected', {
                              when: format.dateTime(
                                  move.earlier.lastObjectedAt,
                              ),
                          })
                        : t('accounts.admin.move.before.admin')),
              returns && t('accounts.admin.move.before.unlock'),
              move.status === 'verified' &&
                  !waiting &&
                  !viewerIsChecker &&
                  !firstChecker &&
                  (move.needsAdmin || returns) &&
                  t('accounts.admin.move.before.reload'),
          ].filter((line) => line !== false);

    return (
        <AdminPage
            title={t('accounts.admin.move.title')}
            description={t('accounts.admin.move.description')}
            back={{ href: actions.back, label: t('admin_common.back') }}
            dialog={dialog}
        >
            <div ref={failureBox} className="empty:hidden">
                {failure ? (
                    <Alert tone="danger" title={failure} announce />
                ) : null}
            </div>
            {move.objectedAt === null ? null : returns ? (
                <Alert
                    tone="danger"
                    title={t('accounts.admin.move.both_sides.title')}
                >
                    <p>
                        {t('accounts.admin.move.both_sides.body', {
                            when: format.dateTime(move.objectedAt),
                        })}
                    </p>
                    {open ? (
                        <p>{t('accounts.admin.move.both_sides.open')}</p>
                    ) : null}
                </Alert>
            ) : (
                <Alert
                    tone="danger"
                    title={t('accounts.admin.move.objected.title')}
                >
                    {t('accounts.admin.move.objected.body', {
                        when: format.dateTime(move.objectedAt),
                    })}
                </Alert>
            )}
            {open ? (
                <p className="text-body-strong text-text-primary">
                    {returns
                        ? t('accounts.admin.move.summary_return', {
                              name: move.accountName,
                              old: oldPhone,
                              new: newPhone,
                          })
                        : t('accounts.admin.move.summary', {
                              name: move.accountName,
                              old: oldPhone,
                              new: newPhone,
                          })}
                </p>
            ) : move.status === 'completed' ? (
                <p className="text-body text-text-primary">
                    {t('accounts.admin.move.closed.completed')}
                </p>
            ) : move.objectedAt === null || returns ? (
                <p className="text-body text-text-primary">
                    {t('accounts.admin.move.closed.rejected')}
                </p>
            ) : null}
            {expired ? (
                <Alert
                    tone="warning"
                    title={t('accounts.admin.move.expired.title')}
                >
                    {move.closesAt === null
                        ? null
                        : t('accounts.admin.move.expired.body', {
                              when: format.dateTime(move.closesAt),
                          })}
                </Alert>
            ) : null}
            {denied ? (
                <Alert
                    tone="danger"
                    title={t('accounts.admin.move.denied.title')}
                >
                    <div className="flex flex-col">
                        <p>{t('accounts.admin.move.denied.body')}</p>
                        {refuseNow}
                    </div>
                </Alert>
            ) : null}
            {returns && firstMove ? <BackStory first={firstMove} /> : null}
            {open ? <ReadFirst move={move} /> : null}
            {open && !expired && move.ownerWarnedAt === null ? (
                <Alert
                    tone="warning"
                    title={
                        returns
                            ? t('accounts.admin.move.warn.title_return')
                            : t('accounts.admin.move.warn.title')
                    }
                >
                    <div className="flex flex-col">
                        <p>{t('accounts.admin.move.warn.body')}</p>
                        {actions.warn ? (
                            <Button
                                className="mt-2 self-start"
                                loading={busy === 'warn'}
                                onClick={() => sendWarning(actions.warn ?? '')}
                            >
                                {t('accounts.admin.move.warn.send')}
                            </Button>
                        ) : null}
                    </div>
                </Alert>
            ) : null}
            {move.status === 'pending' && !expired ? (
                <AdminCard
                    title={t('accounts.admin.move.step1.title')}
                    description={
                        returns
                            ? t('accounts.admin.move.step1.body_return')
                            : t('accounts.admin.move.step1.body')
                    }
                >
                    {actions.numbers ? (
                        <NumbersForCalls
                            url={actions.numbers}
                            returns={returns}
                        />
                    ) : null}
                    {actions.check === null ? (
                        <Alert
                            tone="info"
                            title={
                                firstChecker
                                    ? t('accounts.admin.move.first_checker')
                                    : t('accounts.admin.move.check.not_open')
                            }
                        />
                    ) : (
                        <>
                            <Checkbox
                                label={
                                    returns
                                        ? t('accounts.admin.move.face_return')
                                        : t('accounts.admin.move.face')
                                }
                                hint={t('accounts.admin.move.face_hint')}
                                error={errors.face_matched}
                                checked={face}
                                onCheckedChange={(checked) =>
                                    setFace(checked === true)
                                }
                                required={!stops}
                            />
                            <RadioGroup
                                label={
                                    returns
                                        ? t('accounts.admin.move.answer_return')
                                        : t('accounts.admin.move.answer')
                                }
                                hint={
                                    returns
                                        ? t(
                                              'accounts.admin.move.answer_hint_return',
                                          )
                                        : t('accounts.admin.move.answer_hint')
                                }
                                error={errors.old_number_answer}
                                options={ANSWERS.map((value) => ({
                                    value,
                                    label: t(
                                        `accounts.admin.move.answer.${value}`,
                                    ),
                                }))}
                                value={said}
                                onChange={(answer) => {
                                    setSaid(answer);
                                    setErrors(({ note: noteError }) =>
                                        answer === 'does_not_know' && !returns
                                            ? {}
                                            : { note: noteError },
                                    );
                                }}
                                required
                            />
                            {stops ? (
                                <Alert
                                    tone="danger"
                                    title={t(
                                        'accounts.admin.move.denied.chosen',
                                    )}
                                >
                                    <div className="flex flex-col">
                                        <p>
                                            {t(
                                                'accounts.admin.move.denied.chosen_face',
                                            )}
                                        </p>
                                        <p>
                                            {t(
                                                'accounts.admin.move.denied.chosen_body',
                                            )}
                                        </p>
                                        {denied ? null : refuseNow}
                                    </div>
                                </Alert>
                            ) : null}
                            {stops ? null : (
                                <FormField
                                    label={t('accounts.admin.move.note')}
                                    hint={t('accounts.admin.move.note_hint', {
                                        min: NOTE.min,
                                    })}
                                    error={errors.note}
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
                            )}
                            <Button
                                variant={stops ? 'secondary' : 'primary'}
                                className="self-start"
                                onClick={startCheck}
                            >
                                {stops
                                    ? t('accounts.admin.move.answer.save')
                                    : t('accounts.admin.move.check.confirm')}
                            </Button>
                        </>
                    )}
                </AdminCard>
            ) : null}
            {move.status === 'verified' || (open && !expired) ? (
                <AdminCard
                    title={t('accounts.admin.move.step2.title')}
                    description={t('accounts.admin.move.step2.body')}
                >
                    {move.checkedByName === null ? null : (
                        <CheckFacts move={move} />
                    )}
                    {move.status === 'verified' && actions.numbers ? (
                        <NumbersForCalls
                            url={actions.numbers}
                            returns={returns}
                        />
                    ) : null}
                    {viewerIsChecker ? (
                        <Alert
                            tone="info"
                            title={t('accounts.admin.move.checker.title')}
                        >
                            {t('accounts.admin.move.checker.body')}
                        </Alert>
                    ) : null}
                    {approveUrl ? (
                        <>
                            {returns ? (
                                <Alert
                                    tone="warning"
                                    title={t(
                                        'accounts.admin.move.before.title_ready',
                                    )}
                                >
                                    {t('accounts.admin.move.before.unclear')}
                                </Alert>
                            ) : null}
                            <Button
                                className="self-start"
                                onClick={() => ask('approve')}
                            >
                                {words.approve.confirm}
                            </Button>
                        </>
                    ) : blockers.length > 0 || waiting ? (
                        <section className="flex flex-col gap-2">
                            {expired ? null : (
                                <h3 className="text-body-strong text-text-primary">
                                    {t('accounts.admin.move.before.title')}
                                </h3>
                            )}
                            <ul className="flex list-disc flex-col gap-1 pl-5 text-body text-text-primary">
                                {blockers.map((line) => (
                                    <li key={line}>{line}</li>
                                ))}
                                {waiting && move.approvableAt !== null ? (
                                    <li>
                                        <p>
                                            {t(
                                                'accounts.admin.move.approve.from',
                                                {
                                                    time: format.dateTime(
                                                        move.approvableAt,
                                                    ),
                                                },
                                            )}
                                        </p>
                                        <p className="text-text-secondary">
                                            {t(
                                                'accounts.admin.move.approve.reload',
                                            )}
                                        </p>
                                    </li>
                                ) : null}
                            </ul>
                        </section>
                    ) : null}
                </AdminCard>
            ) : null}
            {actions.refuse ? (
                <AdminCard
                    title={t('accounts.admin.move.refuse.card')}
                    description={t('accounts.admin.move.refuse.card_body')}
                >
                    <Button
                        variant="danger"
                        className="self-start"
                        onClick={() => ask('refuse')}
                    >
                        {t('accounts.admin.move.refuse.confirm')}
                    </Button>
                </AdminCard>
            ) : null}
            {firstMove ? (
                <FirstMoveCard first={firstMove} status={move.status} />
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
                    <Facts
                        rows={[
                            {
                                label: names.now,
                                value: oldPhone,
                                className: 'text-mono',
                            },
                            {
                                label: names.asks,
                                value: newPhone,
                                className: 'text-mono',
                            },
                            {
                                label: t('accounts.admin.moves.column.asked'),
                                value: format.dateTime(move.createdAt),
                            },
                            {
                                label: t('accounts.admin.move.fact.warned'),
                                value:
                                    move.ownerWarnedAt === null
                                        ? t(
                                              'accounts.admin.move.fact.not_warned',
                                          )
                                        : format.dateTime(move.ownerWarnedAt),
                            },
                            ...(move.closesAt === null
                                ? []
                                : [
                                      {
                                          label: t(
                                              'accounts.admin.move.fact.closes',
                                          ),
                                          value: format.dateTime(move.closesAt),
                                      },
                                  ]),
                            {
                                label: t('accounts.admin.move.typed_name'),
                                value: (
                                    <MatchBadge matched={move.nameMatched} />
                                ),
                            },
                            {
                                label: t(
                                    'accounts.admin.move.typed_birth_date',
                                ),
                                value: (
                                    <MatchBadge
                                        matched={move.birthDateMatched}
                                    />
                                ),
                            },
                        ]}
                    />
                    <p className="text-small text-text-secondary">
                        {t('accounts.admin.move.typed_note')}
                    </p>
                </AdminCard>
                <AdminCard
                    title={t('accounts.admin.move.evidence.title')}
                    description={t('accounts.admin.move.evidence.logged')}
                >
                    <EvidenceLinks evidence={move.evidence} />
                    {move.evidence.length > 0 ? (
                        <p className="text-small text-text-secondary">
                            {t('accounts.admin.move.evidence.link_life')}
                        </p>
                    ) : null}
                </AdminCard>
            </div>
            {open ? null : (
                <AdminCard title={t('accounts.admin.move.trail.title')}>
                    <CheckFacts move={move} />
                    <Facts
                        rows={[
                            {
                                label: t(
                                    'accounts.admin.move.trail.approved_by',
                                ),
                                value:
                                    move.approvedByName === null
                                        ? t('accounts.admin.move.trail.not_yet')
                                        : move.approvedAt === null
                                          ? move.approvedByName
                                          : t('admin_common.who_when', {
                                                who: move.approvedByName,
                                                when: format.dateTime(
                                                    move.approvedAt,
                                                ),
                                            }),
                            },
                            ...(move.completedAt === null
                                ? []
                                : [
                                      {
                                          label: t(
                                              'accounts.admin.move.trail.completed',
                                          ),
                                          value: format.dateTime(
                                              move.completedAt,
                                          ),
                                      },
                                  ]),
                        ]}
                    />
                </AdminCard>
            )}
            <ConfirmDialog
                open={pending !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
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
                    hint: t('admin_common.reason.hint_no_name'),
                }}
                busy={busy !== null}
                onConfirm={decide}
            >
                {shown.more ? <p>{shown.more}</p> : null}
            </ConfirmDialog>
        </AdminPage>
    );
}
