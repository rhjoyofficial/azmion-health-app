// WB-29, the website's own error page (404, 429, 500, 503): a stub of round 1 (the shell and the words of
// its status); E1 builds the page.
import type { ErrorStatus } from '@/kit/feedback/error-page';
import { useI18n } from '@/kit/i18n/i18n';
import { StubPage } from '@/site/stub-page';

export default function SiteError({ status = 404 }: { status?: ErrorStatus }) {
    const { t } = useI18n();

    return <StubPage heading={t(`feedback.error_page.${status}.title`)} />;
}
