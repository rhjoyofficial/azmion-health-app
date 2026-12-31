// One shared paper with its pictures (plan-WP-18 decisions 14 and 42). The page keeps asking the
// server whether it is still shared (parts/share-check.ts); at a no the pictures, the title and the
// name go, and the page says why. There is no original PDF and no download (CR-30).
import { ImageOff } from 'lucide-react';
import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import type { ZoomStep } from '@/kit/content/zoom-steps';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { ValuesOfPaper } from '@/kit/vault/value-view';
import type { SharedItemPageProps } from '@/types/vault-pages';
import { CONSOLE, SharedColumn, SharingOver } from './parts/frame';
import { PaperKind } from './parts/paper-kind';
import { useDeadLink, useFreshPages } from './parts/share-check';
import { PageControls, PagesPane } from './parts/viewer';

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <dt className="text-caption-regular text-text-secondary">
                {label}
            </dt>
            <dd className="text-body break-words text-text-primary">
                {children}
            </dd>
        </div>
    );
}

export default function SharedItem({
    personName,
    kind,
    title,
    occurredOn,
    pages,
    values,
    linkMinutes,
    secondsLeft,
    backUrl,
}: SharedItemPageProps) {
    const { t } = useI18n();
    const check = useFreshPages(pages, linkMinutes, secondsLeft);
    const [size, setSize] = useState<ZoomStep>(100);
    const frames = useRef(new Map<number, HTMLElement>());
    // The way back is a 404 too: this patient shares nothing with the doctor any more.
    const [nothingLeft, setNothingLeft] = useState(false);
    useDeadLink(() => setNothingLeft(true));

    const tab = t('console_vault.paper.tab');
    const back = { href: backUrl, label: t('console_vault.paper.back') };

    const refusal = nothingLeft ? 'ended' : check.refusal;

    if (refusal) {
        return (
            <AuthWorkArea {...CONSOLE} title={tab}>
                <SharingOver refusal={refusal} tab={tab} />
            </AuthWorkArea>
        );
    }

    const ask = () => check.ask('pages');
    const goTo = (page: number) => {
        const frame = frames.current.get(page);
        frame?.focus({ preventScroll: true });
        frame?.scrollIntoView({ block: 'start' });
    };

    return (
        <AuthWorkArea {...CONSOLE} title={title}>
            <SharedColumn tab={tab} back={back}>
                <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_18rem]">
                    <section
                        aria-label={t('console_vault.paper.about')}
                        className="flex min-w-0 flex-col gap-5 rounded-md border border-border-default bg-surface-card p-4 lg:order-last"
                    >
                        <h2 className="text-h2 text-text-primary">
                            {t('console_vault.paper.about')}
                        </h2>
                        <dl className="grid gap-3 sm:max-lg:grid-cols-3">
                            <Fact label={t('console_vault.paper.patient')}>
                                {personName}
                            </Fact>
                            <Fact label={t('console_vault.papers.kind')}>
                                <PaperKind kind={kind} />
                            </Fact>
                            <Fact label={t('console_vault.papers.date')}>
                                <DateText value={occurredOn} />
                            </Fact>
                        </dl>
                        {pages.length > 0 ? (
                            <PageControls
                                pages={pages}
                                size={size}
                                onSize={setSize}
                                onGo={goTo}
                            />
                        ) : null}
                    </section>
                    {/* The warning and the pictures share the height of the window: one scroll, not two. */}
                    <div className="flex min-w-0 flex-col gap-4 lg:max-h-[calc(100svh-11rem)]">
                        {check.failed ? (
                            <Alert
                                tone="warning"
                                announce
                                title={t('console_vault.viewer.unsure')}
                            >
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    {t('console_vault.viewer.unsure_hint')}
                                    <Button
                                        variant="secondary"
                                        size="sm"
                                        loading={check.busy}
                                        onClick={ask}
                                    >
                                        {t('common.actions.retry')}
                                    </Button>
                                </div>
                            </Alert>
                        ) : null}
                        {pages.length > 0 ? (
                            <PagesPane
                                title={title}
                                pages={pages}
                                size={size}
                                frames={frames}
                                failed={check.failed}
                                busy={check.busy}
                                onAsk={ask}
                            />
                        ) : (
                            <div className="rounded-md border border-border-default bg-surface-card">
                                <StateBlock
                                    kind="empty"
                                    icon={ImageOff}
                                    title={t('console_vault.paper.no_picture')}
                                    message={t(
                                        'console_vault.paper.no_picture_hint',
                                    )}
                                />
                            </div>
                        )}
                    </div>
                </div>
                {values.length > 0 ? (
                    <section
                        aria-label={t('vault_values.view.from_paper')}
                        className="flex min-w-0 flex-col gap-3 rounded-md border border-border-default bg-surface-card p-4"
                    >
                        <h2 className="text-h2 text-text-primary">
                            {t('vault_values.view.from_paper')}
                        </h2>
                        <ValuesOfPaper values={values} />
                    </section>
                ) : null}
            </SharedColumn>
        </AuthWorkArea>
    );
}
