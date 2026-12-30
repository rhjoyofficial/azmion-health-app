// The choice of one state above a list of money, as the page of refunds has it.
import { router, usePage } from '@inertiajs/react';
import { parseListState, toQuery } from '@/kit/data/list-query';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { useI18n } from '@/kit/i18n/i18n';
import { useChoice } from '@/lib/choice';
import { useNextPage } from '@/lib/next-page';

export const BY_STATE = { filters: ['status'], sorts: [] };

export function useStateFilter(path: string) {
    const { url } = usePage();
    const nextPage = useNextPage();
    const { filters } = parseListState(url);
    const { choice, isAsking, ask } = useChoice(filters);

    return {
        state: choice.status ?? '',
        isAsking,
        change: (state: string) => {
            const next: Record<string, string> =
                state === '' ? {} : { status: state };

            router.get(
                path,
                toQuery({ path, filters: next, rest: {} }, BY_STATE),
                nextPage(ask(next, { preserveState: true })),
            );
        },
    };
}

export function StateFilter({
    value,
    onChange,
    options,
}: {
    value: string;
    onChange: (state: string) => void;
    options: { value: string; label: string }[];
}) {
    const { t } = useI18n();

    return (
        <FormField
            label={t('money_office.payments.status')}
            className="min-w-0 sm:max-w-72"
        >
            {(control) => (
                <Select
                    {...control}
                    placeholder={false}
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                    options={options}
                />
            )}
        </FormField>
    );
}
