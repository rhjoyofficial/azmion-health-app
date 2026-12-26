// What a person writes about a paper: its name, its kind and the day on it (plan-WP-18 decision 17).
// The same three fields stand in the upload and in "Change". The server checks each one again.
import { todayInDhaka } from '@/kit/forms/calendar';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { formatDate } from '@/kit/i18n/format';
import type { Digits } from '@/kit/i18n/format';
import type { Translate } from '@/kit/i18n/i18n';
import { useI18n } from '@/kit/i18n/i18n';
import type { UploadKind } from '@/types/vault-pages';
import { uploadKinds } from './paper';

export const TITLE_MAX = 120;
const FIRST_DAY = '1900-01-01';

export type PaperValues = {
    title: string;
    kind: UploadKind | '';
    /** `YYYY-MM-DD`; null while the box is empty or cannot be read. */
    occurredOn: string | null;
    /** Why the day cannot be read, in words. */
    dateProblem?: string;
};

/** The names of the fields as the server knows them. */
export type PaperErrors = Partial<
    Record<'title' | 'kind' | 'occurred_on', string>
>;

/** Where the lines of the error summary lead. */
export const paperFieldIds = {
    title: 'paper-title',
    kind: 'paper-kind',
    occurred_on: 'paper-date',
} as const;

/** What is missing, in words; an empty object = it can be sent. */
export function paperProblems(values: PaperValues, t: Translate): PaperErrors {
    return {
        ...(values.title.trim() === ''
            ? { title: t('vault_pages.field.title_missing') }
            : {}),
        ...(values.kind === ''
            ? { kind: t('vault_pages.field.kind_missing') }
            : {}),
        ...(values.occurredOn === null
            ? {
                  occurred_on:
                      values.dateProblem ?? t('vault_pages.field.date_missing'),
              }
            : {}),
    };
}

/** The three fields as the body of the request. */
export function paperBody(values: PaperValues) {
    return {
        title: values.title.trim(),
        kind: values.kind,
        occurred_on: values.occurredOn,
    };
}

/** The name that is offered: the word of the kind and the day (plan-WP-18 decision 17); empty while one of them is missing. */
function offeredName(
    { kind, occurredOn }: PaperValues,
    t: Translate,
    digits: Digits,
): string {
    return kind === '' || occurredOn === null
        ? ''
        : `${t(`vault_pages.kind.${kind}`)} ${formatDate(occurredOn, { digits })}`;
}

export function PaperFields({
    values,
    onChange,
    errors,
    disabled = false,
    offerName = false,
}: {
    values: PaperValues;
    onChange: (values: PaperValues) => void;
    errors: PaperErrors;
    disabled?: boolean;
    /** A new paper: the kind and the day are its name until the person writes one. */
    offerName?: boolean;
}) {
    const { t, digits } = useI18n();
    const change = (next: PaperValues) => {
        const untouched =
            values.title === '' ||
            values.title === offeredName(values, t, digits);

        onChange(
            offerName && untouched
                ? { ...next, title: offeredName(next, t, digits) }
                : next,
        );
    };

    return (
        <div className="flex flex-col gap-4">
            <FormField
                id={paperFieldIds.title}
                label={t('vault_pages.field.title')}
                error={errors.title}
                required
                disabled={disabled}
            >
                {(control) => (
                    <TextInput
                        {...control}
                        value={values.title}
                        maxLength={TITLE_MAX}
                        autoComplete="off"
                        onChange={(event) =>
                            onChange({ ...values, title: event.target.value })
                        }
                    />
                )}
            </FormField>
            <FormField
                id={paperFieldIds.kind}
                label={t('vault_pages.field.kind')}
                error={errors.kind}
                required
                disabled={disabled}
            >
                {(control) => (
                    <Select
                        {...control}
                        value={values.kind}
                        onChange={(event) =>
                            change({
                                ...values,
                                kind: event.target.value as UploadKind,
                            })
                        }
                        options={uploadKinds.map((kind) => ({
                            value: kind,
                            label: t(`vault_pages.kind.${kind}`),
                        }))}
                    />
                )}
            </FormField>
            <FormField
                id={paperFieldIds.occurred_on}
                label={t('vault_pages.field.date')}
                error={errors.occurred_on}
                required
                disabled={disabled}
            >
                {(control) => (
                    <DateInput
                        {...control}
                        value={values.occurredOn}
                        min={FIRST_DAY}
                        max={todayInDhaka()}
                        onValueChange={({ value, error }) =>
                            change({
                                ...values,
                                occurredOn: value,
                                dateProblem: error,
                            })
                        }
                    />
                )}
            </FormField>
        </div>
    );
}
