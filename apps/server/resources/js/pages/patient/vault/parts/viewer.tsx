// The pictures of a paper, one page at a time (PA-57): next, previous, bigger, smaller, download. A
// page is asked for when it is opened, so a report of 20 pages does not cost 20 pictures on a phone;
// a page that has been open stays loaded. A link that is too old, or a picture that does not open,
// gets fresh links first.
import { Download } from 'lucide-react';
import { useState } from 'react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { SignedPage, VaultItemPageProps } from '@/types/vault-pages';
import { download, useFreshLinks } from './fresh-links';
import { PageFrame } from './page-frame';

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
    return (
        <section
            aria-label={t('vault_pages.viewer.label')}
            className="flex min-w-0 flex-col gap-3"
        >
            <PageFrame
                page={current.page}
                total={pages.length}
                onTurn={turnTo}
                busy={waiting && !isLoaded}
                instead={
                    stopped ? (
                        <StateBlock
                            kind="error"
                            title={t('vault_pages.viewer.broken')}
                            message={t('vault_pages.viewer.broken_hint')}
                            onRetry={() => ask(() => setBroken(null))}
                            retrying={links.busy}
                            className="rounded-lg border border-border-default bg-surface-card"
                        />
                    ) : undefined
                }
            >
                {(width) => (
                    <>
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
                                    width,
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
                    </>
                )}
            </PageFrame>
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
