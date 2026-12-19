// plan-WP-07 decision 14: after a sign-in with a recovery code, the first page that draws this
// banner says "Set up your authenticator again", with the codes left and a link to the security
// page. The server shares `notices.recoveryCodeUsed` on that one page only, and only on the pages
// listed in app/Core/Ui/RecoveryCodeNotice.php (PAGES): mount this banner in another frame or
// page and that list must follow (RecoveryCodeNoticeKeptTest fails until it does).
import { Link, usePage } from '@inertiajs/react';
import { Banner } from '@/kit/feedback/banner';
import { useI18n } from '@/kit/i18n/i18n';

type SharedNotices = {
    notices?: { recoveryCodeUsed?: number | null } | null;
};

export function RecoveryCodeBanner({
    securityHref,
    className,
}: {
    securityHref: string;
    className?: string;
}) {
    const { t } = useI18n();
    const { props } = usePage();
    const left = (props as unknown as SharedNotices).notices?.recoveryCodeUsed;

    if (typeof left !== 'number') {
        return null;
    }

    return (
        <Banner
            kind="info"
            className={className}
            title={t('auth.recovery_used.title')}
            message={
                <>
                    <span>{t('auth.recovery_used.body', { count: left })}</span>{' '}
                    <Link
                        href={securityHref}
                        className="text-body-strong text-text-link underline"
                    >
                        {t('auth.recovery_used.link')}
                    </Link>
                </>
            }
        />
    );
}
