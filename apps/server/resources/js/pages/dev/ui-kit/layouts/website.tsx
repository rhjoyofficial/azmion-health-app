// Layout demo: WebsiteLayout (WB-01, top menu, footer, no sidebar) in the chosen state, inside the
// SiteShell of the public website, so the language switch is links here too.
import { Head, router } from '@inertiajs/react';
import { useI18n } from '@/kit/i18n/i18n';
import { PageStateBlock } from '@/kit/layouts/page-state';
import { SiteShell } from '@/site/site-shell';
import { DemoCards, DemoStateLinks, demoState } from '../demo-content';
import type { DemoProps } from '../demo-content';

const languageHrefs = {
    bn: '/dev/ui-kit/layouts/website?lang=bn',
    en: '/dev/ui-kit/layouts/website?lang=en',
};

export default function WebsiteLayoutDemo({ state, switches }: DemoProps) {
    const { t } = useI18n();
    const current = demoState(state);

    return (
        <>
            <Head title={t('nav.demo.filled_title')} />
            <SiteShell frame={{ languageHrefs }}>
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
            </SiteShell>
        </>
    );
}
