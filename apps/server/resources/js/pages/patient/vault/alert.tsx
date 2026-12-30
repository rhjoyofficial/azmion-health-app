// The page of one dangerous value that no doctor has answered in time (plan-WP-18 decision 36 c). The SMS leads here.
import { Link } from '@inertiajs/react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { VaultFrame } from '@/kit/vault/vault-frame';
import type { VaultAlertPageProps } from '@/types/vault-pages';
import { PatientAlertView } from './parts/patient-alert';

export default function VaultAlert(props: VaultAlertPageProps) {
    const { t } = useI18n();

    return (
        <VaultFrame
            title={t('vault_pages.alert.title_of', { name: props.personName })}
            documentTitle={t('vault_pages.alert.title')}
            barName={props.barName}
        >
            <PatientAlertView alert={props.alert} />
            <Button
                asChild
                variant="secondary"
                className={`self-start ${wrapButton}`}
            >
                <Link href={props.valuesUrl}>
                    {t('vault_pages.alert.values')}
                </Link>
            </Button>
        </VaultFrame>
    );
}
