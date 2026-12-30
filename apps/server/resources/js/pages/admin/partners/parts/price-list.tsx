// The price list of a lab. A new price counts for the next order; a line is taken off the list and never deleted.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { keepUnlessStale } from '@/kit/data/stale-write';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { FormField } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import { Switch } from '@/kit/forms/switch';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import type { MoreList, PriceLine } from '@/types/service-pages';

const MOST_TAKA = 1_000_000;

export function PriceList({
    prices,
    version,
    addUrl,
}: {
    prices: MoreList<PriceLine>;
    /** One version for the whole list: that of the partner. */
    version: string;
    addUrl: string | null;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();
    const [open, setOpen] = useState<PriceLine | 'new' | null>(null);
    const nameOf = (line: PriceLine) =>
        locale === 'bn' ? line.nameBn : line.nameEn;

    const columns: Column<PriceLine>[] = [
        {
            key: 'name',
            header: t('partners.test'),
            priority: 1,
            cell: (line) => nameOf(line),
        },
        {
            key: 'code',
            header: t('partners.code'),
            cell: (line) => line.code,
        },
        {
            key: 'price',
            header: t('partners.price'),
            align: 'end',
            cell: (line) => format.money(line.taka),
        },
        {
            key: 'state',
            header: t('partners.status'),
            cell: (line) => (
                <Badge tone={line.isActive ? 'success' : 'neutral'}>
                    {t(
                        line.isActive
                            ? 'partners.on_list'
                            : 'partners.off_list',
                    )}
                </Badge>
            ),
        },
        {
            key: 'edit',
            header: t('partners.change'),
            align: 'end',
            isEmpty: (line) => line.saveUrl === null,
            cell: (line) =>
                line.saveUrl === null ? null : (
                    <Button
                        size="sm"
                        variant="secondary"
                        aria-label={`${t('partners.change')}: ${nameOf(line)}`}
                        onClick={() => setOpen(line)}
                    >
                        {t('partners.change')}
                    </Button>
                ),
        },
    ];

    return (
        <AdminCard title={t('partners.prices')}>
            <DataTable
                prop="prices"
                data={prices}
                columns={columns}
                caption={t('partners.prices')}
                captionHidden
                getRowId={(line) => line.id}
                empty={{ title: t('partners.no_prices') }}
            />
            {addUrl === null ? null : (
                <Button
                    variant="secondary"
                    className="self-start"
                    onClick={() => setOpen('new')}
                >
                    {t('partners.add_price')}
                </Button>
            )}
            {open === null ? null : (
                <PriceSheet
                    line={open === 'new' ? null : open}
                    url={open === 'new' ? addUrl : open.saveUrl}
                    version={version}
                    onClose={() => setOpen(null)}
                />
            )}
        </AdminCard>
    );
}

function PriceSheet({
    line,
    url,
    version,
    onClose,
}: {
    line: PriceLine | null;
    url: string | null;
    version: string;
    onClose: () => void;
}) {
    const { t } = useI18n();
    // The version of the moment the sheet was opened: what somebody else saves meanwhile is not overwritten.
    const [base] = useState(version);
    const [code, setCode] = useState('');
    const [nameBn, setNameBn] = useState(line?.nameBn ?? '');
    const [nameEn, setNameEn] = useState(line?.nameEn ?? '');
    const [taka, setTaka] = useState<number | null>(line?.taka ?? null);
    const [isActive, setActive] = useState(line?.isActive ?? true);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const isReady =
        taka !== null &&
        nameBn.trim().length >= 2 &&
        nameEn.trim().length >= 2 &&
        (line !== null || code.trim() !== '');

    const save = () => {
        if (!isReady || busy || url === null) {
            return;
        }

        const values = {
            name_bn: nameBn.trim(),
            name_en: nameEn.trim(),
            price_taka: taka,
        };
        router.visit(url, {
            method: line === null ? 'post' : 'put',
            data:
                line === null
                    ? { ...values, code: code.trim() }
                    : { ...values, is_active: isActive, version: base },
            preserveScroll: true,
            preserveState: keepUnlessStale,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: (sent) => setErrors(sent as Record<string, string>),
            onSuccess: onClose,
        });
    };

    return (
        <Sheet
            open
            onOpenChange={(open) => (open ? null : onClose())}
            title={
                line === null
                    ? t('partners.add_price')
                    : `${t('partners.change')}: ${line.code}`
            }
            description={t('partners.price_text')}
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
                {line === null ? (
                    <FormField
                        label={t('partners.code')}
                        hint={t('partners.code_hint')}
                        error={errors.code}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                maxLength={32}
                                value={code}
                                onChange={(event) =>
                                    setCode(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                ) : null}
                <FormField
                    label={t('partners.name_bn')}
                    error={errors.name_bn}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            lang="bn"
                            maxLength={120}
                            value={nameBn}
                            onChange={(event) => setNameBn(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('partners.name_en')}
                    error={errors.name_en}
                    required
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            lang="en"
                            maxLength={120}
                            value={nameEn}
                            onChange={(event) => setNameEn(event.target.value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('partners.price')}
                    error={errors.price_taka}
                    required
                >
                    {(control) => (
                        <MoneyInput
                            {...control}
                            min={1}
                            max={MOST_TAKA}
                            defaultValue={line?.taka ?? null}
                            onValueChange={(result) => setTaka(result.value)}
                        />
                    )}
                </FormField>
                {line === null ? null : (
                    <Switch
                        label={t('partners.on_list')}
                        hint={t('partners.on_list_hint')}
                        checked={isActive}
                        onCheckedChange={setActive}
                    />
                )}
            </div>
        </Sheet>
    );
}
