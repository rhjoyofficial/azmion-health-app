// The measured values of a person (plan-WP-18 decisions 26, 29 and 36): what the last save came to, the latest value of each kind, and
// the form for numbers copied from a report or measured at home. With a report in the address the form stands first.
import { Link } from '@inertiajs/react';
import { Activity } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { AccountCard } from '@/kit/accounts/account-page';
import { Alert } from '@/kit/feedback/alert';
import { EmergencyButton } from '@/kit/feedback/emergency';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { ValueView } from '@/kit/vault/value-view';
import { VaultFrame } from '@/kit/vault/vault-frame';
import type {
    ValueRow,
    ValuesSaved,
    VaultValuesPageProps,
} from '@/types/vault-pages';
import { AlertBanner } from './parts/alert-banner';
import { PatientAlertView } from './parts/patient-alert';
import { ValuesForm } from './parts/values-form';

/** The state itself, not only "saved": asked, or the whole emergency block at once. It takes the focus, so it is read out. */
function SavedAnswer({ saved }: { saved: ValuesSaved }) {
    const { t } = useI18n();
    const place = useRef<HTMLDivElement>(null);
    useEffect(() => {
        place.current?.focus();
    }, [saved]);

    return (
        <div
            ref={place}
            tabIndex={-1}
            role="group"
            aria-label={t('vault_pages.values.saved', { count: saved.count })}
            className="flex flex-col gap-4 rounded-md outline-none focus-visible:outline-solid"
        >
            <Alert
                tone="success"
                title={t('vault_pages.values.saved', { count: saved.count })}
            />
            {saved.warnings.map((words) => (
                <Alert key={words} tone="danger" title={words} />
            ))}
            {saved.alert === 'asked' ? (
                <Alert tone="warning" title={t('vault_pages.values.asked')}>
                    <p>{t('vault_pages.values.asked_hint')}</p>
                    <div className="mt-3">
                        <EmergencyButton />
                    </div>
                </Alert>
            ) : null}
            {saved.emergency === null ? null : (
                <PatientAlertView alert={saved.emergency} />
            )}
        </div>
    );
}

function Latest({ values }: { values: ValueRow[] }) {
    const { t } = useI18n();

    if (values.length === 0) {
        return (
            <StateBlock
                kind="empty"
                icon={Activity}
                title={t('vault_pages.values.empty')}
                message={t('vault_pages.values.empty_hint')}
            />
        );
    }

    return (
        <ul
            aria-label={t('vault_pages.values.latest')}
            className="grid gap-3 md:grid-cols-2"
        >
            {values.map((value) => (
                <li
                    key={value.historyUrl ?? value.name}
                    className="min-w-0 rounded-lg border border-border-default bg-surface-card p-4"
                >
                    <ValueView value={value}>
                        {value.historyUrl === null ? null : (
                            <Link
                                href={value.historyUrl}
                                aria-label={`${value.name}: ${t('vault_pages.values.history')}`}
                                className="inline-flex min-h-touch items-center self-start text-label text-text-link underline-offset-4 hover:underline"
                            >
                                {t('vault_pages.values.history')}
                            </Link>
                        )}
                    </ValueView>
                </li>
            ))}
        </ul>
    );
}

export default function VaultValues(props: VaultValuesPageProps) {
    const { t } = useI18n();
    const { form, saved } = props;
    const card =
        form === null ? null : (
            <AccountCard
                title={
                    form.paper === null
                        ? t('vault_pages.values.form_home')
                        : t('vault_pages.values.form_report', {
                              title: form.paper.title,
                          })
                }
            >
                {form.isOpen ? (
                    <ValuesForm form={form} />
                ) : (
                    <Alert tone="info" title={t('vault_pages.values.closed')}>
                        {t('vault_pages.values.closed_hint')}
                    </Alert>
                )}
            </AccountCard>
        );
    const paperFirst = form !== null && form.paper !== null;

    return (
        <VaultFrame
            title={t('vault_pages.values.title_of', { name: props.personName })}
            documentTitle={t('vault_pages.values.title')}
            barName={props.barName}
            intro={t('vault_pages.values.intro')}
            backUrl={props.backUrl}
            failedWrite="create"
        >
            {/* The answer to the save shows the emergency itself; the banner would only say it again. */}
            {saved?.emergency ? null : (
                <AlertBanner alertUrl={props.alertUrl} />
            )}
            {saved === null ? null : <SavedAnswer saved={saved} />}
            {paperFirst ? card : null}
            <Latest values={props.values} />
            {paperFirst ? null : card}
        </VaultFrame>
    );
}
