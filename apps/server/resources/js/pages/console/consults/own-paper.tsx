// One signed paper of this doctor when the days of reading are over (plan-WP-17 decision 26). It is here so that something dangerous can
// always be stopped by the one who signed it. HEALTH DATA: nothing else of the patient, and the tab has one fixed word.
import { Head, router } from '@inertiajs/react';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { SignedCard } from '@/kit/rx/end-parts';
import { WordsView } from '@/kit/rx/words-view';
import type { RxOwnPaperProps } from '@/types/prescriptions-pages';

export default function OwnPaper({
    signed,
    words,
    reasonMinChars,
}: RxOwnPaperProps) {
    const { t } = useI18n();

    return (
        <AuthWorkArea
            surface="console"
            title={t('rx_page.title')}
            activeKey="bookings"
        >
            <Head title={t('rx_page.title')} />
            <div className="mx-auto flex w-full max-w-[900px] flex-col gap-6">
                <header className="flex flex-col gap-2">
                    <h2 className="text-h2 wrap-anywhere text-text-primary">
                        {t('rx_page.own.title', { number: signed.number })}
                    </h2>
                    <p className="text-body text-text-secondary">
                        {t('rx_page.own.hint')}
                    </p>
                </header>
                <SignedCard
                    signed={signed}
                    isChanging={false}
                    mayChange={false}
                    minLength={reasonMinChars}
                    onDone={() => router.reload()}
                />
                <WordsView words={words} />
            </div>
        </AuthWorkArea>
    );
}
