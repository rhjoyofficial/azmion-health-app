// The doctor writes, checks and signs the prescription of one consult (plan-WP-17). HEALTH DATA: the title of the tab is one fixed word,
// and what is not saved lives in the memory of this page only.
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { LeaveGuard, useUnsaved } from '@/kit/booking/leave-guard';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { EndWithout, SignedCard } from '@/kit/rx/end-parts';
import { FactsCard } from '@/kit/rx/facts-card';
import { Findings } from '@/kit/rx/findings';
import { LineEditor } from '@/kit/rx/line-editor';
import { MedicinePicker } from '@/kit/rx/medicine-picker';
import { readWhole } from '@/kit/rx/new-line';
import { SaveBar } from '@/kit/rx/save-bar';
import { SignCard } from '@/kit/rx/sign-card';
import { emptyCheck, useRxDraft } from '@/kit/rx/use-rx-draft';
import type { RxDraftHook } from '@/kit/rx/use-rx-draft';
import type {
    RxLine,
    RxTest,
    RxWritingPage,
} from '@/types/prescriptions-pages';

export default function WritePrescription(props: RxWritingPage) {
    const { t } = useI18n();
    // A new round: the page starts again from what the server says, for example after a signature.
    const [round, setRound] = useState(0);
    const again = useCallback(
        () =>
            router.reload({
                onSuccess: () => setRound((number) => number + 1),
            }),
        [],
    );
    const { consult, patient, signed, draft, refusal } = props;
    const isWriting = refusal === null;

    return (
        <AuthWorkArea
            surface="console"
            title={t('rx_page.title')}
            activeKey="bookings"
        >
            <Head title={t('rx_page.title')} />
            <LeaveGuard
                words={{
                    title: t('rx_page.leave.title'),
                    stay: t('rx_page.leave.stay'),
                    go: t('rx_page.leave.go'),
                    lost: () => t('rx_page.leave.lost'),
                }}
            >
                <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                    <Link
                        href={props.actions.back}
                        className="inline-flex min-h-touch items-center gap-2 self-start text-label text-text-link underline-offset-4 hover:underline"
                    >
                        <ArrowLeft aria-hidden className="size-4" />
                        {t('rx_page.back')}
                    </Link>
                    <header className="flex flex-col gap-2">
                        <h2 className="text-h2 wrap-anywhere text-text-primary">
                            {patient.name}
                        </h2>
                        <p className="text-body text-text-primary">
                            {[
                                patient.age === null
                                    ? null
                                    : t('rx_page.words.age', {
                                          n: patient.age,
                                      }),
                                patient.sex === null
                                    ? null
                                    : t(
                                          `booking_office.own.sex.${patient.sex}`,
                                      ),
                            ]
                                .filter(Boolean)
                                .join(', ')}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <Badge tone="neutral">
                                {t(`booking.mode.${consult.mode}`)}
                            </Badge>
                            <Badge tone="neutral">
                                {t(`booking.label.${consult.label}`)}
                            </Badge>
                        </div>
                    </header>
                    {signed === null ? null : (
                        <SignedCard
                            signed={signed}
                            isChanging={draft !== null && isWriting}
                            mayChange={refusal === 'signed'}
                            minLength={props.reasonMinChars}
                            onDone={again}
                        />
                    )}
                    {refusal === null || refusal === 'signed' ? null : (
                        <Alert
                            tone="info"
                            title={t(`rx_page.refusal.${refusal}`)}
                        />
                    )}
                    {isWriting ? (
                        <Writing key={round} page={props} onAgain={again} />
                    ) : null}
                </div>
            </LeaveGuard>
        </AuthWorkArea>
    );
}

