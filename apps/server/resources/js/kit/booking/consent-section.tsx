// The yes to the consult (plan-WP-12 decision 25): the published text in the language the server read it in, a tick and a button.
// A tick belongs to the version it was put on: a newer text takes it off, so nobody agrees to words they did not see.
import { CircleCheck } from 'lucide-react';
import { useId, useState } from 'react';
import type { Ref } from 'react';
import { AccountCard } from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Checkbox } from '@/kit/forms/checkbox';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { ConsentStep, ConsentText } from '@/types/booking-pages';
import { LostLine } from './lost-line';
import { useSend } from './use-send';

export function ConsentSection({
    step,
    ref,
}: {
    step: ConsentStep;
    /** Where a page brings the reader who has not said yes yet. */
    ref?: Ref<HTMLDivElement>;
}) {
    const { t } = useI18n();

    return (
        <div ref={ref} tabIndex={-1} className="min-w-0 outline-none">
            <AccountCard title={t('booking_steps.consent.title')}>
                {step.state === 'later' ? (
                    <p className="text-body text-text-primary">
                        {t('booking_steps.consent.later')}
                    </p>
                ) : null}
                {step.state === 'given' ? (
                    <p
                        role="status"
                        className="flex items-start gap-2 text-body-strong text-text-success"
                    >
                        <Icon
                            icon={CircleCheck}
                            size="sm"
                            className="mt-0.5 shrink-0"
                        />
                        {t('booking_steps.consent.given')}
                    </p>
                ) : null}
                {step.state === 'due' && step.text === null ? (
                    <Alert
                        tone="warning"
                        title={t('booking_steps.consent.no_text')}
                    />
                ) : null}
                {step.text === null || step.state === 'later' ? null : (
                    <GiveConsent text={step.text} giveUrl={step.giveUrl} />
                )}
            </AccountCard>
        </div>
    );
}

function GiveConsent({
    text,
    giveUrl,
}: {
    text: ConsentText;
    giveUrl: string | null;
}) {
    const { t } = useI18n();
    const titleId = useId();
    const [ticked, setTicked] = useState<string | null>(null);
    const [missing, setMissing] = useState(false);
    const { busy, lost, errors, send } = useSend();
    const shown = `${text.version}.${text.locale}`;
    const isTicked = ticked === shown;

    return (
        <form
            noValidate
            className="flex min-w-0 flex-col gap-3"
            onSubmit={(event) => {
                event.preventDefault();

                if (giveUrl === null) {
                    return;
                }

                setMissing(!isTicked);

                if (isTicked) {
                    send('post', giveUrl, {
                        consent: true,
                        version: text.version,
                        shown_locale: text.locale,
                    });
                }
            }}
        >
            <h3
                id={titleId}
                lang={text.locale}
                className="text-body-strong text-text-primary"
            >
                {text.title}
            </h3>
            <div
                role="region"
                aria-labelledby={titleId}
                lang={text.locale}
                // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- the text box scrolls; the keyboard must reach it to read the text (WCAG 2.1.1)
                tabIndex={0}
                className="max-h-48 overflow-y-auto rounded-sm bg-surface-sunken p-3 text-body break-words whitespace-pre-line text-text-secondary"
            >
                {text.body}
            </div>
            {giveUrl === null ? null : (
                <>
                    <OtherErrors errors={errors} fields={[]} />
                    <Checkbox
                        label={t('booking_steps.consent.tick')}
                        required
                        checked={isTicked}
                        onCheckedChange={(state) => {
                            setTicked(state === true ? shown : null);
                            setMissing(false);
                        }}
                        error={
                            missing
                                ? t('booking_steps.consent.tick_first')
                                : undefined
                        }
                    />
                    <LostLine
                        shown={lost}
                        words={t('booking_steps.lost.try_again')}
                    />
                    <LimitLine sending={busy} />
                    <Button
                        type="submit"
                        variant="secondary"
                        loading={busy}
                        className="self-start"
                    >
                        {t('booking_steps.consent.give')}
                    </Button>
                </>
            )}
        </form>
    );
}
