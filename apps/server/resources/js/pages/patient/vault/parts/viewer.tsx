// The pictures of a paper, one page at a time (PA-57): next, previous, bigger, smaller, download. A
// page is asked for when it is opened, so a report of 20 pages does not cost 20 pictures on a phone;
// a page that has been open stays loaded. A link that is too old, or a picture that does not open,
// gets fresh links first.
import {
    ChevronLeft,
    ChevronRight,
    Download,
    ZoomIn,
    ZoomOut,
} from 'lucide-react';
import { useState } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { IconButton } from '@/kit/actions/icon-button';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { SignedPage, VaultItemPageProps } from '@/types/vault-pages';
import { download, useFreshLinks } from './fresh-links';

const WIDTHS = ['w-full', 'w-[150%]', 'w-[200%]', 'w-[300%]'] as const;
const PERCENTS = [100, 150, 200, 300] as const;

export function Viewer({
    title,
    pages,
    linkMinutes,
    mayDownload,
}: Pick<VaultItemPageProps, 'title' | 'pages' | 'linkMinutes'> & {
    mayDownload: boolean;
}) {
    const { t } = useI18n();
    const links = useFreshLinks(pages, linkMinutes);
    const [open, setOpen] = useState(1);
    const [zoom, setZoom] = useState(0);
    /** The address each page was loaded from: fresh links do not load an open page again. */
    const [loaded, setLoaded] = useState<Record<number, string>>({});
    /** The links a picture did not open with; `asked` = these are the second ones already. */
    const [broken, setBroken] = useState<{
        pages: SignedPage[];
        asked: boolean;
    } | null>(null);
    const [waiting, setWaiting] = useState(false);
    const current = pages.find(({ page }) => page === open) ?? pages[0];

    const ask = (then?: () => void) => {
        setWaiting(true);
        links.refresh('pages', then, () => setWaiting(false));
    };
    const turnTo = (page: number) => {
        setOpen(page);
        setBroken(null);
        links.forget();

        if (!(page in loaded) && links.old()) {
            ask();
        }
    };
    const didNotOpen = () => {
        const again = broken !== null;
        setBroken({ pages, asked: again });

        // Back from another page brings the old links with it: ask once before saying anything.
        if (!again) {
            ask();
        }
    };
    const take = () => {
        if (!links.old()) {
            download(current.url);

            return;
        }

        links.refresh('pages', ({ props }) => {
            const fresh = (props as unknown as VaultItemPageProps).pages.find(
                ({ page }) => page === current.page,
            );

            if (fresh) {
                download(fresh.url);
            }
        });
    };

    if (links.gone) {
        return (
            <StateBlock
                kind="error"
                title={t('vault_pages.viewer.gone')}
                message={t('vault_pages.viewer.gone_hint')}
            />
        );
    }

    const addressOf = ({ page, url }: SignedPage) => loaded[page] ?? url;
    const isLoaded = current.page in loaded;
    const refused = broken?.asked === true && broken.pages === pages;
    // Opened pages stay in the page, hidden: taken out, the browser would ask for them again.
    const mounted = pages.filter(
        (picture) =>
            picture.page in loaded || (picture === current && !waiting),
    );
    const stopped = !isLoaded && (links.failed || refused);
    const position = t('vault_pages.viewer.page', {
        page: current.page,
        total: pages.length,
    });

    return (
        <section
            aria-label={t('vault_pages.viewer.label')}
            className="flex min-w-0 flex-col gap-3"
        >
            <div className="flex flex-wrap items-center gap-1">
                <p
                    role="status"
                    className="mr-auto text-body text-text-secondary"
                >
                    {position}
                </p>
                {/* One group: on a narrow phone the four go to the next line together. */}
                <div className="flex shrink-0 gap-1">
                    <IconButton
                        icon={ZoomOut}
                        label={t('vault_pages.viewer.smaller')}
                        disabled={zoom === 0}
                        onClick={() => setZoom((step) => step - 1)}
                    />
                    <IconButton
                        icon={ZoomIn}
                        label={t('vault_pages.viewer.bigger')}
                        disabled={zoom === WIDTHS.length - 1}
                        onClick={() => setZoom((step) => step + 1)}
                    />
                    {pages.length > 1 ? (
                        <>
                            <IconButton
                                icon={ChevronLeft}
                                label={t('vault_pages.viewer.previous')}
                                disabled={current.page === 1}
                                onClick={() => turnTo(current.page - 1)}
                            />
                            <IconButton
                                icon={ChevronRight}
                                label={t('vault_pages.viewer.next')}
                                disabled={current.page === pages.length}
                                onClick={() => turnTo(current.page + 1)}
                            />
                        </>
                    ) : null}
                </div>
            </div>
            {stopped ? (
                <StateBlock
                    kind="error"
                    title={t('vault_pages.viewer.broken')}
                    message={t('vault_pages.viewer.broken_hint')}
                    onRetry={() => ask(() => setBroken(null))}
                    retrying={links.busy}
                    className="rounded-lg border border-border-default bg-surface-card"
                />
            ) : (
                <div
                    role="group"
                    aria-label={t('vault_pages.viewer.size', {
                        percent: PERCENTS[zoom],
                    })}
                    aria-busy={(waiting && !isLoaded) || undefined}
                    // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- a picture made bigger scrolls; the keyboard must reach it (WCAG 2.1.1)
                    tabIndex={0}
                    className="max-h-[80vh] overflow-auto rounded-lg border border-border-default bg-surface-sunken"
                >
                    {waiting && !isLoaded ? (
                        <span
                            aria-hidden
                            className="block w-full animate-pulse bg-surface-sunken motion-reduce:animate-none"
                            style={{
                                aspectRatio: `${current.width} / ${current.height}`,
                            }}
                        />
                    ) : null}
                    {mounted.map((picture) => (
                        <img
                            key={`${picture.page} ${addressOf(picture)}`}
                            src={addressOf(picture)}
                            alt={t('vault_pages.viewer.alt', {
                                page: picture.page,
                                title,
                            })}
                            width={picture.width}
                            height={picture.height}
                            hidden={picture !== current}
                            className={cn(
                                'h-auto max-w-none',
                                WIDTHS[zoom],
                                picture !== current && 'hidden',
                            )}
                            onLoad={() => {
                                setBroken(null);
                                setLoaded((known) => ({
                                    ...known,
                                    [picture.page]: addressOf(picture),
                                }));
                            }}
                            onError={didNotOpen}
                        />
                    ))}
                </div>
            )}
            {links.failed && isLoaded ? (
                <Alert
                    tone="danger"
                    announce
                    title={t('vault_pages.viewer.download_failed')}
                />
            ) : null}
            {mayDownload ? (
                <Button
                    variant="secondary"
                    icon={Download}
                    loading={links.busy && !waiting}
                    onClick={take}
                    className={`self-start ${wrapButton}`}
                >
                    {t('vault_pages.viewer.download')}
                </Button>
            ) : null}
        </section>
    );
}
