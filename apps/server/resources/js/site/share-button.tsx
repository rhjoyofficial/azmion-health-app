// Copy or share the address of a page (plan-WP-10 decision 22): the canonical address of the server, the
// browser's clipboard, and the phone's own share sheet where there is one. No button of any network:
// those are trackers (BR-09).
import { Check, Link2, Share2 } from 'lucide-react';
import { useState, useSyncExternalStore } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';

const never = () => () => undefined;
const hasShareSheet = () => typeof navigator.share === 'function';

export function ShareButton({ url, title }: { url: string; title: string }) {
    const { t } = useI18n();
    const [state, setState] = useState<'idle' | 'copied' | 'failed'>('idle');
    const canShare = useSyncExternalStore(never, hasShareSheet, () => false);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(url);
            setState('copied');
        } catch {
            // An old browser or a page without https has no clipboard: the address itself is shown.
            setState('failed');
        }
    };

    // Closing the share sheet is a refusal of the browser's promise, not a fault.
    const share = () =>
        void navigator.share({ title, url }).catch(() => undefined);

    return (
        <div
            data-print="hide"
            className="flex max-w-full flex-wrap items-center gap-2 max-md:-ms-5"
        >
            {canShare ? (
                <Button variant="ghost" icon={Share2} onClick={share}>
                    {t('site.post.share')}
                </Button>
            ) : null}
            <Button
                variant="ghost"
                icon={state === 'copied' ? Check : Link2}
                onClick={() => void copy()}
            >
                {t('site.common.copy_link')}
            </Button>
            <div
                role="status"
                className="min-w-0 text-body text-text-secondary"
            >
                {state === 'copied' ? t('site.common.link_copied') : null}
                {state === 'failed' ? (
                    <>
                        {t('site.post.copy_failed')}{' '}
                        <span className="break-all text-text-primary select-all">
                            {url}
                        </span>
                    </>
                ) : null}
            </div>
        </div>
    );
}
