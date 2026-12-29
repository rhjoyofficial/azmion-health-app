// ScheduleEditor: the weekly plan of a doctor with everything around it, the same for the doctor (DC-17) and for staff
// (the tab of AD-12): the consults that stand outside the hours, the week, the save, and the days off.
//
// What the person edits is ONE snapshot: the version, the plan it was read with, the day and the blocks. They change
// together or not at all, so a save can never carry a new version with old values: a plan that somebody else changed
// meanwhile is refused by the server instead of written over.
import { usePage } from '@inertiajs/react';
import { CalendarPlus, Plus } from 'lucide-react';
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { sendAction } from '@/kit/auth/step-up-dialog';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { unlessExpired } from '@/kit/data/stale-write';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    IsoDay,
    PlanBlock,
    PlanException,
    SchedulePreviewAnswer,
    WeeklyPlan,
} from '@/types/doctors-pages';
import { BlockSheet } from './block-sheet';
import { ExceptionList } from './exception-list';
import { ExceptionSheet } from './exception-sheet';
import { KeptByCause } from './kept-consults';
import {
    WEEK,
    blocksOn,
    clockText,
    consultsIn,
    laterStart,
    planBody,
    samePlan,
    sorted,
    spanText,
    weekdayName,
} from './plan';
import type { BlockDraft } from './plan';
import { SlotPreview } from './slot-preview';
import { TimeBlock } from './time-block';
import { WeekGrid } from './week-grid';

type Snapshot = {
    version: number;
    /** The plan as the server gave it with this version. */
    read: PlanBlock[];
    day: IsoDay;
    blocks: BlockDraft[];
};

/** What the dialog asks about: exactly this is sent, whatever happens on the page behind it. */
type Pending = {
    version: number;
    day: IsoDay;
    blocks: BlockDraft[];
    preview: SchedulePreviewAnswer | null;
};

function snapshotOf(plan: WeeklyPlan, day: IsoDay): Snapshot {
    return {
        version: plan.version,
        read: plan.blocks,
        day,
        blocks: blocksOn(plan.blocks, day),
    };
}