function Writing({
    page,
    onAgain,
}: {
    page: RxWritingPage;
    onAgain: () => void;
}) {
    const { t } = useI18n();
    const { patient, actions, choices, officePhone, consult } = page;
    const draft = useRxDraft(page.draft, actions.save);
    const { input, saved, state, change, save } = draft;
    const check = saved?.check ?? emptyCheck;
    const [openLine, setOpenLine] = useState<RxLine | null>(null);

    useUnsaved('words', state.is !== 'saved' || openLine !== null);

    // The answers decide what is asked: under 12 the weight, between two ages pregnancy.
    const savedAge = state.is === 'saved' ? input.facts.age_years : undefined;
    const knownAge = useRef(input.facts.age_years);
    useEffect(() => {
        if (savedAge !== undefined && savedAge !== knownAge.current) {
            knownAge.current = savedAge;
            router.reload({ only: ['patient'] });
        }
    }, [savedAge]);

    const nameOf = (key: string) =>
        input.lines.find((line) => line.key === key)?.name ?? null;

    return (
        <>
            {/* It stays under the top bar of the console, which is one line high on a wide screen and two on a phone. */}
            <div className="sticky top-16 z-5 max-h-[70dvh] overflow-y-auto bg-surface-page py-2 max-md:top-22">
                <SaveBar
                    state={state}
                    saved={saved}
                    input={input}
                    onTry={() => void save()}
                    onLoadAgain={onAgain}
                />
            </div>
            <AdminCard title={t('rx_page.facts.title')}>
                <FactsCard
                    patient={patient}
                    facts={input.facts}
                    allergyUrl={actions.allergy}
                    onChange={(facts) => change((now) => ({ ...now, facts }))}
                    onProfileChanged={() =>
                        router.reload({ only: ['patient'] })
                    }
                />
            </AdminCard>
            <AdminCard>
                <FormField label={t('rx_page.diagnosis')} required>
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={2}
                            maxLength={500}
                            value={input.diagnosis}
                            onChange={(event) => {
                                const diagnosis = event.target.value;
                                change((now) => ({ ...now, diagnosis }));
                            }}
                        />
                    )}
                </FormField>
            </AdminCard>
            <AdminCard title={t('rx_page.lines.title')}>
                <Lines
                    draft={draft}
                    open={openLine}
                    onOpen={setOpenLine}
                    page={{ patient, choices, officePhone, actions }}
                />
            </AdminCard>
            {saved === null ? null : (
                <AdminCard title={t('rx_page.check.title')}>
                    <Findings
                        check={check}
                        answers={input.answers}
                        nameOf={nameOf}
                        onAnswer={(key, answer) =>
                            change(({ answers, ...now }) => {
                                const { [key]: _, ...others } = answers;

                                return {
                                    ...now,
                                    answers:
                                        answer === undefined
                                            ? others
                                            : { ...others, [key]: answer },
                                };
                            })
                        }
                        onAddAdvice={
                            input.adviceBn.includes(
                                t('rx_page.advice.do_not_stop_bn'),
                            )
                                ? null
                                : () =>
                                      change((now) => ({
                                          ...now,
                                          adviceBn: joined(
                                              now.adviceBn,
                                              t(
                                                  'rx_page.advice.do_not_stop_bn',
                                              ),
                                          ),
                                          adviceEn: joined(
                                              now.adviceEn,
                                              t(
                                                  'rx_page.advice.do_not_stop_en',
                                              ),
                                          ),
                                      }))
                        }
                    />
                </AdminCard>
            )}
            <AdminCard title={t('rx_page.tests.title')}>
                <Tests
                    tests={input.tests}
                    onChange={(tests) => change((now) => ({ ...now, tests }))}
                />
            </AdminCard>
            <AdminCard title={t('rx_page.advice.title')}>
                <AdviceFields draft={draft} />
            </AdminCard>
            {saved === null ? null : (
                <AdminCard title={t('rx_page.sign.title')}>
                    {openLine === null ? (
                        <SignCard
                            saved={saved}
                            isSaved={state.is === 'saved'}
                            save={save}
                            page={page}
                            onSigned={onAgain}
                        />
                    ) : (
                        <p className="text-body text-text-primary">
                            {t('rx_page.sign.line_open')}
                        </p>
                    )}
                </AdminCard>
            )}
            {consult.status === 'ended' ? (
                <AdminCard title={t('rx_page.end.title')}>
                    <EndWithout
                        page={page}
                        hasDraft={saved !== null}
                        onDone={onAgain}
                    />
                </AdminCard>
            ) : null}
        </>
    );
}

