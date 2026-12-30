// What the patient's side does with a prescription (plan-WP-17 decisions 17 and 37): answers a note about a private medicine, says the first
// day, and changes the bells. HEALTH DATA: a note is there only for somebody who may see both medicines.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { Switch } from '@/kit/forms/switch';
import { TimeInput } from '@/kit/forms/time-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { RxBell, RxPrivateNote } from '@/types/prescriptions-patient';
import { useOnce } from './use-once';

/** One write, then the page as the server has it now. `error`: the words of a refusal, or that no answer came. */
function useOwnWrite() {
    const { t } = useI18n();
    const { run, busy } = useOnce();
    const [error, setError] = useState<string | null>(null);
    const [isSaved, setSaved] = useState(false);

    const write = async (
        url: string,
        body: Record<string, unknown> = {},
        method: 'POST' | 'PATCH' = 'POST',
    ) => {
        setError(null);
        setSaved(false);
        const answer = await run<null>(url, body, method);

        if (answer === null) {
            return;
        }

        if (answer.is === 'done') {
            setSaved(true);
            router.reload();

            return;
        }

        setError(
            (answer.is === 'refused' &&
                (Object.values(answer.failure.errors)[0] ??
                    answer.failure.message)) ||
                t('rx_my.not_known'),
        );
    };

    return { write, busy, error, isSaved };
}

function Outcome({
    error,
    isSaved,
}: {
    error: string | null;
    isSaved: boolean;
}) {
    const { t } = useI18n();

    return (
        <>
            {error === null ? null : (
                <Alert tone="danger" announce title={error} />
            )}
            <p role="status" className="text-body text-text-success">
                {isSaved ? t('rx_my.saved') : ''}
            </p>
        </>
    );
}

/** On top of the page, before the first dose. */
export function PrivateNotes({
    notes,
    phone,
}: {
    notes: RxPrivateNote[];
    phone: ReactNode;
}) {
    return notes.map((note, index) => (
        <PrivateNote key={index} note={note} phone={phone} />
    ));
}

function PrivateNote({
    note,
    phone,
}: {
    note: RxPrivateNote;
    phone: ReactNode;
}) {
    const { t } = useI18n();
    const { write, busy, error } = useOwnWrite();

    return (
        <Alert
            tone={note.isSerious ? 'danger' : 'warning'}
            title={t('rx_my.note.title')}
        >
            <div className="flex flex-col items-start gap-3">
                <p className="wrap-anywhere">
                    {t('rx_my.note.which', {
                        medicine: note.medicine,
                        other: note.otherMedicine,
                    })}
                </p>
                {note.isRead ? <p>{t('rx_my.note.was_read')}</p> : null}
                {note.isShown ? <p>{t('rx_my.note.was_shown')}</p> : null}
                <div className="flex flex-wrap gap-3">
                    {note.readUrl === null ? null : (
                        <Button
                            className={wrapButton}
                            loading={busy}
                            onClick={() => void write(note.readUrl as string)}
                        >
                            {t('rx_my.note.read')}
                        </Button>
                    )}
                    {note.showUrl === null ? null : (
                        <Button
                            variant="secondary"
                            className={wrapButton}
                            loading={busy}
                            onClick={() => void write(note.showUrl as string)}
                        >
                            {t('rx_my.note.show')}
                        </Button>
                    )}
                    {phone}
                </div>
                {note.showUrl === null ? null : (
                    <p>{t('rx_my.note.show_hint')}</p>
                )}
                {error === null ? null : <p role="alert">{error}</p>}
            </div>
        </Alert>
    );
}

