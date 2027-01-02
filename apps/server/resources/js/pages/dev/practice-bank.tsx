// The bank page of our own (plan-WP-13 decision 2): on a developer's computer it stands where the page of the payment company will be.
// Each button is something a bank can do. The server settles nothing here; it asks the "bank" afterwards, as it does with the real one.
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { SkipLink } from '@/kit/navigation/bars';
import { BrandLogo } from '@/kit/navigation/brand-logo';
import type { PracticeBankPage, PracticeButton } from '@/types/payment-pages';

export default function PracticeBank({
    totalTaka,
    payBy,
    buttons,
    pressUrl,
    backUrl,
}: PracticeBankPage) {
    const { t } = useI18n();
    const format = useFormat();
    const [pressed, setPressed] = useState<PracticeButton | null>(null);

    const press = (button: PracticeButton) =>
        router.post(
            pressUrl,
            { button },
            {
                onStart: () => setPressed(button),
                onFinish: () => setPressed(null),
            },
        );

    return (
        <div className="flex min-h-svh flex-col bg-surface-page">
            <Head title={t('dev.bank.title')} />
            <SkipLink />
            <header className="border-b border-border-default bg-surface-card">
                <div className="mx-auto flex max-w-xl items-center gap-3 px-4 py-3">
                    <BrandLogo size="sm" />
                    <Badge tone="sample">{t('dev.bank.badge')}</Badge>
                </div>
            </header>
            <main
                id="main"
                tabIndex={-1}
                className="mx-auto flex w-full max-w-xl flex-1 flex-col gap-6 p-6 outline-none max-md:p-4"
            >
                <h1 className="text-h1 text-text-primary">
                    {t('dev.bank.title')}
                </h1>
                <Alert tone="warning" title={t('dev.bank.warning_title')}>
                    {t('dev.bank.warning_body')}
                </Alert>
                <p className="text-body text-text-primary">
                    {t('dev.bank.sum', {
                        amount: format.money(totalTaka),
                        time: format.moment(payBy),
                    })}
                </p>
                <ul className="flex flex-col gap-3">
                    {buttons.map((button) => (
                        <li key={button}>
                            <Button
                                className="w-full"
                                variant={
                                    button === 'paid' ? 'primary' : 'secondary'
                                }
                                loading={pressed === button}
                                disabled={pressed !== null}
                                onClick={() => press(button)}
                            >
                                {t(`dev.bank.button.${button}`)}
                            </Button>
                        </li>
                    ))}
                </ul>
                <Button variant="ghost" asChild>
                    <a href={backUrl}>{t('dev.bank.back')}</a>
                </Button>
            </main>
        </div>
    );
}
