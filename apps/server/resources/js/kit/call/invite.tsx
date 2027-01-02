// Asking somebody into the call (plan-WP-16 decision 6), for the patient and a manager of the family. The code goes to the phone of the
// one who is asked and is never shown here; the page cannot say whether a number has an account.
import { UserPlus } from 'lucide-react';
import { useCallback, useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { useI18n } from '@/kit/i18n/i18n';
import { useBrand } from '@/kit/navigation/brand-logo';
import type { CallInvitation, CallInvitations } from '@/types/calls-pages';
import { POLL, useAskAgain } from './beside';

export function CallInvite({ url, news }: { url: string; news: number }) {
    const { t } = useI18n();
    const brand = useBrand();
    const [list, setList] = useState<CallInvitations | null>(null);
    const [isFailed, setIsFailed] = useState(false);
    const [phone, setPhone] = useState<string | null>(null);
    // A new number: the field starts again, empty.
    const [round, setRound] = useState(0);
    const [busy, setBusy] = useState<string | null>(null);
    const [problem, setProblem] = useState<string | null>(null);

    const ask = useCallback(async () => {
        const answer = await requestJson<CallInvitations>(url, {
            method: 'GET',
            headers: POLL,
        });

        if (answer.ok) {
            setList(answer.data);
        }
        setIsFailed(!answer.ok);
    }, [url]);
    useAskAgain(ask, news);

    const change = async (
        what: string,
        address: string,
        options: { method: 'POST' | 'DELETE'; body?: { phone: string } },
    ) => {
        if (busy !== null) {
            return false;
        }
        setBusy(what);
        setProblem(null);
        const answer = await requestJson<CallInvitations>(address, options);
        setBusy(null);

        if (!answer.ok) {
            setProblem(
                answer.errors.phone ??
                    answer.message ??
                    t('call.invite.not_done'),
            );

            return false;
        }
        setList(answer.data);

        return true;
    };

    const invite = async (event: FormEvent) => {
        event.preventDefault();

        if (phone === null) {
            setProblem(t('call.invite.phone_wrong'));

            return;
        }

        if (await change('new', url, { method: 'POST', body: { phone } })) {
            setPhone(null);
            setRound((now) => now + 1);
        }
    };

    return (
        <section
            aria-label={t('call.invite.title')}
            className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4"
        >
            <h2 className="text-h3 text-text-primary">
                {t('call.invite.title')}
            </h2>
            {isFailed ? (
                <Alert tone="warning" title={t('call.invite.not_loaded')} />
            ) : null}
            {list !== null && list.invitations.length > 0 ? (
                <ul className="flex min-w-0 flex-col gap-2">
                    {list.invitations.map((one) => (
                        <Row
                            key={one.id}
                            one={one}
                            isBusy={busy === one.id}
                            onTakeBack={() =>
                                void change(one.id, `${url}/${one.id}`, {
                                    method: 'DELETE',
                                })
                            }
                        />
                    ))}
                </ul>
            ) : null}
            <form
                noValidate
                onSubmit={(event) => void invite(event)}
                className="flex min-w-0 flex-col gap-2"
            >
                {/* For every number alike: the answer never says that a number has no account, so nobody waits for an SMS that never went out. */}
                <p className="text-body text-text-secondary">
                    {t('call.invite.needs', { brand: brand.name })}
                </p>
                <FormField
                    label={t('call.invite.phone')}
                    hint={
                        list === null
                            ? undefined
                            : t('call.invite.hint', {
                                  minutes: list.codeMinutes,
                              })
                    }
                    error={problem ?? undefined}
                >
                    {(control) => (
                        <PhoneInput
                            {...control}
                            key={round}
                            onValueChange={(result) => setPhone(result.value)}
                        />
                    )}
                </FormField>
                <Button
                    type="submit"
                    variant="secondary"
                    className="self-end"
                    icon={UserPlus}
                    loading={busy === 'new'}
                >
                    {t('call.invite.send')}
                </Button>
            </form>
        </section>
    );
}

function Row({
    one,
    isBusy,
    onTakeBack,
}: {
    one: CallInvitation;
    isBusy: boolean;
    onTakeBack: () => void;
}) {
    const { t } = useI18n();

    return (
        <li className="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-md bg-surface-sunken px-3 py-2">
            <span className="flex min-w-0 flex-col">
                <span className="text-body text-text-primary">{one.phone}</span>
                <span className="text-caption-regular text-text-secondary">
                    {t(`call.invite.state.${one.state}`)}
                </span>
            </span>
            <Button
                variant="secondary"
                loading={isBusy}
                aria-label={t('call.invite.take_back_one', {
                    phone: one.phone,
                })}
                onClick={onTakeBack}
            >
                {t('call.invite.take_back')}
            </Button>
        </li>
    );
}
