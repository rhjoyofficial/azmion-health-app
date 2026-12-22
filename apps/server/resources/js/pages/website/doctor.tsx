// WB-05: a stub of round 1 (the shell and a heading); E2 builds the page.
import { useI18n } from '@/kit/i18n/i18n';
import { StubPage } from '@/site/stub-page';

export default function Doctor() {
    const { t } = useI18n();

    return <StubPage heading={t('site.doctors.heading')} />;
}
