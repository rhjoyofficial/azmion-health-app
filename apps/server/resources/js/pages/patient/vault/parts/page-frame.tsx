// One page of a paper at a time, as in PA-57: which page it is, bigger, smaller, back and on. The
// picture grows inside its frame and never pushes the page of the phone wide. The same frame
// shows a paper that is stored (viewer.tsx) and one that is about to be sent (add.tsx).
import { ChevronLeft, ChevronRight, ZoomIn, ZoomOut } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { IconButton } from '@/kit/actions/icon-button';
import { ZOOM_STEPS } from '@/kit/content/zoom-steps';
import type { ZoomStep } from '@/kit/content/zoom-steps';
import { useI18n } from '@/kit/i18n/i18n';

const WIDTHS: Record<ZoomStep, string> = {
    100: 'w-full',
    150: 'w-[150%]',
    200: 'w-[200%]',
    300: 'w-[300%]',
};

export function PageFrame({
    page,
    total,
    onTurn,
    busy = false,
    instead,
    children,
}: {
    page: number;
    total: number;
    onTurn: (page: number) => void;
    busy?: boolean;
    /** Stands in the place of the picture, for example the words that it did not open. */
    instead?: ReactNode;
    /** The picture, with the class of its width. */
    children: (width: string) => ReactNode;
}) {
    const { t } = useI18n();
    const [zoom, setZoom] = useState(0);

    return (
        <>
            <div className="flex flex-wrap items-center gap-1">
                <p
                    role="status"
                    className="mr-auto text-body text-text-secondary"
                >
                    {t('vault_pages.viewer.page', { page, total })}
                </p>
                {/* One group: on a narrow phone the four go to the next line together; with very large text they take two. */}
                <div className="flex min-w-0 flex-wrap gap-1">
                    <IconButton
                        icon={ZoomOut}
                        label={t('vault_pages.viewer.smaller')}
                        disabled={zoom === 0}
                        onClick={() => setZoom((step) => step - 1)}
                    />
                    <IconButton
                        icon={ZoomIn}
                        label={t('vault_pages.viewer.bigger')}
                        disabled={zoom === ZOOM_STEPS.length - 1}
                        onClick={() => setZoom((step) => step + 1)}
                    />
                    {total > 1 ? (
                        <>
                            <IconButton
                                icon={ChevronLeft}
                                label={t('vault_pages.viewer.previous')}
                                disabled={page === 1}
                                onClick={() => onTurn(page - 1)}
                            />
                            <IconButton
                                icon={ChevronRight}
                                label={t('vault_pages.viewer.next')}
                                disabled={page === total}
                                onClick={() => onTurn(page + 1)}
                            />
                        </>
                    ) : null}
                </div>
            </div>
            {instead ?? (
                <div
                    role="group"
                    aria-label={t('vault_pages.viewer.size', {
                        percent: ZOOM_STEPS[zoom],
                    })}
                    aria-busy={busy || undefined}
                    // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- a picture made bigger scrolls; the keyboard must reach it (WCAG 2.1.1)
                    tabIndex={0}
                    className="max-h-[80vh] overflow-auto rounded-lg border border-border-default bg-surface-sunken"
                >
                    {children(WIDTHS[ZOOM_STEPS[zoom]])}
                </div>
            )}
        </>
    );
}
