// The end of PA-92 (plan-WP-08 decision 38): the young person has just taken over their record and is
// asked whether to stay in the family as an adult. Staying asks for the text about a family and
// shares nothing: the next page asks what to share. "Not now" goes on; until the day shown the
// invitations page still offers it. No second step: nothing of theirs is handed out here.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    AccountCard,
    AccountPage,
    useBusy,
    usePlainRun,
    wrapButton,
} from '@/kit/accounts/account-page';
import {
    ConsentTextBlock,
    consentTextPayload,
    useConsentTicks,
} from '@/kit/accounts/consent-text';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import type { FieldErrors } from '@/kit/auth/code-step';
import { DateText } from '@/kit/display/text';
import { useI18n } from '@/kit/i18n/i18n';
import type { OwnAccountStayPageProps } from '@/types/accounts-pages';

export default function OwnAccountStay(props: OwnAccountStayPageProps) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const { busy, send } = useBusy(usePlainRun());
    const { documents } = props;
    const { ticks, setTick } = useConsentTicks(documents);
    const [checks, setChecks] = useState<FieldErrors>({});

    const stay = (event: FormEvent) => {
        event.preventDefault();

        const found: FieldErrors = {};

        for (const text of documents) {
            if (text.required && ticks[text.key] !== true) {
                found[text.key] = t('accounts.invitations.tick_required');
            }
        }

        setChecks(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        send({
            method: 'post',
            url: props.actions.stay,
            data: consentTextPayload(documents, ticks),
        });
    };

    return (
        <AccountPage
            title={t('accounts.own_account_stay.title')}
            intro={t('accounts.own_account_stay.intro', {
                family: props.familyName,
            })}
        >
            <AccountCard
                title={t('accounts.own_account_stay.stay')}
                description={
                    <>
                        {t('accounts.own_account_stay.until')}{' '}
                        <DateText value={props.until} />
                    </>
                }
            >
                <p className="text-body text-text-secondary">
                    {t('accounts.own_account_stay.shares_nothing')}
                </p>
                <form
                    noValidate
                    onSubmit={stay}
                    className="flex flex-col gap-4"
                >
                    {documents.map((text) => (
                        <ConsentTextBlock
                            key={text.key}
                            text={text}
                            checked={ticks[text.key] === true}
                            onCheckedChange={(checked) => {
                                setTick(text, checked);
                                setChecks((all) => ({
                                    ...all,
                                    [text.key]: undefined,
                                }));
                            }}
                            error={
                                checks[text.key] ??
                                errors.versions ??
                                errors.ticks
                            }
                        />
                    ))}
                    <LimitLine sending={busy} />
                    <Button
                        type="submit"
                        className={`${wrapButton} self-start`}
                        loading={busy}
                    >
                        {t('accounts.own_account_stay.stay')}
                    </Button>
                </form>
            </AccountCard>
            <div className="flex flex-col items-start gap-1">
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link href={props.actions.back}>
                        {t('accounts.own_account_stay.not_now')}
                    </Link>
                </Button>
                <p className="text-small text-text-secondary">
                    {t('accounts.own_account_stay.later')}
                </p>
            </div>
        </AccountPage>
    );
}