export function ScheduleEditor({
    plan,
    actions,
    isStaff = false,
    run = sendAction,
}: {
    plan: WeeklyPlan;
    actions: { preview?: string; save: string; addException: string };
    /** Staff change the calendar of somebody else: every write asks for a reason. */
    isStaff?: boolean;
    run?: RunAction;
}) {
    const { t, locale, digits } = useI18n();
    // The save was refused because the plan changed elsewhere: the page is the new one already, and what was typed is gone.
    const isStale = usePage().props.errors?.stale_write !== undefined;
    const [snapshot, setSnapshot] = useState(() =>
        snapshotOf(plan, plan.effectiveFrom.first),
    );
    const [seenPlan, setSeenPlan] = useState(plan);
    // What the box "effective from" says about a day it can not read. The snapshot keeps the last good day, which must not be
    // saved behind the back of who typed the other one.
    const [dayProblem, setDayProblem] = useState<string | null>(null);
    const [editing, setEditing] = useState<{
        block: BlockDraft;
        index: number | null;
    } | null>(null);
    const [pending, setPending] = useState<Pending | null>(null);
    const [adding, setAdding] = useState(false);
    const [removing, setRemoving] = useState<PlanException | null>(null);
    const [busy, setBusy] = useState<'preview' | 'send' | null>(null);
    const [planErrors, setPlanErrors] = useState<Record<string, string>>({});
    const [removeErrors, setRemoveErrors] = useState<Record<string, string>>(
        {},
    );
    const [entryErrors, setEntryErrors] = useState<Record<string, string>>({});
    const daysId = useId();

    const { specialities } = plan;
    const isChanged = !samePlan(
        snapshot.blocks,
        blocksOn(snapshot.read, snapshot.day),
        specialities,
    );

    // A new plan came from the server (a save, a day off, a reload). It is taken over when nothing typed would be lost:
    // the form is unchanged, or says what the new plan says, or the weekly hours are the ones it was read with.
    if (seenPlan !== plan) {
        setSeenPlan(plan);
        const day =
            snapshot.day < plan.effectiveFrom.first ||
            snapshot.day > plan.effectiveFrom.last
                ? plan.effectiveFrom.first
                : snapshot.day;
        const fresh = snapshotOf(plan, day);
        const takeOver = (next: Snapshot) => {
            setSnapshot(next);

            // Another day replaces the text of the box.
            if (next.day !== snapshot.day) {
                setDayProblem(null);
            }
        };

        if (
            !isChanged ||
            samePlan(snapshot.blocks, fresh.blocks, specialities)
        ) {
            takeOver(fresh);
        } else if (
            JSON.stringify(snapshot.read) === JSON.stringify(plan.blocks)
        ) {
            takeOver({ ...fresh, blocks: snapshot.blocks });
        }
    }

    const isBehind = snapshot.version !== plan.version;
    const later = laterStart(snapshot.read, snapshot.day);
    const isFull = snapshot.blocks.length >= plan.maxBlocks;
    const { effective_from: dayError, ...otherErrors } = planErrors;
    const refused = [...new Set(Object.values(otherErrors))].filter(Boolean);

    /** No speciality means the main one, which comes first in the list. */
    const isSwitchedOff = (block: BlockDraft) =>
        (block.specialityId === null
            ? specialities[0]
            : specialities.find((one) => one.id === block.specialityId)
        )?.isActive === false;

    const setBlocks = (blocks: BlockDraft[]) => {
        setPlanErrors({});
        setSnapshot({ ...snapshot, blocks: sorted(blocks) });
    };

    const askToSave = async () => {
        const asked = {
            version: snapshot.version,
            day: snapshot.day,
            blocks: snapshot.blocks,
        };
        setPlanErrors({});

        if (actions.preview === undefined) {
            setPending({ ...asked, preview: null });

            return;
        }

        setBusy('preview');
        const answer = await requestJson<SchedulePreviewAnswer>(
            actions.preview,
            { body: planBody(asked.day, asked.blocks) },
        );
        setBusy(null);

        if (answer.ok) {
            setPending({ ...asked, preview: answer.data });
        } else if (Object.keys(answer.errors).length > 0) {
            setPlanErrors(answer.errors);
        } else {
            setPlanErrors({
                form:
                    answer.status === 409 && answer.message !== null
                        ? answer.message
                        : t('schedule.preview.failed'),
            });
        }
    };

    const save = (reason?: string) => {
        if (pending === null) {
            return;
        }

        setBusy('send');
        run(
            {
                method: 'put',
                url: actions.save,
                data: {
                    ...planBody(pending.day, pending.blocks),
                    version: pending.version,
                    ...(isStaff ? { reason } : {}),
                },
            },
            {
                // Without a decision the window stays, with the reason that was typed.
                onSuccess: () => setPending(null),
                onError: unlessExpired((errors) => {
                    setPlanErrors(errors);
                    setPending(null);
                }),
                onDeferred: () => {
                    setBusy(null);
                    setPending(null);
                },
                onFinish: () => setBusy(null),
            },
        );
    };

    const addEntry = (body: Record<string, unknown>) => {
        setBusy('send');
        setEntryErrors({});
        run(
            { method: 'post', url: actions.addException, data: body },
            {
                onError: (errors) => setEntryErrors(errors),
                onSuccess: () => setAdding(false),
                onDeferred: () => setBusy(null),
                onFinish: () => setBusy(null),
            },
        );
    };

    const removeEntry = (reason?: string) => {
        if (!removing?.removeUrl) {
            return;
        }

        setBusy('send');
        setRemoveErrors({});
        run(
            {
                method: 'delete',
                url: removing.removeUrl,
                data: isStaff ? { reason } : {},
            },
            {
                onSuccess: () => setRemoving(null),
                onError: unlessExpired((errors) => {
                    setRemoveErrors(errors);
                    setRemoving(null);
                }),
                onDeferred: () => {
                    setBusy(null);
                    setRemoving(null);
                },
                onFinish: () => setBusy(null),
            },
        );
    };

    const reasonRequired = isStaff
        ? {
              minLength: 1,
              maxLength: 500,
              label: t('schedule.field.reason'),
          }
        : undefined;

    return (
        <div className="flex flex-col gap-6">
            {isStale ? (
                <Alert tone="danger" title={t('schedule.stale.title')} announce>
                    {t('schedule.stale.body')}
                </Alert>
            ) : null}
            {plan.keptConsults.length > 0 ? (
                <Alert
                    tone="warning"
                    title={t('schedule.kept.title', {
                        count: plan.keptConsults.length,
                    })}
                >
                    <KeptByCause
                        consults={plan.keptConsults}
                        isStaff={isStaff}
                    />
                </Alert>
            ) : null}

            <Card
                title={t('schedule.week.title')}
                note={t('schedule.week.note')}
            >
                <FormField
                    label={t('schedule.field.effective_from')}
                    hint={t('schedule.week.from_hint')}
                    error={dayProblem ?? dayError}
                    required
                    className="max-w-80"
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            min={plan.effectiveFrom.first}
                            max={plan.effectiveFrom.last}
                            today={plan.effectiveFrom.first}
                            value={snapshot.day}
                            onValueChange={({ value, error }) => {
                                if (value === null) {
                                    setDayProblem(error ?? t('forms.required'));

                                    return;
                                }

                                setDayProblem(null);
                                setPlanErrors({});
                                setSnapshot({
                                    ...snapshot,
                                    day: value,
                                    blocks: isChanged
                                        ? snapshot.blocks
                                        : blocksOn(snapshot.read, value),
                                });
                            }}
                        />
                    )}
                </FormField>
                {later === null ? null : (
                    <Alert
                        tone="info"
                        title={t('schedule.week.later', {
                            day: formatDate(`${later}T00:00:00+06:00`, {
                                digits,
                            }),
                        })}
                    >
                        <p>{t('schedule.week.later_note')}</p>
                    </Alert>
                )}
                {isBehind ? (
                    <Alert
                        tone="warning"
                        announce
                        title={t('schedule.week.behind')}
                    >
                        <p>{t('schedule.week.behind_note')}</p>
                        <Button
                            variant="secondary"
                            size="sm"
                            className="mt-2"
                            onClick={() => {
                                setPlanErrors({});
                                setSnapshot(snapshotOf(plan, snapshot.day));
                            }}
                        >
                            {t('schedule.week.load')}
                        </Button>
                    </Alert>
                ) : null}
                <WeekGrid
                    label={t('schedule.field.blocks')}
                    empty={t('schedule.week.day_off')}
                    days={WEEK.map((weekday) => ({
                        key: String(weekday),
                        name: weekdayName(t, weekday),
                        blocks: snapshot.blocks.flatMap((block, index) =>
                            block.weekday === weekday
                                ? [
                                      {
                                          key: block.start,
                                          content: (
                                              <TimeBlock
                                                  times={t('schedule.range', {
                                                      from: clockText(
                                                          block.start,
                                                          digits,
                                                      ),
                                                      to: clockText(
                                                          block.end,
                                                          digits,
                                                      ),
                                                  })}
                                                  details={
                                                      <>
                                                          <span>
                                                              {t(
                                                                  'schedule.block.consults',
                                                                  {
                                                                      count: consultsIn(
                                                                          block,
                                                                      ),
                                                                      minutes:
                                                                          block.slotMinutes,
                                                                  },
                                                              )}
                                                          </span>
                                                          <span>
                                                              {block.modes
                                                                  .map((mode) =>
                                                                      t(
                                                                          `schedule.mode.${mode}`,
                                                                      ),
                                                                  )
                                                                  .join(', ')}
                                                          </span>
                                                          {block.specialityId ===
                                                              null ||
                                                          specialities.length <
                                                              2 ? null : (
                                                              <span>
                                                                  {
                                                                      specialities.find(
                                                                          (
                                                                              one,
                                                                          ) =>
                                                                              one.id ===
                                                                              block.specialityId,
                                                                      )?.name[
                                                                          locale
                                                                      ]
                                                                  }
                                                              </span>
                                                          )}
                                                          {isSwitchedOff(
                                                              block,
                                                          ) ? (
                                                              <span className="text-text-danger">
                                                                  {t(
                                                                      'schedule.block.switched_off',
                                                                  )}
                                                              </span>
                                                          ) : null}
                                                      </>
                                                  }
                                                  openLabel={t(
                                                      'schedule.block.open',
                                                  )}
                                                  onOpen={() =>
                                                      setEditing({
                                                          block,
                                                          index,
                                                      })
                                                  }
                                              />
                                          ),
                                      },
                                  ]
                                : [],
                        ),
                        action: isFull ? undefined : (
                            <Button
                                variant="ghost"
                                size="sm"
                                icon={Plus}
                                aria-label={t('schedule.block.add_on', {
                                    day: weekdayName(t, weekday),
                                })}
                                onClick={() =>
                                    setEditing({
                                        block: {
                                            weekday,
                                            start: '09:00',
                                            end: '13:00',
                                            slotMinutes:
                                                plan.defaultSlotMinutes,
                                            modes: ['video', 'audio'],
                                            specialityId: null,
                                        },
                                        index: null,
                                    })
                                }
                            >
                                {t('schedule.block.add')}
                            </Button>
                        ),
                    }))}
                />
                {isFull ? (
                    <p className="text-body text-text-secondary">
                        {t('schedule.week.full', { n: plan.maxBlocks })}
                    </p>
                ) : null}
                {refused.length > 0 ? (
                    <Alert
                        tone="danger"
                        announce
                        title={t('schedule.save.refused')}
                    >
                        {refused.map((words) => (
                            <p key={words}>{words}</p>
                        ))}
                    </Alert>
                ) : null}
                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        loading={busy === 'preview'}
                        disabled={
                            dayProblem !== null ||
                            (!isChanged && later === null)
                        }
                        aria-describedby={daysId}
                        onClick={() => void askToSave()}
                    >
                        {t('schedule.save.button')}
                    </Button>
                    {isChanged ? (
                        <Button
                            variant="ghost"
                            disabled={busy !== null}
                            onClick={() => {
                                setPlanErrors({});
                                setSnapshot(snapshotOf(plan, snapshot.day));
                            }}
                        >
                            {t('schedule.save.undo')}
                        </Button>
                    ) : null}
                    <p
                        id={daysId}
                        role="status"
                        className="text-caption-regular text-text-secondary"
                    >
                        {t(
                            isChanged
                                ? 'schedule.save.not_saved'
                                : isStale
                                  ? 'schedule.stale.status'
                                  : 'schedule.save.nothing',
                        )}
                    </p>
                </div>
            </Card>

            <Card
                title={t('schedule.exceptions.title')}
                note={t('schedule.exceptions.note')}
                action={
                    <Button
                        variant="secondary"
                        icon={CalendarPlus}
                        onClick={() => {
                            setEntryErrors({});
                            setAdding(true);
                        }}
                    >
                        {t('schedule.exceptions.add')}
                    </Button>
                }
            >
                {Object.keys(removeErrors).length > 0 ? (
                    <Alert
                        tone="danger"
                        announce
                        title={t('schedule.save.refused')}
                    >
                        {Object.values(removeErrors).join(' ')}
                    </Alert>
                ) : null}
                <ExceptionList
                    exceptions={plan.exceptions}
                    specialities={specialities}
                    onRemove={setRemoving}
                />
            </Card>

            {editing ? (
                <BlockSheet
                    key={`${editing.block.weekday}-${editing.index ?? 'new'}`}
                    block={editing.block}
                    isNew={editing.index === null}
                    others={snapshot.blocks.filter(
                        (_, index) => index !== editing.index,
                    )}
                    specialities={specialities}
                    onDone={(blocks) => {
                        setBlocks([
                            ...snapshot.blocks.filter(
                                (_, index) => index !== editing.index,
                            ),
                            ...blocks,
                        ]);
                        setEditing(null);
                    }}
                    onRemove={() => {
                        setBlocks(
                            snapshot.blocks.filter(
                                (_, index) => index !== editing.index,
                            ),
                        );
                        setEditing(null);
                    }}
                    onClose={() => setEditing(null)}
                />
            ) : null}

            {adding ? (
                <ExceptionSheet
                    firstDay={plan.effectiveFrom.first}
                    defaultMinutes={plan.defaultSlotMinutes}
                    specialities={specialities}
                    isStaff={isStaff}
                    busy={busy === 'send'}
                    errors={entryErrors}
                    onSend={addEntry}
                    onClose={() => setAdding(false)}
                />
            ) : null}

            <ConfirmDialog
                open={pending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPending(null);
                    }
                }}
                title={t('schedule.save.title')}
                description={t('schedule.save.from', {
                    day: formatDate(
                        `${pending?.day ?? snapshot.day}T00:00:00+06:00`,
                        { digits },
                    ),
                })}
                confirmLabel={t('schedule.save.confirm')}
                busy={busy === 'send'}
                reasonRequired={reasonRequired}
                onConfirm={save}
            >
                {pending?.preview ? (
                    <SlotPreview answer={pending.preview} />
                ) : (
                    <p>{t('schedule.save.staff_note')}</p>
                )}
            </ConfirmDialog>

            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setRemoving(null);
                    }
                }}
                tone="danger"
                title={t('schedule.exceptions.remove_title')}
                description={
                    removing
                        ? t('schedule.exceptions.remove_of', {
                              kind: t(`schedule.kind.${removing.kind}`),
                              span: spanText(
                                  t,
                                  digits,
                                  removing.startsAt,
                                  removing.endsAt,
                              ),
                          })
                        : undefined
                }
                confirmLabel={t('schedule.exceptions.remove')}
                busy={busy === 'send'}
                reasonRequired={reasonRequired}
                onConfirm={removeEntry}
            >
                <p>
                    {t(
                        removing?.kind === 'extra_hours'
                            ? 'schedule.exceptions.remove_extra'
                            : 'schedule.exceptions.remove_note',
                    )}
                </p>
            </ConfirmDialog>
        </div>
    );
}

function Card({
    title,
    note,
    action,
    children,
}: {
    title: string;
    note: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 flex-1 basis-60 flex-col gap-1">
                    <h2 className="text-h2 text-text-primary">{title}</h2>
                    <p className="text-body text-text-secondary">{note}</p>
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}
