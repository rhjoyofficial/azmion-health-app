// What happens to a press on "Pay", beside its button, on the page of the steps and on the page with the sum. It stands below the button,
// so that a double press does not fall on "Stop".
import type { ReactNode } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useI18n } from '@/kit/i18n/i18n';
import type { Unsaved } from './leave-guard';
import { LostLine } from './lost-line';
import { useFocusOnNews } from './news-focus';
import type { PayDesk } from './pay-desk';
import { useLook } from './use-look';

export function PayNews({
    desk,
    unsaved,
    parts,
    canBePaid = true,
    children,
}: {
    desk: PayDesk;
    unsaved?: Unsaved;
    /** What "Look" asks for; default: the parts of the steps. */
    parts?: string[];
    /** False: the server has just said more than "not paid yet", and the page shows it. */
    canBePaid?: boolean;
    /** The next step after a refusal, under its words. */
    children?: ReactNode;
}) {
    const { t } = useI18n();
    const { phase, ended, doubt, errors } = desk;
    // Said only for as long as it is so.
    const isTrue =
        (ended !== 'words' || unsaved?.words) &&
        ((ended !== 'recording' && ended !== 'recording_lost') ||
            unsaved?.recording) &&
        (ended !== 'not_paid' || canBePaid);
    const told =
        phase !== 'idle'
            ? phase
            : ended !== null
              ? isTrue
                  ? ended
                  : null
              : Object.keys(errors).length > 0
                ? 'refused'
                : null;
    const news = useFocusOnNews(told);

    return (
        <>
            <div
                ref={news}
                tabIndex={-1}
                // As high in every state: else "Let this time go" moves up under the second press of a double press on "Stop".
                className="flex min-h-28 scroll-mt-24 scroll-mb-6 flex-col items-start gap-3 outline-none empty:hidden"
            >
                {told === 'saving' ||
                told === 'paying' ||
                told === 'opening' ? (
                    <p
                        role="status"
                        className="text-body-strong text-text-primary"
                    >
                        {t(`booking_steps.pay.${told}`)}
                    </p>
                ) : null}
                {told === 'opening' && desk.isLate ? (
                    <LookButton
                        desk={desk}
                        parts={parts}
                        label={t('booking_steps.failed.look')}
                    />
                ) : null}
                {told === 'saving' ? (
                    <Button variant="secondary" onClick={desk.stop}>
                        {t('booking_steps.pay.stop')}
                    </Button>
                ) : null}
                {told === 'refused' ? (
                    <>
                        <OtherErrors errors={errors} fields={[]} />
                        {children}
                    </>
                ) : null}
                {told === 'stopped' || told === 'by_page' ? (
                    <Alert
                        tone="info"
                        announce
                        title={t(
                            told === 'stopped'
                                ? 'booking_steps.pay.stopped'
                                : 'booking_steps.pay.stopped_by_page',
                        )}
                    />
                ) : null}
                {told === 'changed' ? (
                    <Alert
                        tone="warning"
                        announce
                        title={t('booking_steps.pay.changed')}
                    >
                        <div className="flex flex-col items-start gap-3">
                            <p>{t('booking_steps.pay.changed_body')}</p>
                            <LookButton
                                desk={desk}
                                parts={parts}
                                label={t('booking_steps.failed.look_let_go')}
                            />
                        </div>
                    </Alert>
                ) : null}
                {told === 'not_paid' ? (
                    <Alert
                        tone="info"
                        announce
                        title={t('booking_steps.failed.not_paid')}
                    />
                ) : null}
                {told === 'words' ? (
                    <Alert
                        tone="warning"
                        announce
                        title={t('booking_steps.pay.form_not_saved')}
                    >
                        {t('booking_steps.pay.form_not_saved_body')}
                    </Alert>
                ) : null}
                {told === 'recording' ? (
                    <Alert
                        tone="danger"
                        announce
                        title={t('booking_steps.pay.unsent_failed')}
                    />
                ) : null}
                {told === 'recording_lost' ? (
                    <Alert
                        tone="warning"
                        announce
                        title={t('booking_steps.pay.unsent_unknown')}
                    />
                ) : null}
            </div>
            {phase === 'idle' ? (
                <LostLine lost={desk.notOpened} what="next_page" />
            ) : null}
            {phase === 'idle' && doubt === 'left' ? (
                // Said in full at the top. "Back" of the browser opens the page where it was left, and that is here.
                <Alert tone="warning" title={t('booking_steps.pay.left')} />
            ) : null}
            {phase === 'idle' && doubt !== 'left' ? (
                <LostLine lost={doubt} what="payment">
                    <LookButton
                        desk={desk}
                        parts={parts}
                        label={t('booking_steps.failed.look')}
                    />
                </LostLine>
            ) : null}
        </>
    );
}

/** The way to find out what became of a payment: when it is paid or over, another page comes. */
function LookButton({
    desk,
    label,
    parts,
}: {
    desk: PayDesk;
    label: string;
    parts?: string[];
}) {
    const { look, looking } = useLook(parts);

    return (
        <Button
            variant="secondary"
            loading={looking}
            className={wrapButton}
            onClick={() => look(desk.settle)}
        >
            {label}
        </Button>
    );
}

/** The page was opened again in the window that sent a payment and never saw its answer. At the top: whoever comes back reads it. */
export function LeftWhilePaying({
    desk,
    parts,
}: {
    desk: PayDesk;
    parts?: string[];
}) {
    const { t } = useI18n();

    return (
        <Alert tone="warning" title={t('booking_steps.pay.left')}>
            <div className="flex flex-col items-start gap-3">
                <p>{t('booking_steps.pay.left_body')}</p>
                <LookButton
                    desk={desk}
                    parts={parts}
                    label={t('booking_steps.failed.look')}
                />
            </div>
        </Alert>
    );
}