const joined = (words: string, more: string) =>
    [words.trim(), more].filter(Boolean).join('\n');

function Lines({
    draft: { input, change },
    open,
    onOpen,
    page,
}: {
    draft: RxDraftHook;
    /** The line in the editor; it is not in the draft until it is whole. */
    open: RxLine | null;
    onOpen: (line: RxLine | null) => void;
    page: Pick<
        RxWritingPage,
        'patient' | 'choices' | 'officePhone' | 'actions'
    >;
}) {
    const { t, locale } = useI18n();
    const { lines } = input;
    const at = lines.findIndex((line) => line.key === open?.key);
    const editor =
        open === null ? null : (
            <LineEditor
                key={open.key}
                line={open}
                before={lines
                    .slice(0, at === -1 ? undefined : at)
                    .filter((one) => hasSameContents(one, open))
                    // One line goes on from one other.
                    .filter(
                        (one) =>
                            !lines.some(
                                (other) =>
                                    other.key !== open.key &&
                                    other.continuesKey === one.key,
                            ),
                    )}
                kinds={page.choices.kinds}
                units={page.choices.units}
                papers={page.patient.papers}
                weightKg={
                    page.patient.asked.weight ? input.facts.weight.kg : null
                }
                onCancel={() => onOpen(null)}
                onDone={(line) => {
                    onOpen(null);
                    change((now) => ({
                        ...now,
                        lines: now.lines.some((one) => one.key === line.key)
                            ? now.lines.map((one) =>
                                  one.key === line.key ? line : one,
                              )
                            : [...now.lines, line],
                    }));
                }}
            />
        );

    return (
        <div className="flex flex-col gap-5">
            {lines.length === 0 ? null : (
                <ol className="flex flex-col gap-4">
                    {lines.map((line, index) => (
                        <li
                            key={line.key}
                            className="flex flex-col gap-3 border-b border-border-default pb-4"
                        >
                            {line.key === open?.key ? (
                                editor
                            ) : (
                                <>
                                    <div className="flex flex-col gap-1">
                                        <p className="text-label text-text-secondary">
                                            {t('rx_page.lines.number', {
                                                n: index + 1,
                                            })}
                                        </p>
                                        <p className="text-body-strong wrap-anywhere text-text-primary">
                                            {line.contents
                                                .map((one) => one.name)
                                                .join(' + ')}
                                        </p>
                                        <p className="text-body wrap-anywhere text-text-secondary">
                                            {[
                                                line.name,
                                                line.strength,
                                                line.medicineId === null
                                                    ? t('rx_page.words.typed')
                                                    : null,
                                            ]
                                                .filter(Boolean)
                                                .join(', ')}
                                        </p>
                                        <p className="text-body text-text-primary">
                                            {line.sentence?.[locale] ??
                                                t('rx_page.lines.sentence')}
                                        </p>
                                        {line.ownWords === null ? null : (
                                            <p className="text-body wrap-anywhere text-text-primary">
                                                {line.ownWords}
                                            </p>
                                        )}
                                    </div>
                                    <div className="flex flex-wrap gap-3">
                                        <Button
                                            variant="secondary"
                                            size="sm"
                                            disabled={open !== null}
                                            aria-label={t(
                                                'rx_page.lines.edit',
                                                { name: line.name },
                                            )}
                                            onClick={() => onOpen(line)}
                                        >
                                            {t('rx_page.lines.change')}
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            disabled={open !== null}
                                            aria-label={t(
                                                'rx_page.lines.remove',
                                                { name: line.name },
                                            )}
                                            onClick={() =>
                                                change((now) =>
                                                    without(now, line),
                                                )
                                            }
                                        >
                                            {t('rx_page.lines.take_out')}
                                        </Button>
                                    </div>
                                </>
                            )}
                        </li>
                    ))}
                </ol>
            )}
            {open === null ? (
                <MedicinePicker
                    searchUrl={page.actions.search}
                    officePhone={page.officePhone}
                    onTake={onOpen}
                />
            ) : at === -1 ? (
                editor
            ) : null}
        </div>
    );
}

