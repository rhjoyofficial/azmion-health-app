// "Use my templates" and "Save as a template" of the workspace (plan-WP-19 decision 10). What is taken goes into the draft of the page;
// the server checks every line of it as if it was typed. The list is asked for when it is opened, and lives in this page only.
import { useCallback, useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { RxShelf } from '@/kit/rx/writing';
import type {
    WorkNoteWords,
    WorkShelf,
    WorkTakenTemplate,
    WorkTemplate,
    WorkTemplateKind,
} from '@/types/work-pages';
import { bodyFor, lineOf, marksOf, withTemplate } from './shelf-lines';
import { isSameNote } from './use-notes';

export type ShelfUrls = { templates: string; favourites: string };

type Tools = Parameters<RxShelf>[0];
type Said = { tone: 'success' | 'warning' | 'danger'; words: string };

const EMPTY: WorkNoteWords = {
    subjective: '',
    objective: '',
    assessment: '',
    plan: '',
};

/** Above the medicines of a prescription. */
export function PrescriptionShelf({
    input,
    change,
    onLine,
    urls,
}: Tools & { urls: ShelfUrls }) {
    const { t } = useI18n();
    const count = useRef(0);
    const nextKey = () => `kept-${Date.now()}-${(count.current += 1)}`;
    const [said, setSaid] = useState<Said | null>(null);

    const put = (taken: WorkTakenTemplate) => {
        const next = withTemplate(input, taken, nextKey);

        if (next === null) {
            setSaid({ tone: 'danger', words: t('work_shelf.too_many') });

            return;
        }

        change(() => next);
        setSaid(
            taken.gone.length === 0
                ? { tone: 'success', words: t('work_shelf.taken') }
                : {
                      tone: 'warning',
                      words: t('work_shelf.gone', {
                          names: taken.gone.join(', '),
                      }),
                  },
        );
    };

    return (
        <Shelf
            urls={urls}
            kinds={['prescription', 'advice', 'test_set']}
            said={said}
            onSaid={setSaid}
            onTaken={put}
            none={t('work_shelf.none')}
            favourites={(shelf, close) => (
                <Favourites
                    shelf={shelf}
                    input={input}
                    url={urls.favourites}
                    onTake={
                        onLine === null
                            ? null
                            : (favourite) => {
                                  const line = lineOf(favourite, nextKey());

                                  if (line !== null) {
                                      close();
                                      onLine(line);
                                  }
                              }
                    }
                />
            )}
            keep={(kind) =>
                kind === 'note'
                    ? null
                    : (kind === 'prescription' && input.lines.length === 0) ||
                        (kind === 'test_set' && input.tests.length === 0) ||
                        (kind === 'advice' &&
                            input.adviceBn.trim() === '' &&
                            input.adviceEn.trim() === '')
                      ? null
                      : bodyFor(kind, input)
            }
        />
    );
}

/** Above the notes: a template goes into the fields that are empty, and under the words that stand there. */
export function NoteShelf({
    input,
    onChange,
    urls,
}: {
    input: WorkNoteWords;
    onChange: (field: keyof WorkNoteWords, words: string) => void;
    urls: ShelfUrls;
}) {
    const { t } = useI18n();
    const [said, setSaid] = useState<Said | null>(null);

    return (
        <Shelf
            urls={urls}
            kinds={['note']}
            said={said}
            onSaid={setSaid}
            none={t('work_shelf.none_note')}
            onTaken={({ note }) => {
                for (const [field, words] of Object.entries(note ?? {})) {
                    const at = field as keyof WorkNoteWords;

                    if (words !== '' && !input[at].includes(words)) {
                        onChange(
                            at,
                            [input[at].trim(), words]
                                .filter(Boolean)
                                .join('\n'),
                        );
                    }
                }

                setSaid(null);
            }}
            keep={() => (isSameNote(input, EMPTY) ? null : { note: input })}
        />
    );
}

function Shelf({
    urls,
    kinds,
    said,
    onSaid,
    onTaken,
    none,
    favourites,
    keep,
}: {
    urls: ShelfUrls;
    kinds: WorkTemplateKind[];
    said: Said | null;
    onSaid: (said: Said | null) => void;
    onTaken: (taken: WorkTakenTemplate) => void;
    none: string;
    favourites?: (shelf: WorkShelf, close: () => void) => ReactNode;
    /** What would be kept, or null when there is nothing. */
    keep: (kind: WorkTemplateKind) => Record<string, unknown> | null;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState<'take' | 'keep' | null>(null);
    const close = () => setOpen(null);

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-wrap gap-3">
                <Button
                    variant="secondary"
                    size="sm"
                    onClick={() => setOpen('take')}
                >
                    {t('work_shelf.open')}
                </Button>
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => setOpen('keep')}
                >
                    {t('work_shelf.save')}
                </Button>
            </div>
            {said === null ? null : (
                <Alert tone={said.tone} announce title={said.words} />
            )}
            <Sheet
                open={open !== null}
                onOpenChange={(isOpen) => (isOpen ? undefined : close())}
                title={t(
                    open === 'keep' ? 'work_shelf.save' : 'work_shelf.title',
                )}
            >
                {open === 'take' ? (
                    <Take
                        urls={urls}
                        kinds={kinds}
                        none={none}
                        favourites={favourites}
                        onClose={close}
                        onTaken={(taken) => {
                            close();
                            onTaken(taken);
                        }}
                    />
                ) : open === 'keep' ? (
                    <Keep
                        url={urls.templates}
                        kinds={kinds}
                        keep={keep}
                        onKept={(name) => {
                            close();
                            onSaid({
                                tone: 'success',
                                words: t('work_shelf.kept', { name }),
                            });
                        }}
                    />
                ) : null}
            </Sheet>
        </div>
    );
}

