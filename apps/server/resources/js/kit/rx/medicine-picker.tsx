// Looks for a medicine by brand or by content (plan-WP-17 decisions 4 and 14). The content is larger than the brand, Enter never takes
// the first hit, and two brands that look alike and hold something else are kept apart in words. What is not on the list is written by
// its contents, so that the check works for it as for every other medicine.
import { useEffect, useId, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Badge } from '@/kit/display/badge';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type {
    RxContent,
    RxLine,
    RxMedicineHit,
    RxSearchAnswer,
} from '@/types/prescriptions-pages';
import { newLine } from './new-line';

const LOOK_AFTER_MS = 250;
const MIN_LETTERS = 2;

/** The answer to the last word, or null while nobody knows it. */
export function useMedicineSearch(url: string, words: string) {
    const [answer, setAnswer] = useState<RxSearchAnswer | null>(null);
    const [failed, setFailed] = useState(false);
    const plain = words.trim();
    const [asked, setAsked] = useState(plain);

    // The hits of another word may not stand under this one: a tap would take the wrong medicine.
    if (asked !== plain) {
        setAsked(plain);
        setAnswer(null);
        setFailed(false);
    }

    useEffect(() => {
        if (plain.length < MIN_LETTERS) {
            return;
        }

        const stop = new AbortController();
        const wait = window.setTimeout(async () => {
            const found = await requestJson<RxSearchAnswer>(
                `${url}?${new URLSearchParams({ q: plain })}`,
                { method: 'GET', signal: stop.signal },
            );

            if (stop.signal.aborted) {
                return;
            }

            setAnswer(found.ok ? found.data : null);
            setFailed(!found.ok);
        }, LOOK_AFTER_MS);

        return () => {
            window.clearTimeout(wait);
            stop.abort();
        };
    }, [url, plain]);

    return { answer, failed, isShort: plain.length < MIN_LETTERS };
}

export function MedicinePicker({
    searchUrl,
    officePhone,
    onTake,
}: {
    searchUrl: string;
    officePhone: string;
    onTake: (line: RxLine) => void;
}) {
    const { t } = useI18n();
    const [words, setWords] = useState('');
    const [isTyping, setTyping] = useState(false);
    const { answer, failed, isShort } = useMedicineSearch(searchUrl, words);
    const count = useRef(0);
    const list = useRef<HTMLUListElement>(null);
    const listId = useId();
    const nextKey = () => `new-${Date.now()}-${(count.current += 1)}`;

    if (isTyping) {
        return (
            <TypedMedicine
                searchUrl={searchUrl}
                officePhone={officePhone}
                firstName={words}
                onCancel={() => setTyping(false)}
                onTake={(medicine) => {
                    setTyping(false);
                    setWords('');
                    onTake(newLine(nextKey(), medicine));
                }}
            />
        );
    }

    return (
        <div className="flex flex-col gap-3">
            <FormField
                label={t('rx_page.search.label')}
                hint={t('rx_page.search.hint')}
            >
                {(control) => (
                    <TextInput
                        {...control}
                        type="search"
                        autoComplete="off"
                        maxLength={60}
                        value={words}
                        onChange={(event) => setWords(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'ArrowDown') {
                                event.preventDefault();
                                list.current?.querySelector('button')?.focus();
                            }
                        }}
                    />
                )}
            </FormField>
            <p role="status" className="text-body text-text-secondary">
                {failed
                    ? t('rx_page.search.failed')
                    : !isShort && answer?.medicines.length === 0
                      ? t('rx_page.search.none')
                      : null}
            </p>
            {answer !== null && answer.medicines.length > 0 ? (
                <ul
                    ref={list}
                    id={listId}
                    aria-label={t('rx_page.search.hits')}
                    className="flex flex-col divide-y divide-border-default rounded-md border border-border-default"
                >
                    {answer.medicines.map((one) => (
                        <li key={one.id}>
                            <Hit
                                medicine={one}
                                onTake={() => {
                                    setWords('');
                                    onTake(
                                        newLine(nextKey(), { medicine: one }),
                                    );
                                }}
                            />
                        </li>
                    ))}
                </ul>
            ) : null}
            <Button
                variant="ghost"
                className="self-start"
                onClick={() => setTyping(true)}
            >
                {t('rx_page.search.type')}
            </Button>
        </div>
    );
}

