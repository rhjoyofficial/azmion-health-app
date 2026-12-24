// The search and the filters of the doctor list (WB-04, plan-WP-10 decisions 8 and 28). One plain GET form
// with the query names of the server; the search field stands above it and belongs to it by `form`.
// The browser checks what it can before it sends, because the server drops a bad value without a word.
import { Link } from '@inertiajs/react';
import { Check, Filter, Search } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { formatNumber } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { Locale, Translate } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';
import type { SiteDoctorsPageProps } from '@/types/site-pages';

type Filters = SiteDoctorsPageProps['filters'];

/** What the address of the list carries; a filter that is not asked for is left out. */
export type DoctorQuery = {
    q?: string;
    filter?: Record<string, string>;
    cursor?: string;
};

/** What a visit to another state of the list tells the page: it began, it failed, it ended. */
export type ListVisit = {
    onStart: () => void;
    onCancel: () => void;
    onHttpException: () => false;
    onNetworkError: () => false;
    onFinish: () => void;
};

const FORM_ID = 'doctor-filters';
const PANEL_ID = 'doctor-filters-panel';
/** The limits of DoctorSearchRequest (decision 28). */
const NAME_MIN = 2;
const NAME_MAX = 60;
const FEE_MAX = 1_000_000;
/** The specialities one tap away; every one of them stands in the filter. A phone shows fewer. */
const CHIPS = 6;
const CHIPS_ON_A_PHONE = 3;

/** The filters in force as the query of a link; the change of a chip or a page goes on top. */
export function doctorQuery(
    filters: Filters,
    { cursor, ...change }: Partial<Filters> & { cursor?: string } = {},
): DoctorQuery {
    const next = { ...filters, ...change };
    const filter = Object.fromEntries(
        (
            [
                ['speciality', next.speciality],
                ['language', next.language],
                ['sex', next.sex],
                ['fee_min', next.feeMinTaka],
                ['fee_max', next.feeMaxTaka],
                ['available_from', next.availableFrom],
            ] as const
        ).flatMap(([name, value]) =>
            value === null ? [] : [[name, String(value)]],
        ),
    );

    return {
        ...(next.q === null ? {} : { q: next.q }),
        ...(Object.keys(filter).length === 0 ? {} : { filter }),
        ...(cursor === undefined ? {} : { cursor }),
    };
}

/** The filters in force, without the name search. */
export function countFilters(filters: Filters): number {
    return Object.keys(doctorQuery(filters).filter ?? {}).length;
}

/** What stands in the form, read the way a browser would send it, without the empty fields. */
function readForm(form: HTMLFormElement): DoctorQuery {
    const query: DoctorQuery = {};

    new FormData(form).forEach((value, name) => {
        const text = typeof value === 'string' ? value.trim() : '';
        const filter = /^filter\[([a-z_]+)\]$/.exec(name)?.[1];

        if (text === '') {
            return;
        }
        if (filter) {
            query.filter = { ...query.filter, [filter]: text };
        } else if (name === 'q') {
            query.q = text;
        }
    });

    return query;
}

/** Our own words for the two languages of the product, as on the doctor card. */
export function languageLabel(
    code: string,
    locale: Locale,
    t: Translate,
): string {
    if (code === 'bn' || code === 'en') {
        return t(`data.doctor.language_${code}`);
    }
    try {
        return (
            new Intl.DisplayNames([locale], { type: 'language' }).of(code) ??
            code
        );
    } catch {
        return code;
    }
}

function Chip({
    href,
    data,
    chosen,
    visit,
    children,
}: {
    href: string;
    data: DoctorQuery;
    chosen: boolean;
    visit: ListVisit;
    children: ReactNode;
}) {
    return (
        <Link
            href={href}
            data={data}
            {...visit}
            aria-current={chosen ? 'true' : undefined}
            className={cn(
                'inline-flex min-h-touch items-center gap-1.5 rounded-full border px-4 text-label transition-colors motion-reduce:transition-none',
                chosen
                    ? 'border-surface-primary bg-surface-primary-subtle text-text-link'
                    : 'border-border-strong bg-surface-card text-text-primary hover:bg-surface-sunken',
            )}
        >
            {chosen ? <Icon icon={Check} size="sm" /> : null}
            {children}
        </Link>
    );
}