function Take({
    urls,
    kinds,
    none,
    favourites,
    onClose,
    onTaken,
}: {
    urls: ShelfUrls;
    kinds: WorkTemplateKind[];
    none: string;
    favourites:
        | ((shelf: WorkShelf, close: () => void) => ReactNode)
        | undefined;
    onClose: () => void;
    onTaken: (taken: WorkTakenTemplate) => void;
}) {
    const { t } = useI18n();
    const [shelf, setShelf] = useState<WorkShelf | null>(null);
    const [hasFailed, setFailed] = useState(false);
    const [taking, setTaking] = useState<string | null>(null);
    const [isRefused, setRefused] = useState(false);
    const isGone = useRef(false);

    const load = useCallback(async () => {
        const answer = await requestJson<WorkShelf>(`${urls.templates}/mine`, {
            method: 'GET',
        });

        if (isGone.current) {
            return;
        }

        if (answer.ok) {
            setShelf(answer.data);
        } else {
            setFailed(true);
        }
    }, [urls.templates]);

    useEffect(() => {
        isGone.current = false;
        void load();

        return () => {
            isGone.current = true;
        };
    }, [load]);

    const take = async ({ id }: WorkTemplate) => {
        setRefused(false);
        setTaking(id);
        const answer = await requestJson<WorkTakenTemplate>(
            `${urls.templates}/${id}/take`,
        );

        // Closed meanwhile: nothing lands in the draft that nobody waits for.
        if (isGone.current) {
            return;
        }

        setTaking(null);

        if (answer.ok) {
            onTaken(answer.data);
        } else {
            setRefused(true);
        }
    };

    if (shelf === null) {
        return hasFailed ? (
            <StateBlock
                kind="error"
                title={t('work_shelf.failed')}
                onRetry={() => {
                    setFailed(false);
                    void load();
                }}
            />
        ) : (
            <StateBlock kind="loading" title={t('work_shelf.loading')} />
        );
    }

    const shown = shelf.templates.filter((one) => kinds.includes(one.kind));

    return (
        <div className="flex flex-col gap-6">
            {isRefused ? (
                <Alert
                    tone="danger"
                    announce
                    title={t('work_shelf.not_taken')}
                />
            ) : null}
            <section className="flex flex-col gap-3">
                <h3 className="text-h3 text-text-primary">
                    {t('work_shelf.templates')}
                </h3>
                {shown.length === 0 ? (
                    <p className="text-body text-text-secondary">{none}</p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border-default">
                        {shown.map((one) => (
                            <li
                                key={one.id}
                                className="flex flex-wrap items-center justify-between gap-3 py-3"
                            >
                                <div className="min-w-0">
                                    <p className="text-body-strong wrap-anywhere text-text-primary">
                                        {one.name}
                                    </p>
                                    {kinds.length === 1 ? null : (
                                        <p className="text-label text-text-secondary">
                                            {t(`work_shelf.kind.${one.kind}`)}
                                        </p>
                                    )}
                                </div>
                                <Button
                                    size="sm"
                                    aria-label={t('work_shelf.take_one', {
                                        name: one.name,
                                    })}
                                    loading={taking === one.id}
                                    disabled={taking !== null}
                                    onClick={() => void take(one)}
                                >
                                    {t('work_shelf.take')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
            {favourites?.(shelf, onClose)}
        </div>
    );
}

function Favourites({
    shelf,
    input,
    url,
    onTake,
}: {
    shelf: WorkShelf;
    input: Tools['input'];
    url: string;
    onTake: ((favourite: WorkShelf['favourites'][number]) => void) | null;
}) {
    const { t } = useI18n();
    const [said, setSaid] = useState<Said | null>(null);
    const [kept, setKept] = useState<string[]>([]);
    const own = new Set(
        shelf.favourites.map((one) => one.medicine?.id).concat(kept),
    );
    // Only a medicine of the list has a name that is the same tomorrow.
    const others = input.lines.filter(
        (line) => line.medicineId !== null && !own.has(line.medicineId),
    );

    const keep = async (line: (typeof others)[number]) => {
        const answer = await requestJson(url, {
            method: 'PUT',
            body: {
                medicineId: line.medicineId,
                marks: marksOf(line),
                food: line.food,
                foodMinutes: line.foodMinutes,
                days: line.days,
                ownWords: line.ownWords,
            },
        });

        if (answer.ok) {
            setKept((all) => [...all, line.medicineId ?? '']);
            setSaid({
                tone: 'success',
                words: t('work_shelf.kept_favourite', { name: line.name }),
            });
        } else {
            setSaid({
                tone: 'danger',
                words: answer.message ?? t('work_shelf.unsent'),
            });
        }
    };

    return (
        <section className="flex flex-col gap-3">
            <h3 className="text-h3 text-text-primary">
                {t('work_shelf.favourites')}
            </h3>
            {said === null ? null : (
                <Alert tone={said.tone} announce title={said.words} />
            )}
            {shelf.favourites.length === 0 ? (
                <p className="text-body text-text-secondary">
                    {t('work_shelf.no_favourites')}
                </p>
            ) : (
                <ul className="flex flex-col divide-y divide-border-default">
                    {shelf.favourites.map((one) => (
                        <li
                            key={one.id}
                            className="flex flex-wrap items-center justify-between gap-3 py-3"
                        >
                            <FavouriteWords favourite={one} />
                            {one.medicine === null ? null : (
                                <Button
                                    size="sm"
                                    aria-label={t('work_shelf.take_one', {
                                        name: one.name,
                                    })}
                                    disabled={onTake === null}
                                    onClick={() => onTake?.(one)}
                                >
                                    {t('work_shelf.take')}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {others.length === 0 ? null : (
                <div className="flex flex-col items-start gap-2">
                    <p className="text-label text-text-secondary">
                        {t('work_shelf.keep_favourite')}
                    </p>
                    {others.map((line) => (
                        <Button
                            key={line.key}
                            variant="ghost"
                            size="sm"
                            onClick={() => void keep(line)}
                        >
                            {t('work_shelf.keep_one', { name: line.name })}
                        </Button>
                    ))}
                </div>
            )}
        </section>
    );
}

/** Contents first, as everywhere where a medicine is chosen. */
export function FavouriteWords({
    favourite,
}: {
    favourite: WorkShelf['favourites'][number];
}) {
    const { t } = useI18n();
    const { medicine } = favourite;

    return (
        <div className="min-w-0">
            <p className="text-body-strong wrap-anywhere text-text-primary">
                {medicine === null
                    ? favourite.name
                    : medicine.contents.map((one) => one.name).join(' + ')}
            </p>
            <p className="text-body wrap-anywhere text-text-secondary">
                {medicine === null
                    ? t('work_shelf.gone_favourite')
                    : [favourite.name, medicine.strength, favourite.marks]
                          .filter(Boolean)
                          .join(', ')}
            </p>
        </div>
    );
}

function Keep({
    url,
    kinds,
    keep,
    onKept,
}: {
    url: string;
    kinds: WorkTemplateKind[];
    keep: (kind: WorkTemplateKind) => Record<string, unknown> | null;
    onKept: (name: string) => void;
}) {
    const { t } = useI18n();
    const possible = kinds.filter((one) => keep(one) !== null);
    const [kind, setKind] = useState(possible[0]);
    const [name, setName] = useState('');
    const [isBusy, setBusy] = useState(false);
    const [error, setError] = useState<{
        words: string;
        isTaken: boolean;
    } | null>(null);

    if (kind === undefined) {
        return (
            <p className="text-body text-text-primary">
                {t('work_shelf.nothing')}
            </p>
        );
    }

    const send = async (replaces: boolean) => {
        setBusy(true);
        const answer = await requestJson<{ id: string }>(url, {
            body: { kind, name: name.trim(), replaces, ...keep(kind) },
        });
        setBusy(false);

        if (answer.ok) {
            onKept(name.trim());
        } else {
            setError({
                words:
                    Object.values(answer.errors)[0] ??
                    answer.message ??
                    t('work_shelf.unsent'),
                isTaken: answer.code === 'name_taken',
            });
        }
    };

    return (
        <form
            className="flex flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                void send(false);
            }}
        >
            {possible.length === 1 ? null : (
                <RadioGroup
                    label={t('work_shelf.what')}
                    options={possible.map((one) => ({
                        value: one,
                        label: t(`work_shelf.what.${one}`),
                    }))}
                    value={kind}
                    onChange={(next) => {
                        setKind(next);
                        setError(null);
                    }}
                />
            )}
            {kind === 'note' ? null : (
                <p className="text-body text-text-primary">
                    {t('work_shelf.diagnosis_stays')}
                </p>
            )}
            <FormField
                label={t('work_shelf.name')}
                hint={t('work_shelf.name_hint')}
                error={error?.words}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        maxLength={80}
                        autoComplete="off"
                        value={name}
                        onChange={(event) => {
                            setName(event.target.value);
                            setError(null);
                        }}
                    />
                )}
            </FormField>
            <div className="flex flex-wrap gap-3">
                <Button
                    type="submit"
                    loading={isBusy}
                    disabled={name.trim() === ''}
                >
                    {t('work_shelf.keep')}
                </Button>
                {error?.isTaken ? (
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={isBusy}
                        onClick={() => void send(true)}
                    >
                        {t('work_shelf.replace')}
                    </Button>
                ) : null}
            </div>
        </form>
    );
}
