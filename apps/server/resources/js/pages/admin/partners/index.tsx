// AD-47: the partners of the office. A new one needs its kind and its name; everything else is written on its own page.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    OfficePartnerRow,
    OfficePartnersPage,
    PartnerKind,
} from '@/types/service-pages';
import { STATUS_TONE } from './parts/facts';

export default function Partners(props: OfficePartnersPage) {
    const { t } = useI18n();
    const format = useFormat();
    const [isAdding, setAdding] = useState(false);

    const columns: Column<OfficePartnerRow>[] = [
        {
            key: 'name',
            header: t('partners.name'),
            priority: 1,
            cell: (row) => row.name,
        },
        {
            key: 'kind',
            header: t('partners.kind'),
            cell: (row) => t(`partners.kind.${row.kind}`),
        },
        {
            key: 'place',
            header: t('partners.place'),
            cell: (row) => row.place ?? t('partners.no_place'),
        },
        {
            key: 'open',
            header: t('partners.open_orders'),
            align: 'end',
            cell: (row) => format.number(row.openOrders),
        },
        {
            key: 'logins',
            header: t('partners.logins'),
            align: 'end',
            cell: (row) => format.number(row.logins),
        },
        {
            key: 'status',
            header: t('partners.status'),
            cell: (row) => (
                <Badge tone={STATUS_TONE[row.status]}>
                    {t(`partners.status.${row.status}`)}
                </Badge>
            ),
        },
    ];
    const add = (
        <Button onClick={() => setAdding(true)}>{t('partners.add')}</Button>
    );

    return (
        <AdminPage
            title={t('partners.title')}
            description={t('partners.description')}
            actions={add}
            activeKey="partners"
        >
            <DataTable
                prop="partners"
                data={props.partners}
                columns={columns}
                caption={t('partners.title')}
                captionHidden
                getRowId={(row) => row.id}
                rowHref={(row) => row.url}
                filters={[
                    {
                        kind: 'search',
                        name: 'q',
                        label: t('partners.search'),
                    },
                    {
                        kind: 'select',
                        name: 'kind',
                        label: t('partners.kind'),
                        options: props.kinds.map((kind) => ({
                            value: kind,
                            label: t(`partners.kind.${kind}`),
                        })),
                    },
                    {
                        kind: 'select',
                        name: 'status',
                        label: t('partners.status'),
                        options: (['active', 'paused', 'ended'] as const).map(
                            (status) => ({
                                value: status,
                                label: t(`partners.status.${status}`),
                            }),
                        ),
                    },
                ]}
                empty={{ title: t('partners.empty'), action: add }}
            />
            {isAdding ? (
                <NewPartner
                    kinds={props.kinds}
                    url={props.createUrl}
                    onClose={() => setAdding(false)}
                />
            ) : null}
        </AdminPage>
    );
}

function NewPartner({
    kinds,
    url,
    onClose,
}: {
    kinds: PartnerKind[];
    url: string;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [kind, setKind] = useState<PartnerKind | null>(null);
    const [name, setName] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const isReady = kind !== null && name.trim().length >= 2;

    const save = () => {
        if (!isReady || busy) {
            return;
        }

        setBusy(true);
        run(
            { method: 'post', url, data: { kind, name: name.trim() } },
            {
                onError: (sent) => setErrors(sent),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Sheet
            open
            onOpenChange={(open) => (open ? null : onClose())}
            title={t('partners.add')}
            description={t('partners.add_text')}
            footer={
                <Button loading={busy} disabled={!isReady} onClick={save}>
                    {t('common.actions.save')}
                </Button>
            }
        >
            <div className="flex flex-col gap-4 px-4">
                {errors.form ? (
                    <Alert tone="danger" title={errors.form} announce />
                ) : null}
                <RadioGroup
                    label={t('partners.kind')}
                    value={kind}
                    required
                    options={kinds.map((one) => ({
                        value: one,
                        label: t(`partners.kind.${one}`),
                    }))}
                    onChange={setKind}
                />
                <FormField
                    label={t('partners.name')}
                    error={errors.name}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            maxLength={120}
                            value={name}
                            onChange={(event) => setName(event.target.value)}
                        />
                    )}
                </FormField>
            </div>
            {dialog}
        </Sheet>
    );
}