/** The first specialities as links: one tap in place of the form. They keep the other filters. */
export function SpecialityChips({
    listHref,
    filters,
    specialities,
    visit,
}: {
    listHref: string;
    filters: Filters;
    specialities: SiteDoctorsPageProps['options']['specialities'];
    visit: (query: DoctorQuery) => ListVisit;
}) {
    const { t } = useI18n();
    const shown = specialities.filter(
        ({ slug }, index) => index < CHIPS || slug === filters.speciality,
    );
    const all = doctorQuery(filters, { speciality: null });

    return (
        <nav aria-label={t('site.doctors.choose_speciality')}>
            <ul className="flex flex-wrap gap-2">
                <li>
                    <Chip
                        href={listHref}
                        data={all}
                        chosen={filters.speciality === null}
                        visit={visit(all)}
                    >
                        {t('site.doctors.all')}
                    </Chip>
                </li>
                {shown.map(({ slug, name }, index) => {
                    const query = doctorQuery(filters, { speciality: slug });
                    const chosen = slug === filters.speciality;

                    return (
                        <li
                            key={slug}
                            className={cn(
                                index >= CHIPS_ON_A_PHONE &&
                                    !chosen &&
                                    'max-md:hidden',
                            )}
                        >
                            <Chip
                                href={listHref}
                                data={query}
                                chosen={chosen}
                                visit={visit(query)}
                            >
                                {name}
                            </Chip>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}

/** The name search; its field and its button belong to the form of the filters. */
export function DoctorSearch({
    name,
    error,
    onType,
}: {
    name: string | null;
    error?: string;
    onType: () => void;
}) {
    const { t } = useI18n();

    return (
        <div className="grid grid-cols-[minmax(0,1fr)_auto] gap-x-3">
            <FormField
                id="doctor-name"
                label={t('site.doctors.search_name')}
                error={error}
                className="contents [&>label]:col-span-2 [&>label]:pb-1.5 [&>p]:col-span-2 [&>p]:pt-1.5"
            >
                {(control) => (
                    <TextInput
                        {...control}
                        type="search"
                        form={FORM_ID}
                        name="q"
                        autoComplete="off"
                        enterKeyHint="search"
                        maxLength={NAME_MAX}
                        defaultValue={name ?? ''}
                        onChange={onType}
                        className="min-h-12"
                    />
                )}
            </FormField>
            <Button
                type="submit"
                form={FORM_ID}
                icon={Search}
                className="col-start-2 row-start-2 min-h-12"
            >
                {t('site.doctors.search_button')}
            </Button>
        </div>
    );
}

type FieldName = 'fee_min' | 'fee_max' | 'available_from';
type FieldErrors = Partial<Record<'q' | FieldName, string>>;

/** The id of each field that can be refused, in the order of the page. */
const fieldIds = [
    ['q', 'doctor-name'],
    ['fee_min', 'doctor-fee-min'],
    ['fee_max', 'doctor-fee-max'],
    ['available_from', 'doctor-available-from'],
] as const;

/**
 * The name search, the chips and the filters, with the list between them and the foot of the page:
 * on a wide screen the filters stand left of it, on a phone behind one button.
 */
export function DoctorFilters({
    listHref,
    filters,
    options,
    availableDays,
    visit,
    onSearch,
    children,
}: Pick<
    SiteDoctorsPageProps,
    'listHref' | 'filters' | 'options' | 'availableDays'
> & {
    visit: (query: DoctorQuery) => ListVisit;
    /** Opens the list with this query, without loading the whole page again. */
    onSearch: (query: DoctorQuery) => void;
    children: ReactNode;
}) {
    const { t, locale, digits, grouping } = useI18n();
    const [open, setOpen] = useState(false);
    const [errors, setErrors] = useState<FieldErrors>({});
    // What a typed field says about itself; shown when the form is sent, not at the first letter.
    const [hints, setHints] = useState<Partial<Record<FieldName, string>>>({});
    const count = countFilters(filters);
    const asked = Object.keys(doctorQuery(filters)).length > 0;
    const forget = (name: keyof FieldErrors) =>
        setErrors((now) => ({ ...now, [name]: undefined }));
    const watch =
        (name: FieldName) => (result: FieldResult<string | number>) => {
            setHints((now) => ({ ...now, [name]: result.error }));
            forget(name);
        };
    // A value of the address that is not on offer any more still stands in the filter.
    const withAsked = (
        list: { value: string; label: string }[],
        value: string | null,
    ) =>
        value === null || list.some((option) => option.value === value)
            ? list
            : [...list, { value, label: value }];

    const send = (form: HTMLFormElement) => {
        const query = readForm(form);
        const { fee_min: min, fee_max: max } = query.filter ?? {};
        const found: FieldErrors = { ...hints };

        if (query.q !== undefined && Array.from(query.q).length < NAME_MIN) {
            found.q = t('site.doctors.name_short');
        }
        if (
            min !== undefined &&
            max !== undefined &&
            !found.fee_min &&
            !found.fee_max &&
            Number(max) < Number(min)
        ) {
            found.fee_max = t('site.doctors.fee_order');
        }

        const first = fieldIds.find(([name]) => found[name]);
        setErrors(found);

        if (first === undefined) {
            onSearch(query);

            return;
        }
        if (first[0] !== 'q') {
            setOpen(true);
        }
        // After the panel is shown: a hidden field takes no focus.
        requestAnimationFrame(() => document.getElementById(first[1])?.focus());
    };

    return (
        <div className="flex flex-col gap-6">
            <DoctorSearch
                name={filters.q}
                error={errors.q}
                onType={() => forget('q')}
            />
            {options.specialities.length > 0 ? (
                <SpecialityChips
                    listHref={listHref}
                    filters={filters}
                    specialities={options.specialities}
                    visit={visit}
                />
            ) : null}
            <div className="grid items-start gap-6 lg:grid-cols-[17.5rem_minmax(0,1fr)]">
                <div className="flex min-w-0 flex-col gap-3">
                    <Button
                        variant="secondary"
                        icon={Filter}
                        aria-expanded={open}
                        aria-controls={PANEL_ID}
                        onClick={() => setOpen(!open)}
                        className="self-start lg:hidden"
                    >
                        {count === 0
                            ? t('site.doctors.filters')
                            : t('site.doctors.filters_on', {
                                  count: formatNumber(count, {
                                      digits,
                                      grouping,
                                  }),
                              })}
                    </Button>
                    <form
                        id={FORM_ID}
                        method="get"
                        action={listHref}
                        role="search"
                        aria-label={t('site.doctors.heading')}
                        noValidate
                        onSubmit={(event) => {
                            event.preventDefault();
                            send(event.currentTarget);
                        }}
                    >
                        <div
                            id={PANEL_ID}
                            className={cn(
                                'flex flex-col gap-5 rounded-lg border border-border-default bg-surface-card p-5',
                                !open && 'max-lg:hidden',
                            )}
                        >
                            <h2 className="text-h2 text-text-primary">
                                {t('site.doctors.filters')}
                            </h2>
                            <div className="grid gap-5 sm:max-lg:grid-cols-2">
                                {options.specialities.length > 0 ? (
                                    <FormField
                                        label={t('site.doctors.speciality')}
                                    >
                                        {(control) => (
                                            <Select
                                                {...control}
                                                name="filter[speciality]"
                                                placeholder={false}
                                                defaultValue={
                                                    filters.speciality ?? ''
                                                }
                                                options={[
                                                    {
                                                        value: '',
                                                        label: t(
                                                            'site.doctors.any_speciality',
                                                        ),
                                                    },
                                                    ...withAsked(
                                                        options.specialities.map(
                                                            ({
                                                                slug,
                                                                name,
                                                            }) => ({
                                                                value: slug,
                                                                label: name,
                                                            }),
                                                        ),
                                                        filters.speciality,
                                                    ),
                                                ]}
                                            />
                                        )}
                                    </FormField>
                                ) : null}
                                {options.sexes.length > 0 ? (
                                    <RadioGroup
                                        label={t('site.doctors.sex')}
                                        name="filter[sex]"
                                        defaultValue={filters.sex ?? ''}
                                        options={[
                                            {
                                                value: '',
                                                label: t(
                                                    'site.doctors.any_sex',
                                                ),
                                            },
                                            ...options.sexes.map((sex) => ({
                                                value: sex,
                                                label: t(`site.doctors.${sex}`),
                                            })),
                                        ]}
                                    />
                                ) : null}
                                <FormField
                                    id="doctor-available-from"
                                    label={t('site.doctors.available_from')}
                                    error={errors.available_from}
                                >
                                    {(control) => (
                                        <DateInput
                                            {...control}
                                            name="filter[available_from]"
                                            defaultValue={filters.availableFrom}
                                            min={availableDays.first}
                                            max={availableDays.last}
                                            today={availableDays.first}
                                            onValueChange={watch(
                                                'available_from',
                                            )}
                                        />
                                    )}
                                </FormField>
                                <div className="grid grid-cols-2 items-start gap-3">
                                    <FormField
                                        id="doctor-fee-min"
                                        label={t('site.doctors.fee_min')}
                                        error={errors.fee_min}
                                    >
                                        {(control) => (
                                            <MoneyInput
                                                {...control}
                                                name="filter[fee_min]"
                                                defaultValue={
                                                    filters.feeMinTaka
                                                }
                                                min={0}
                                                max={FEE_MAX}
                                                onValueChange={watch('fee_min')}
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        id="doctor-fee-max"
                                        label={t('site.doctors.fee_max')}
                                        error={errors.fee_max}
                                    >
                                        {(control) => (
                                            <MoneyInput
                                                {...control}
                                                name="filter[fee_max]"
                                                defaultValue={
                                                    filters.feeMaxTaka
                                                }
                                                min={0}
                                                max={FEE_MAX}
                                                onValueChange={watch('fee_max')}
                                            />
                                        )}
                                    </FormField>
                                </div>
                                {options.languages.length > 0 ? (
                                    <FormField
                                        label={t('site.doctors.language')}
                                    >
                                        {(control) => (
                                            <Select
                                                {...control}
                                                name="filter[language]"
                                                placeholder={false}
                                                defaultValue={
                                                    filters.language ?? ''
                                                }
                                                options={[
                                                    {
                                                        value: '',
                                                        label: t(
                                                            'site.doctors.any_language',
                                                        ),
                                                    },
                                                    ...withAsked(
                                                        options.languages.map(
                                                            (code) => ({
                                                                value: code,
                                                                label: languageLabel(
                                                                    code,
                                                                    locale,
                                                                    t,
                                                                ),
                                                            }),
                                                        ),
                                                        filters.language,
                                                    ),
                                                ]}
                                            />
                                        )}
                                    </FormField>
                                ) : null}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <Button type="submit" className="flex-1">
                                    {t('site.doctors.apply')}
                                </Button>
                                {asked ? (
                                    <Button asChild variant="ghost">
                                        <Link href={listHref} {...visit({})}>
                                            {t('site.doctors.clear_filters')}
                                        </Link>
                                    </Button>
                                ) : null}
                            </div>
                        </div>
                    </form>
                </div>
                {children}
            </div>
        </div>
    );
}
