// WB-09, the consent texts: a stub of round 1 (the shell and a heading); E1 builds the page.
import { useI18n } from '@/kit/i18n/i18n';
import { StubPage } from '@/site/stub-page';

export default function LegalConsent() {
    const { t } = useI18n();

    return <StubPage heading={t('site.legal.consent_heading')} />;
}
