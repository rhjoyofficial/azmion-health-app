// WB-29, the website's own error page: a stub of round 1 (the shell and a heading); E1 builds the page.
import { useI18n } from '@/kit/i18n/i18n';
import { StubPage } from '@/site/stub-page';

export default function SiteError() {
    const { t } = useI18n();

    return <StubPage heading={t('site.seo.not_found_title')} />;
}
