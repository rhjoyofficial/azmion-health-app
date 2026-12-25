// AD-13 Departments, specialities and their fees (plan-WP-11 decisions 25 to 29). Two parts, each
// with its own key: the list, and what a patient pays in each speciality. The server sends only the
// part the reader may open; with both they are tabs. A speciality is switched off, never deleted.
import { Link } from '@inertiajs/react';
import { Layers, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { RunAction } from '@/kit/auth/step-up-dialog';
import { Badge } from '@/kit/display/badge';
import { AmountSheet } from '@/kit/fees/amount-sheet';
import { FeeTable } from '@/kit/fees/fee-table';
import { FEE_KINDS, FEE_MODES, useFeeWords } from '@/kit/fees/fee-words';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { Tabs } from '@/kit/forms/tabs';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import type {
    DepartmentRow,
    SpecialitiesPageProps,
    SpecialityFeeGrid,
    SpecialityRow,
} from '@/types/doctors-pages';
import { EntrySheet } from './entry-sheet';
import type { Entry } from './entry-sheet';

type Part = 'list' | 'fees';

export default function Specialities({
    catalogue,
    fees,
}: SpecialitiesPageProps) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [part, setPart] = useState<Part>('list');
    const list = catalogue ? <Catalogue catalogue={catalogue} /> : null;
    const grids = fees ? <Fees fees={fees} run={run} /> : null;

    return (
        <AdminPage
            title={t('fees.specialities.title')}
            description={t('fees.specialities.text')}
            dialog={dialog}
        >
            {list && grids ? (
                <Tabs<Part>
                    label={t('fees.specialities.title')}
                    value={part}
                    onChange={setPart}
                    tabs={[
                        {
                            value: 'list',
                            label: t('fees.specialities.tab.list'),
                            content: list,
                        },
                        {
                            value: 'fees',
                            label: t('fees.title'),
                            content: grids,
                        },
                    ]}
                />
            ) : (
                (list ?? grids)
            )}
        </AdminPage>
    );
}

function Catalogue({
    catalogue,
}: {
    catalogue: NonNullable<SpecialitiesPageProps['catalogue']>;
}) {
    const { departments, specialities } = catalogue;
    const { t } = useI18n();
    const { nameOf } = useFeeWords();
    const [entry, setEntry] = useState<Entry | null>(null);
    const known = new Set(departments.map((item) => item.id));
    // The database gives every speciality a department; one without would still be shown.
    const loose = specialities.filter(
        (item) => item.departmentId === null || !known.has(item.departmentId),
    );
    const rows = (items: SpecialityRow[]) => (
        <ul className="flex flex-col divide-y divide-border-default">
            {items.map((item) => (
                <EntryRow
                    key={item.id}
                    row={item}
                    onEdit={() => setEntry({ of: 'speciality', row: item })}
                />
            ))}
        </ul>
    );

    return (
        <div className="flex flex-col gap-6">
            <div className="flex flex-wrap items-center gap-3">
                <Button
                    icon={Plus}
                    onClick={() => setEntry({ of: 'department', row: null })}
                >
                    {t('fees.department.new')}
                </Button>
                <Button variant="secondary" asChild>
                    <Link href={catalogue.documentTypes}>
                        {t('fees.specialities.document_types')}
                    </Link>
                </Button>
            </div>
            {departments.length === 0 ? (
                <AdminCard>
                    <StateBlock
                        kind="empty"
                        icon={Layers}
                        title={t('fees.specialities.empty.title')}
                        message={t('fees.specialities.empty.text')}
                    />
                </AdminCard>
            ) : null}
            {departments.map((department) => {
                const own = specialities.filter(
                    (item) => item.departmentId === department.id,
                );
                const name = nameOf(department.name);

                return (
                    <AdminCard
                        key={department.id}
                        title={name}
                        description={otherName(department, name)}
                        actions={
                            <>
                                {department.isActive ? null : (
                                    <Badge>{t('fees.entry.off')}</Badge>
                                )}
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    icon={Pencil}
                                    aria-label={t('fees.department.edit_of', {
                                        name,
                                    })}
                                    onClick={() =>
                                        setEntry({
                                            of: 'department',
                                            row: department,
                                        })
                                    }
                                >
                                    {t('fees.entry.edit')}
                                </Button>
                                {department.isActive ? (
                                    <Button
                                        size="sm"
                                        variant="secondary"
                                        icon={Plus}
                                        aria-label={t(
                                            'fees.speciality.new_in',
                                            { name },
                                        )}
                                        onClick={() =>
                                            setEntry({
                                                of: 'speciality',
                                                row: null,
                                                departmentId: department.id,
                                            })
                                        }
                                    >
                                        {t('fees.speciality.new')}
                                    </Button>
                                ) : null}
                            </>
                        }
                    >
                        {own.length === 0 ? (
                            <p className="text-body text-text-secondary">
                                {t('fees.speciality.none')}
                            </p>
                        ) : (
                            rows(own)
                        )}
                    </AdminCard>
                );
            })}
            {loose.length === 0 ? null : (
                <AdminCard title={t('fees.speciality.loose')}>
                    {rows(loose)}
                </AdminCard>
            )}
            {entry ? (
                <EntrySheet
                    entry={entry}
                    departments={departments}
                    createUrl={
                        entry.of === 'department'
                            ? catalogue.createDepartment
                            : catalogue.createSpeciality
                    }
                    onClose={() => setEntry(null)}
                />
            ) : null}
        </div>
    );
}

