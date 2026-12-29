// The login ended while something of the health records was on its way (walk of 26 Dec, M1). What is on the
// page lives in the memory of this tab only, pictures of a paper among it, so the page stays open and
// the sign-in happens beside it, in a new tab. What was pressed is pressed again after that.
import { http } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { isSignInPage } from '@/lib/forget-history';
import { keepMyself } from '@/lib/page-activity';

export function SignedOutNote() {
    const { t } = useI18n();

    return (
        <Alert tone="danger" announce title={t('auth.signed_out')}>
            {t('vault_pages.signed_out_hint')}{' '}
            <a
                href="/app/sign-in"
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

/**
 * For one visit that must not be answered with the sign-in page over this one: it is stopped before Inertia
 * shows that page, and `signedOut` is told. Spread the options in, and call `end` when the visit has finished.
 */
export function stayAtSignIn(signedOut: () => void): {
    options: Pick<VisitOptions, 'onCancelToken'>;
    end: () => void;
} {
    let stop: (() => void) | null = null;
    const letGo = keepMyself();
    const unwatch = http.onResponse((response) => {
        if (isSignInPage(response)) {
            signedOut();
            stop?.();
        }

        return response;
    });

    return {
        options: {
            onCancelToken: (token) => {
                stop = () => token.cancel();
            },
        },
        end: () => {
            letGo();
            unwatch();
        },
    };
}
