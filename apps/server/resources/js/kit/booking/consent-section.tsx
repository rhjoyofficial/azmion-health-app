// The yes to the consult (plan-WP-12 decision 25): the published text in the language the server read it in, a tick and a button.
// A tick belongs to the version it was put on: a newer text takes it off, so nobody agrees to words they did not see.
import { CircleCheck } from 'lucide-react';
import { useEffect, useImperativeHandle, useRef, useState } from 'react';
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
    isAskedFirst = false,
    ref,
}: {
    step: ConsentStep;
    /** "Pay" was pressed without the yes: the reason stands here, where the page brings the reader. */
    isAskedFirst?: boolean;
    /** Where a page brings the reader who has not said yes yet. */
    ref?: Ref<HTMLDivElement>;
}) {
    const { t } = useI18n();
    const card = useRef<HTMLDivElement>(null);
    const before = useRef(step.state);

    useImperativeHandle(ref, () => card.current!);

    // The long text and its button are gone at once: the reader is brought to "Consent given", not left wherever the page ends up.
    useEffect(() => {
        const isNew = before.current === 'due' && step.state === 'given';
        before.current = step.state;

        if (isNew) {
            card.current?.scrollIntoView?.({ block: 'start' });
            card.current?.focus({ preventScroll: true });
        }
    }, [step.state]);

    return (
        <div
            ref={card}
            tabIndex={-1}
            className="min-w-0 scroll-mt-24 outline-none"
        >
            <AccountCard title={t('booking_steps.consent.title')}>
                {isAskedFirst && step.state === 'due' ? (
                    <Alert
                        tone="warning"
                        announce
                        title={t('booking_steps.pay.consent_first')}
                    />
                ) : null}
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

/** The published text, a tick and a button. `words`: what the tick and the button say, when it is not the yes to a consult. */
export function GiveConsent({
    text,
    giveUrl,
    words,
}: {
    text: ConsentText;
    giveUrl: string | null;
    words?: { tick: string; tickFirst: string; give: string };
}) {
    const { t } = useI18n();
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
                lang={text.locale}
                className="text-body-strong text-text-primary"
            >
                {text.title}
            </h3>
            {/* In full, never in a box that scrolls: whoever says yes has had the whole text before the eyes. */}
            <div
                lang={text.locale}
                className="rounded-sm bg-surface-sunken p-3 text-body break-words whitespace-pre-line text-text-secondary"
            >
                {text.body}
            </div>
            {giveUrl === null ? null : (
                <>
                    <OtherErrors errors={errors} fields={[]} />
                    <Checkbox
                        label={words?.tick ?? t('booking_steps.consent.tick')}
                        required
                        checked={isTicked}
                        onCheckedChange={(state) => {
                            setTicked(state === true ? shown : null);
                            setMissing(false);
                        }}
                        error={
                            missing
                                ? (words?.tickFirst ??
                                  t('booking_steps.consent.tick_first'))
                                : undefined
                        }
                    />
                    <LostLine lost={lost} what="try_again" />
                    <LimitLine sending={busy} />
                    <Button
                        type="submit"
                        variant="secondary"
                        loading={busy}
                        className="self-start"
                    >
                        {words?.give ?? t('booking_steps.consent.give')}
                    </Button>
                </>
            )}
        </form>
    );
}
