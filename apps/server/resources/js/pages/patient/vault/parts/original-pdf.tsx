// The original PDF of a paper, for the own side only (plan-WP-18 decision 7, CR-30). Nobody checked
// it for viruses, and that is said before the button, not after.
import { FileDown } from 'lucide-react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { VaultItemOwnSide, VaultItemPageProps } from '@/types/vault-pages';
import { download, useFreshLinks } from './fresh-links';

export function OriginalPdf({
    own,
    linkMinutes,
    onGone,
}: {
    own: VaultItemOwnSide;
    linkMinutes: number;
    onGone: () => void;
}) {
    const { t } = useI18n();
    const links = useFreshLinks(own, linkMinutes, onGone);
    const { original } = own;

    if (original === null) {
        return null;
    }

    const { url } = original;

    if (url === null) {
        return (
            <p className="text-body text-text-secondary">
                {t('vault_pages.original.not_kept')}
            </p>
        );
    }

    const take = () => {
        if (!links.old()) {
            download(url);

            return;
        }

        links.refresh('own', ({ props }) => {
            const fresh = (props as unknown as VaultItemPageProps).own?.original
                ?.url;

            if (fresh) {
                download(fresh);
            }
        });
    };

    return (
        <div className="flex flex-col items-start gap-3">
            <Alert
                tone="warning"
                title={t('vault_pages.original.unchecked')}
                className="w-full"
            >
                {t('vault_pages.original.unchecked_hint')}
            </Alert>
            {links.failed ? (
                <Alert
                    tone="danger"
                    announce
                    title={t('vault_pages.viewer.download_failed')}
                    className="w-full"
                />
            ) : null}
            <Button
                variant="secondary"
                icon={FileDown}
                loading={links.busy}
                onClick={take}
                className={wrapButton}
            >
                {t('vault_pages.original.download')}
            </Button>
        </div>
    );
}
