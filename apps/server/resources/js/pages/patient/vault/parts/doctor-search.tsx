// Choosing one doctor by name (plan-WP-18 decision 40). The word goes out as a header, never in an
// address: beside the person's id the name of a cancer doctor says something about that person. Two
// doctors of one name are told apart by the register number.
import { useCallback, useEffect, useRef, useState } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { SEARCH_DELAY_MS } from '@/kit/data/filter-bar';
import { cleanWord } from '@/kit/data/list-search';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { SignedOutNote } from '@/kit/vault/signed-out';
import type { ShareableDoctorRow, ShareableDoctors } from '@/types/vault-pages';

const SHORTEST = 2;
/** Where a line of the error summary leads. */
export const doctorSearchId = 'share-doctor';

type Answer =
    | { state: 'none' | 'asking' | 'failed' | 'signed out' }
    | { state: 'refused'; words: string }
    | { state: 'found'; doctors: ShareableDoctorRow[] };

export function DoctorSearch({
    searchUrl,
    value,
    onChange,
    error,
}: {
    searchUrl: string;
    value: ShareableDoctorRow | null;
    onChange: (doctor: ShareableDoctorRow | null) => void;
    error?: string;
}) {
    const { t } = useI18n();
    const [word, setWord] = useState('');
    const [answer, setAnswer] = useState<Answer>({ state: 'none' });
    const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
    const asking = useRef<AbortController | null>(null);
    /** The button that was pressed is gone after a choice: the focus goes to what stands in its place. */
    const [moved, setMoved] = useState(false);
    const landOn = useCallback(
        (place: HTMLElement | null) => {
            if (moved) {
                place?.focus();
            }
        },
        [moved],
    );

    const stop = () => {
        clearTimeout(timer.current);
        asking.current?.abort();
    };

    useEffect(
        () => () => {
            clearTimeout(timer.current);
            asking.current?.abort();
        },
        [],
    );

    const ask = async (name: string) => {
        const request = new AbortController();
        asking.current = request;
        setAnswer({ state: 'asking' });

        const result = await requestJson<ShareableDoctors>(searchUrl, {
            method: 'GET',
            search: name,
            signal: request.signal,
        });

        // Another word was typed since: this answer is not about it.
        if (request.signal.aborted) {
            return;
        }

        if (result.ok) {
            setAnswer({ state: 'found', doctors: result.data.data });
        } else {
            setAnswer(
                result.errors.search
                    ? { state: 'refused', words: result.errors.search }
                    : {
                          state: [401, 419].includes(result.status)
                              ? 'signed out'
                              : 'failed',
                      },
            );
        }
    };
    const type = (next: string) => {
        const name = cleanWord(next);
        setWord(next);
        stop();
        setAnswer({ state: 'none' });

        if (name.length >= SHORTEST) {
            timer.current = setTimeout(() => void ask(name), SEARCH_DELAY_MS);
        }
    };

    if (value) {
        return (
            <div className="flex flex-wrap items-center gap-3">
                <p
                    ref={landOn}
                    tabIndex={-1}
                    className="min-w-0 flex-1 basis-52 rounded-md outline-none focus-visible:outline-solid"
                >
                    <span className="block text-body-strong break-words text-text-primary">
                        {value.name}
                    </span>
                    <span className="block text-caption-regular text-text-secondary">
                        {`${t('data.doctor.bmdc')} ${value.bmdcNumber}`}
                    </span>
                </p>
                <Button
                    variant="secondary"
                    className={wrapButton}
                    onClick={() => {
                        setMoved(true);
                        onChange(null);
                    }}
                >
                    {t('vault_pages.doctor.other')}
                </Button>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-3">
            <FormField
                id={doctorSearchId}
                label={t('vault_pages.doctor.search')}
                hint={t('vault_pages.doctor.hint', { min: SHORTEST })}
                error={answer.state === 'refused' ? answer.words : error}
                required
            >
                {(control) => (
                    <TextInput
                        {...control}
                        ref={landOn}
                        type="search"
                        autoComplete="off"
                        value={word}
                        onChange={(event) => type(event.target.value)}
                        onKeyDown={(event) => {
                            // Enter ends a word; it does not send the form.
                            if (event.key === 'Enter') {
                                event.preventDefault();
                            }
                        }}
                    />
                )}
            </FormField>
            <p role="status" className="text-body text-text-secondary">
                {answer.state === 'asking'
                    ? t('common.loading')
                    : answer.state !== 'found'
                      ? ''
                      : answer.doctors.length === 0
                        ? t('vault_pages.doctor.none')
                        : t('vault_pages.doctor.count', {
                              count: answer.doctors.length,
                          })}
            </p>
            {answer.state === 'failed' || answer.state === 'signed out' ? (
                <div className="flex flex-col items-start gap-2">
                    {answer.state === 'failed' ? (
                        <p role="alert" className="text-body text-text-danger">
                            {t('vault_pages.doctor.failed')}
                        </p>
                    ) : (
                        <SignedOutNote />
                    )}
                    <Button
                        variant="secondary"
                        onClick={() => void ask(cleanWord(word))}
                    >
                        {t('common.actions.retry')}
                    </Button>
                </div>
            ) : null}
            {answer.state === 'found' && answer.doctors.length > 0 ? (
                <ul
                    aria-label={t('vault_pages.doctor.found')}
                    className="flex flex-col gap-2"
                >
                    {answer.doctors.map((doctor) => (
                        <li key={doctor.id}>
                            <button
                                type="button"
                                onClick={() => {
                                    setWord('');
                                    setAnswer({ state: 'none' });
                                    setMoved(true);
                                    onChange(doctor);
                                }}
                                className="flex min-h-touch w-full flex-col items-start rounded-md border border-border-control bg-surface-card px-4 py-2 text-left hover:bg-surface-sunken"
                            >
                                <span className="text-body-strong break-words text-text-primary">
                                    {doctor.name}
                                </span>
                                <span className="text-caption-regular text-text-secondary">
                                    {`${t('data.doctor.bmdc')} ${doctor.bmdcNumber}`}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}