export function FirstDay({
    url,
    from,
    day,
}: {
    url: string;
    from: string | null;
    day: string | null;
}) {
    const { t } = useI18n();
    const { write, busy, error, isSaved } = useOwnWrite();
    const [value, setValue] = useState(day);

    return (
        <form
            className="flex flex-col items-start gap-3"
            onSubmit={(event) => {
                event.preventDefault();

                if (value !== null) {
                    void write(url, { day: value });
                }
            }}
        >
            <p className="text-body text-text-primary">
                {t('rx_my.start.text')}
            </p>
            <FormField label={t('rx_my.start.day')} required>
                {(control) => (
                    <DateInput
                        {...control}
                        defaultValue={day}
                        min={from ?? undefined}
                        onValueChange={(next) => setValue(next.value)}
                    />
                )}
            </FormField>
            <Button
                type="submit"
                variant="secondary"
                className={wrapButton}
                loading={busy}
            >
                {t('rx_my.start.save')}
            </Button>
            <Outcome error={error} isSaved={isSaved} />
        </form>
    );
}

export function Bells({
    bells,
    names,
}: {
    bells: RxBell[];
    /** The medicines, in the order of the words. */
    names: string[];
}) {
    const { t } = useI18n();

    return (
        <>
            <p className="text-body text-text-secondary">
                {t('rx_my.bells.where')}
            </p>
            <ul className="flex flex-col gap-6">
                {names.map((name, index) => {
                    const bell = bells.find((one) => one.index === index);

                    return (
                        <li key={index} className="flex flex-col gap-3">
                            {bell === undefined ? (
                                <>
                                    <h3 className="text-body-strong wrap-anywhere text-text-primary">
                                        {name}
                                    </h3>
                                    <p className="text-body text-text-secondary">
                                        {t('rx_my.bells.none')}
                                    </p>
                                </>
                            ) : (
                                <Bell bell={bell} name={name} />
                            )}
                        </li>
                    );
                })}
            </ul>
        </>
    );
}

function Bell({ bell, name }: { bell: RxBell; name: string }) {
    const { t } = useI18n();
    const format = useFormat();
    const { write, busy, error, isSaved } = useOwnWrite();
    const [times, setTimes] = useState<(string | null)[]>(bell.times);

    return (
        <form
            aria-label={name}
            className="flex flex-col items-start gap-3"
            onSubmit={(event) => {
                event.preventDefault();

                if (times.every((time) => time !== null)) {
                    void write(bell.url, { isOn: bell.isOn, times }, 'PATCH');
                }
            }}
        >
            <Switch
                label={t('rx_my.bells.of', { medicine: name })}
                checked={bell.isOn}
                disabled={busy}
                onCheckedChange={(isOn) =>
                    void write(bell.url, { isOn, times: bell.times }, 'PATCH')
                }
            />
            {bell.waits && bell.isOn ? (
                <p className="text-body text-text-warning">
                    {t('rx_my.bells.waits')}
                </p>
            ) : null}
            {bell.isOn ? (
                <>
                    <div className="flex flex-wrap gap-3">
                        {bell.times.map((time, index) => (
                            <FormField
                                key={index}
                                label={t('rx_my.bells.time', {
                                    n: format.number(index + 1),
                                })}
                                required
                            >
                                {(control) => (
                                    <TimeInput
                                        {...control}
                                        defaultValue={time}
                                        onValueChange={({ value }) =>
                                            setTimes((all) =>
                                                all.map((one, place) =>
                                                    place === index
                                                        ? value
                                                        : one,
                                                ),
                                            )
                                        }
                                    />
                                )}
                            </FormField>
                        ))}
                    </div>
                    {bell.minutesBefore === 0 ? null : (
                        <p className="text-body text-text-secondary">
                            {t('rx_my.bells.before', {
                                n: format.number(bell.minutesBefore),
                            })}
                        </p>
                    )}
                    <Button
                        type="submit"
                        variant="secondary"
                        className={wrapButton}
                        loading={busy}
                    >
                        {t('rx_my.bells.save')}
                    </Button>
                </>
            ) : null}
            <Outcome error={error} isSaved={isSaved} />
        </form>
    );
}
