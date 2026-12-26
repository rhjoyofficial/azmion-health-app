// Nobody is signed in any more, and something of this page did not reach the server. What is on the page lives in this tab only
// (typed words, the chosen film), so the page stays open and the sign-in happens beside it, in a new tab. Said with the words of the
// health records (kit/vault/signed-out.tsx of WP-18a).
import { usePage } from '@inertiajs/react';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

export function SignedOutNote() {
    const { t } = useI18n();
    const { url } = usePage();

    return (
        <Alert tone="danger" announce title={t('auth.signed_out')}>
            {t('videos_common.signed_out_hint')}{' '}
            <a
                href={
                    url.startsWith('/admin/')
                        ? '/admin/sign-in'
                        : '/console/sign-in'
                }
                target="_blank"
                rel="noreferrer"
                className="text-body-strong text-text-link underline"
            >
                {t('auth.sign_in_again')}
                <span className="sr-only"> ({t('auth.new_tab')})</span>
            </a>
        </Alert>
    );
}