/** The name in the language the page is not in: both are public words, so both are checked here. */
function otherName(
    row: DepartmentRow | SpecialityRow,
    shown: string,
): string | undefined {
    const other = row.name.bn === shown ? row.name.en : row.name.bn;

    return other === shown ? undefined : other;
}

function EntryRow({ row, onEdit }: { row: SpecialityRow; onEdit: () => void }) {
    const { t } = useI18n();
    const format = useFormat();
    const { nameOf } = useFeeWords();
    const name = nameOf(row.name);

    return (
        <li className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3">
            <div className="flex min-w-0 flex-col gap-1">
                <span className="flex flex-wrap items-center gap-2 text-body-strong text-text-primary">
                    {name}
                    {row.isGp ? (
                        <Badge tone="primary">{t('fees.entry.gp')}</Badge>
                    ) : null}
                    {row.isActive ? null : <Badge>{t('fees.entry.off')}</Badge>}
                </span>
                <span className="text-small text-text-secondary">
                    {otherName(row, name)}
                </span>
                <span className="text-small text-text-secondary">
                    {t('fees.speciality.doctors', {
                        n: format.number(row.primaryDoctorCount),
                    })}
                </span>
            </div>
            <Button
                size="sm"
                variant="ghost"
                icon={Pencil}
                aria-label={t('fees.entry.edit_of', { name })}
                onClick={onEdit}
            >
                {t('fees.entry.edit')}
            </Button>
        </li>
    );
}

function Fees({
    fees,
    run,
}: {
    fees: NonNullable<SpecialitiesPageProps['fees']>;
    run: RunAction;
}) {
    const { t } = useI18n();
    const { nameOf } = useFeeWords();
    const [setting, setSetting] = useState<SpecialityFeeGrid | null>(null);

    if (fees.grids.length === 0) {
        return (
            <AdminCard>
                <StateBlock
                    kind="empty"
                    icon={Layers}
                    title={t('fees.specialities.empty.title')}
                    message={t('fees.specialities.empty.text')}
                />
            </AdminCard>
        );
    }

    return (
        <div className="flex flex-col gap-6">
            {fees.grids.map((grid) => {
                const name = nameOf(grid.name);

                return (
                    <AdminCard
                        key={grid.id}
                        title={name}
                        actions={
                            <Button
                                size="sm"
                                variant="secondary"
                                aria-label={t('fees.set_of', { name })}
                                onClick={() => setSetting(grid)}
                            >
                                {t('fees.set')}
                            </Button>
                        }
                    >
                        {grid.isScheduledFeeMissing ? (
                            <Alert
                                tone="warning"
                                title={t('fees.specialities.missing')}
                            />
                        ) : null}
                        <FeeTable name={name} fees={grid.fees} run={run} />
                    </AdminCard>
                );
            })}
            {setting ? (
                <AmountSheet
                    title={t('fees.set_of', { name: nameOf(setting.name) })}
                    description={t('fees.specialities.set_text')}
                    submitLabel={t('fees.save')}
                    bounds={fees.bounds}
                    kinds={FEE_KINDS}
                    modes={FEE_MODES}
                    day={{
                        name: 'starts_on',
                        required: false,
                        days: fees.startDays,
                    }}
                    asksReason
                    url={setting.setFee.url}
                    run={run}
                    onClose={() => setSetting(null)}
                />
            ) : null}
        </div>
    );
}
