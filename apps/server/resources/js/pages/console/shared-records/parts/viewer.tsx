// The pictures of a shared paper, all pages under each other in one pane, as a doctor reads a
// report. A page far below is loaded when it comes near (each one is decrypted on the server). A
// picture that is on the screen stays as it is when new links arrive; only a page that is not
// loaded yet takes the new link. There is no download button (plan-WP-18 decision 14).
import { ZoomIn, ZoomOut } from 'lucide-react';
import { useId, useState } from 'react';
import type { RefObject } from 'react';
import { Button } from '@/kit/actions/button';
import { IconButton } from '@/kit/actions/icon-button';
import { ZOOM_STEPS } from '@/kit/content/zoom-steps';
import type { ZoomStep } from '@/kit/content/zoom-steps';
import { Spinner } from '@/kit/feedback/spinner';
import { StateBlock } from '@/kit/feedback/state-block';
import { formatNumber } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { SignedPage } from '@/types/vault-pages';

/** The frame of each page, by its number. */
export type PageFrames = RefObject<Map<number, HTMLElement>>;

/** The buttons beside the pages: go to one, make them bigger or smaller. */
export function PageControls({
    pages,
    size,
    onSize,
    onGo,
}: {
    pages: SignedPage[];
    size: ZoomStep;
    onSize: (size: ZoomStep) => void;
    onGo: (page: number) => void;
}) {
    const { t, digits, grouping } = useI18n();
    const goLabel = useId();
    const sizeLabel = useId();
    const step = ZOOM_STEPS.indexOf(size);

    return (
        <div className="flex flex-wrap gap-x-8 gap-y-5 lg:flex-col">
            {pages.length > 1 ? (
                <nav aria-labelledby={goLabel} className="flex flex-col gap-2">
                    <p id={goLabel} className="text-label text-text-secondary">
                        {t('console_vault.viewer.pages')}
                    </p>
                    <ul className="flex flex-wrap gap-2">
                        {pages.map(({ page }) => (
                            <li key={page}>
                                <Button
                                    variant="secondary"
                                    aria-label={t('console_vault.viewer.go', {
                                        page,
                                    })}
                                    onClick={() => onGo(page)}
                                    className="min-w-touch px-2"
                                >
                                    {formatNumber(page, { digits, grouping })}
                                </Button>
                            </li>
                        ))}
                    </ul>
                </nav>
            ) : null}
            <div
                role="group"
                aria-labelledby={sizeLabel}
                className="flex flex-col gap-1"
            >
                <p id={sizeLabel} className="text-label text-text-secondary">
                    {t('console_vault.viewer.size')}
                </p>
                <div className="flex items-center gap-1">
                    <IconButton
                        icon={ZoomOut}
                        label={t('console_vault.viewer.smaller')}
                        disabled={step === 0}
                        onClick={() => onSize(ZOOM_STEPS[step - 1])}
                    />
                    <p
                        role="status"
                        className="min-w-14 text-center text-body text-text-primary tabular-nums"
                    >
                        {t('console_vault.viewer.percent', { percent: size })}
                    </p>
                    <IconButton
                        icon={ZoomIn}
                        label={t('console_vault.viewer.bigger')}
                        disabled={step === ZOOM_STEPS.length - 1}
                        onClick={() => onSize(ZOOM_STEPS[step + 1])}
                    />
                </div>
            </div>
        </div>
    );
}

type PictureProps = {
    /** The newest link of this page. */
    picture: SignedPage;
    alt: string;
    /** The last question for new links got no answer. */
    failed: boolean;
    busy: boolean;
    onAsk: () => void;
};

function PagePicture({ picture, alt, failed, busy, onAsk }: PictureProps) {
    const { t } = useI18n();
    const [now, setNow] = useState<{
        /** The link in use. */
        picture: SignedPage;
        state: 'opening' | 'open' | 'missed';
        misses: number;
    }>({ picture, state: 'opening', misses: 0 });

    if (now.picture !== picture && now.state !== 'open') {
        setNow({ ...now, picture, state: 'opening' });
    }

    if (now.state === 'missed' && (failed || now.misses > 1)) {
        return (
            <StateBlock
                kind="error"
                title={t('console_vault.viewer.broken')}
                message={t('console_vault.viewer.broken_hint')}
                onRetry={onAsk}
                retrying={busy}
            />
        );
    }

    return (
        <div
            className="relative bg-surface-card"
            style={{ aspectRatio: `${picture.width} / ${picture.height}` }}
        >
            {now.state === 'open' ? null : (
                <p className="absolute inset-x-0 top-0 flex items-center justify-center gap-2 p-6 text-body text-text-secondary">
                    <Spinner decorative size="sm" />
                    {t('console_vault.viewer.opening')}
                </p>
            )}
            {now.state === 'missed' ? null : (
                <img
                    src={now.picture.url}
                    alt={alt}
                    width={picture.width}
                    height={picture.height}
                    loading="lazy"
                    decoding="async"
                    onLoad={() => setNow({ ...now, state: 'open' })}
                    onError={() => {
                        setNow({
                            ...now,
                            state: 'missed',
                            misses: now.misses + 1,
                        });

                        // Once by itself: the link may only be too old. After that the doctor
                        // decides.
                        if (now.misses === 0) {
                            onAsk();
                        }
                    }}
                    className="relative h-auto w-full"
                />
            )}
        </div>
    );
}

export function PagesPane({
    title,
    pages,
    size,
    frames,
    ...asking
}: {
    title: string;
    pages: SignedPage[];
    size: ZoomStep;
    frames: PageFrames;
} & Pick<PictureProps, 'failed' | 'busy' | 'onAsk'>) {
    const { t } = useI18n();
    const total = pages.length;

    return (
        <div
            role="group"
            aria-label={t('console_vault.viewer.label')}
            // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- the pane scrolls both ways; the keyboard must reach it (WCAG 2.1.1)
            tabIndex={0}
            className="min-h-0 overflow-auto rounded-md border border-border-default bg-surface-sunken p-3"
        >
            <div className="flex flex-col gap-4" style={{ width: `${size}%` }}>
                {pages.map((picture) => {
                    const { page } = picture;

                    return (
                        <figure
                            key={page}
                            aria-label={t('console_vault.viewer.position', {
                                page,
                                total,
                            })}
                            tabIndex={-1}
                            ref={(frame) => {
                                if (frame) {
                                    frames.current.set(page, frame);
                                } else {
                                    frames.current.delete(page);
                                }
                            }}
                            // At 100 % a small photo keeps its own size instead of being blown up.
                            style={{
                                maxWidth:
                                    size === 100 ? picture.width : undefined,
                            }}
                            className="mx-auto w-full max-lg:scroll-mt-32"
                        >
                            <p
                                aria-hidden
                                className="pb-1 text-caption-regular text-text-secondary"
                            >
                                {t('console_vault.viewer.position', {
                                    page,
                                    total,
                                })}
                            </p>
                            <PagePicture
                                picture={picture}
                                alt={t('console_vault.viewer.alt', {
                                    title,
                                    page,
                                    total,
                                })}
                                {...asking}
                            />
                        </figure>
                    );
                })}
            </div>
        </div>
    );
}