const contentsOf = (line: RxLine) =>
    line.contents
        .map((one) => one.id)
        .sort()
        .join();

const hasSameContents = (a: RxLine, b: RxLine) =>
    contentsOf(a) === contentsOf(b);

/** Without this line. A line that went on from it is a course of its own then. */
function without(
    input: RxDraftHook['input'],
    line: RxLine,
): RxDraftHook['input'] {
    return {
        ...input,
        lines: input.lines
            .filter((one) => one.key !== line.key)
            .map((one) =>
                one.continuesKey === line.key
                    ? { ...one, continuesKey: null, sentence: null }
                    : one,
            ),
    };
}

function Tests({
    tests,
    onChange,
}: {
    tests: RxTest[];
    onChange: (tests: RxTest[]) => void;
}) {
    const { t } = useI18n();
    const [name, setName] = useState('');
    const [note, setNote] = useState('');

    return (
        <div className="flex flex-col gap-4">
            {tests.length === 0 ? null : (
                <ul className="flex flex-col gap-2">
                    {tests.map((test, index) => (
                        <li
                            key={index}
                            className="flex flex-wrap items-center justify-between gap-2 text-body text-text-primary"
                        >
                            <span className="wrap-anywhere">
                                {[test.name, test.note]
                                    .filter(Boolean)
                                    .join(': ')}
                            </span>
                            <Button
                                variant="ghost"
                                size="sm"
                                aria-label={t('rx_page.lines.remove', {
                                    name: test.name,
                                })}
                                onClick={() =>
                                    onChange(
                                        tests.filter((_, at) => at !== index),
                                    )
                                }
                            >
                                {t('rx_page.lines.take_out')}
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
            {tests.length >= 20 ? null : (
                <div className="grid items-end gap-3 sm:grid-cols-[1fr_1fr_auto]">
                    <FormField label={t('rx_page.tests.name')}>
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={120}
                                value={name}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField label={t('rx_page.tests.note')} optional>
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={200}
                                value={note}
                                onChange={(event) =>
                                    setNote(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        variant="secondary"
                        disabled={name.trim() === ''}
                        onClick={() => {
                            onChange([
                                ...tests,
                                {
                                    name: name.trim(),
                                    note: note.trim() || null,
                                },
                            ]);
                            setName('');
                            setNote('');
                        }}
                    >
                        {t('rx_page.tests.add')}
                    </Button>
                </div>
            )}
        </div>
    );
}

function AdviceFields({ draft: { input, change } }: { draft: RxDraftHook }) {
    const { t } = useI18n();
    const [visit, setVisit] = useState(
        input.followUpAfterDays === null ? '' : String(input.followUpAfterDays),
    );
    const isNumber = visit.trim() === '' || readWhole(visit) !== null;

    return (
        <div className="flex flex-col gap-4">
            {(['adviceBn', 'adviceEn'] as const).map((field) => (
                <FormField
                    key={field}
                    label={t(`rx_page.advice.${field}`)}
                    optional
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={3}
                            maxLength={2000}
                            value={input[field]}
                            onChange={(event) => {
                                const words = event.target.value;
                                change((now) => ({ ...now, [field]: words }));
                            }}
                        />
                    )}
                </FormField>
            ))}
            <FormField
                label={t('rx_page.follow_up.after')}
                hint={t('rx_page.follow_up.hint')}
                error={
                    isNumber ? undefined : t('rx_page.need.amount_unreadable')
                }
                optional
            >
                {(control) => (
                    <TextInput
                        {...control}
                        inputMode="numeric"
                        maxLength={3}
                        value={visit}
                        onChange={(event) => {
                            const followUpAfterDays = readWhole(
                                event.target.value,
                            );
                            setVisit(event.target.value);
                            change((now) => ({ ...now, followUpAfterDays }));
                        }}
                    />
                )}
            </FormField>
        </div>
    );
}
