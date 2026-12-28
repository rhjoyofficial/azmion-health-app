// The error page of every web error (R15): rendered by App\Http\Errors\ErrorPages for 403, 404,
// 500 and 503, and by App\Core\Http\InvalidListQuery for 422, inside KitRoot only (no work-area
// menu: the user may not be signed in).
import { Head, router } from '@inertiajs/react';
import { useEffect } from 'react';
import { ErrorPage } from '@/kit/feedback/error-page';
import type { ErrorStatus } from '@/kit/feedback/error-page';
import { useI18n } from '@/kit/i18n/i18n';

export default function ErrorScreen({
    status,
    lastPage = null,
    wrongArea,
}: {
    status: ErrorStatus;
    /** After a write: the page it was sent from. The address of a write answers no GET, so it is not asked for again. */
    lastPage?: string | null;
    /** The address is of another area than the login (EnsureSurface): the words of the server, and the own start page. */
    wrongArea?: { title: string; message: string; homeUrl: string };
}) {
    const { t } = useI18n();

    // The reload of the browser itself, and a bookmark.
    useEffect(() => {
        if (lastPage !== null) {
            router.replace({
                url: lastPage,
                preserveScroll: true,
                preserveState: true,
            });
        }
    }, [lastPage]);

    return (
        <>
            <Head
                title={
                    wrongArea?.title ?? t(`feedback.error_page.${status}.title`)
                }
            />
            <main
                id="main"
                className="min-h-svh bg-surface-page px-4 pb-10 text-text-primary"
            >
                <ErrorPage
                    status={status}
                    words={wrongArea}
                    homeHref={wrongArea?.homeUrl}
                    onReload={
                        lastPage === null
                            ? undefined
                            : () => router.visit(lastPage, { replace: true })
                    }
                />
            </main>
        </>
    );
}
