// The error page of every web error (R15): rendered by App\Http\Errors\ErrorPages for 403, 404,
// 500 and 503, and by App\Core\Http\InvalidListQuery for 422, inside KitRoot only (no work-area
// menu: the user may not be signed in).
import { Head } from '@inertiajs/react';
import { ErrorPage } from '@/kit/feedback/error-page';
import type { ErrorStatus } from '@/kit/feedback/error-page';
import { useI18n } from '@/kit/i18n/i18n';

export default function ErrorScreen({ status }: { status: ErrorStatus }) {
    const { t } = useI18n();

    return (
        <>
            <Head title={t(`feedback.error_page.${status}.title`)} />
            <main
                id="main"
                className="min-h-svh bg-surface-page px-4 pb-10 text-text-primary"
            >
                <ErrorPage status={status} />
            </main>
        </>
    );
}