function Hit({
    medicine,
    onTake,
}: {
    medicine: RxMedicineHit;
    onTake: () => void;
}) {
    const { t } = useI18n();

    return (
        <button
            type="button"
            disabled={medicine.never}
            onClick={onTake}
            onKeyDown={(event) => {
                const step = { ArrowDown: 1, ArrowUp: -1 }[event.key];

                if (step === undefined) {
                    return;
                }

                event.preventDefault();
                const all = [
                    ...(event.currentTarget
                        .closest('ul')
                        ?.querySelectorAll('button') ?? []),
                ];
                all[all.indexOf(event.currentTarget) + step]?.focus();
            }}
            className="flex min-h-touch w-full flex-col items-start gap-1 px-4 py-3 text-left hover:bg-surface-primary-subtle disabled:cursor-not-allowed disabled:bg-surface-sunken"
        >
            <span className="text-body-strong wrap-anywhere text-text-primary">
                {medicine.contents.map((one) => one.name).join(' + ')}
            </span>
            <span className="text-body wrap-anywhere text-text-secondary">
                {[
                    medicine.name,
                    medicine.strength,
                    medicine.form,
                    medicine.maker,
                ]
                    .filter(Boolean)
                    .join(', ')}
            </span>
            {medicine.never ? (
                <Badge tone="danger">{t('rx_page.search.never')}</Badge>
            ) : null}
            {medicine.looksLike.length > 0 ? (
                <span className="text-label text-text-warning">
                    {t('rx_page.search.alike', {
                        names: medicine.looksLike.join(', '),
                    })}
                </span>
            ) : null}
        </button>
    );
}

/** A brand that is not on our list: its contents are chosen, never typed. */
function TypedMedicine({
    searchUrl,
    officePhone,
    firstName,
    onCancel,
    onTake,
}: {
    searchUrl: string;
    officePhone: string;
    firstName: string;
    onCancel: () => void;
    onTake: (medicine: {
        name: string;
        strength: string;
        contents: RxContent[];
    }) => void;
}) {
    const { t } = useI18n();
    const [name, setName] = useState(firstName);
    const [strength, setStrength] = useState('');
    const [contents, setContents] = useState<RxContent[]>([]);
    const [words, setWords] = useState('');
    const { answer, failed, isShort } = useMedicineSearch(searchUrl, words);
    const isReady = name.trim() !== '' && contents.length > 0;

    return (
        <div className="flex flex-col gap-4 rounded-md border border-border-default p-4">
            <p className="text-body text-text-primary">
                {t('rx_page.typed.intro')}
            </p>
            <FormField
                label={t('rx_page.typed.name')}
                hint={t('rx_page.typed.name_hint')}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        maxLength={120}
                        value={name}
                        onChange={(event) => setName(event.target.value)}
                    />
                )}
            </FormField>
            <FormField label={t('rx_page.typed.strength')} optional>
                {(control) => (
                    <TextInput
                        {...control}
                        maxLength={60}
                        value={strength}
                        onChange={(event) => setStrength(event.target.value)}
                    />
                )}
            </FormField>
            {contents.length > 0 ? (
                <ul
                    aria-label={t('rx_page.typed.chosen')}
                    className="flex flex-wrap gap-2"
                >
                    {contents.map((one) => (
                        <li key={one.id}>
                            <Button
                                variant="secondary"
                                size="sm"
                                aria-label={t('rx_page.typed.take_out', {
                                    name: one.name,
                                })}
                                onClick={() =>
                                    setContents((all) =>
                                        all.filter(({ id }) => id !== one.id),
                                    )
                                }
                            >
                                {one.name} ×
                            </Button>
                        </li>
                    ))}
                </ul>
            ) : null}
            <FormField
                label={t('rx_page.typed.contents')}
                hint={t('rx_page.typed.contents_hint', { phone: officePhone })}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        type="search"
                        autoComplete="off"
                        maxLength={60}
                        value={words}
                        onChange={(event) => setWords(event.target.value)}
                    />
                )}
            </FormField>
            <p role="status" className="text-body text-text-secondary">
                {failed
                    ? t('rx_page.search.failed')
                    : !isShort && answer?.contents.length === 0
                      ? t('rx_page.typed.none', { phone: officePhone })
                      : null}
            </p>
            {answer !== null && answer.contents.length > 0 ? (
                <ul
                    aria-label={t('rx_page.typed.contents')}
                    className="flex flex-col divide-y divide-border-default rounded-md border border-border-default"
                >
                    {answer.contents.map(({ id, name: content, never }) => (
                        <li key={id}>
                            <button
                                type="button"
                                disabled={
                                    never ||
                                    contents.some((one) => one.id === id)
                                }
                                onClick={() => {
                                    setContents((all) => [
                                        ...all,
                                        { id, name: content },
                                    ]);
                                    setWords('');
                                }}
                                className="flex min-h-touch w-full items-center gap-2 px-4 text-left text-body text-text-primary hover:bg-surface-primary-subtle disabled:cursor-not-allowed disabled:bg-surface-sunken"
                            >
                                {content}
                                {never ? (
                                    <Badge tone="danger">
                                        {t('rx_page.search.never')}
                                    </Badge>
                                ) : null}
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}
            <div className="flex flex-wrap gap-3">
                <Button
                    disabled={!isReady}
                    onClick={() => onTake({ name, strength, contents })}
                >
                    {t('rx_page.typed.go')}
                </Button>
                <Button variant="ghost" onClick={onCancel}>
                    {t('common.actions.cancel')}
                </Button>
            </div>
        </div>
    );
}
