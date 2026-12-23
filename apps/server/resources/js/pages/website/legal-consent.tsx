// The texts a patient agrees to at the sign-up (plan-WP-10 decision 23), each with its version, so that a
// person can compare it with the text they accepted. A draft says so, on every printed page too.
import { FileText } from 'lucide-react';
import { DraftMark } from '@/kit/display/draft-mark';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { ContentPage } from '@/site/content-page';
import { LegalSheet } from '@/site/legal-sheet';
import { PrintButton } from '@/site/print-button';
import { Band, PageHeader } from '@/site/section';
import type { SiteLegalConsentPageProps } from '@/types/site-pages';

export default function LegalConsent({
    site,
    seo,
    texts,
}: SiteLegalConsentPageProps) {
    const { t } = useI18n();

    return (
        <ContentPage site={site} seo={seo}>
            <Band className="pt-12 max-md:pt-6">
                <div className="mx-auto flex max-w-[53rem] flex-col gap-8 max-md:gap-5">
                    <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
                        <PageHeader title={t('site.legal.consent_heading')} />
                        {texts.length > 0 ? <PrintButton /> : null}
                    </div>
                    {texts.length === 0 ? (
                        <StateBlock
                            kind="empty"
                            icon={FileText}
                            title={t('site.legal.empty_title')}
                        />
                    ) : null}
                    {texts.map((text, index) => (
                        <LegalSheet
                            key={index}
                            isDraft={text.isDraft}
                            draftLineClassName="px-6 max-md:px-4"
                            className="overflow-hidden rounded-lg border border-border-default bg-surface-card"
                        >
                            <section className="flex flex-col gap-4 p-6 max-md:p-4">
                                <div className="flex flex-col gap-1">
                                    <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                        <h2 className="max-w-full text-h1 break-words text-text-primary">
                                            {text.title}
                                        </h2>
                                        {text.isDraft ? <DraftMark /> : null}
                                    </div>
                                    <p className="text-body text-text-secondary">
                                        {t('site.legal.version', {
                                            n: text.version,
                                        })}
                                    </p>
                                </div>
                                {text.paragraphs.map((paragraph, place) => (
                                    <p
                                        key={place}
                                        className="text-body-l break-words whitespace-pre-line text-text-primary"
                                    >
                                        {paragraph}
                                    </p>
                                ))}
                            </section>
                        </LegalSheet>
                    ))}
                </div>
            </Band>
        </ContentPage>
    );
}
