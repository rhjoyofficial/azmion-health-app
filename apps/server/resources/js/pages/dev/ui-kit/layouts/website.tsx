// Layout demo: WebsiteLayout (WB-01, top menu, footer, no sidebar) in the chosen state.
import { Head, router } from '@inertiajs/react';
import { useI18n } from '@/kit/i18n/i18n';
import { PageStateBlock } from '@/kit/layouts/slots';
import { WebsiteLayout } from '@/kit/layouts/website-layout';
import { DemoCards, DemoStateLinks, demoState } from '../demo-content';
import type { DemoProps } from '../demo-content';

export default function WebsiteLayoutDemo({ state, switches }: DemoProps) {
    const { t } = useI18n();
    const current = demoState(state);

    return (
        <>
            <Head title={t('nav.demo.filled_title')} />
            <WebsiteLayout signInHref="/login" bookHref="/doctors">
                <div className="mx-auto max-w-6xl px-6 py-10 max-md:px-4">
                    <DemoStateLinks
                        layout="website"
                        state={current}
                        switches={switches}
                    />
                    <h1 className="mb-6 text-title text-text-primary">
                        {t('nav.demo.filled_title')}
                    </h1>
                    <PageStateBlock
                        state={current}
                        partialReason="offline_cached"
                        onRetry={() => router.reload()}
                    >
                        <DemoCards />
                    </PageStateBlock>
                </div>
            </WebsiteLayout>
        </>
    );
}
