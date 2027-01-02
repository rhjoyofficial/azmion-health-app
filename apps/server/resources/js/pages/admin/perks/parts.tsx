// What the pages of discounts share (plan-WP-14 decisions 8 and 9): the tabs, a discount in words, the
// fields of a form, and the form itself with the PIN and the refusals of the server.
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { parseMoney } from '@/kit/forms/parse';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { useAdminRun } from '@/kit/layouts/admin-page';
import { cn } from '@/lib/utils';
import type { PerkPurpose } from '@/types/perks-pages';

export const COUPONS = '/admin/perks/coupons';
export const STEPS = '/admin/perks/steps';
export const RULES = '/admin/perks/earn-rules';
export const TOKENS = '/admin/perks/tokens';

const PURPOSES: PerkPurpose[] = ['booking', 'doctor_chat', 'package', 'plan'];

export function PerkTabs({
    current,
}: {
    current: 'coupons' | 'steps' | 'earn_rules' | 'tokens';
}) {
    const { t } = useI18n();

    return (
        <nav
            aria-label={t('perks_admin.nav.label')}
            className="flex flex-wrap gap-2"
        >
            {(
                [
                    ['coupons', COUPONS],
                    ['steps', STEPS],
                    ['earn_rules', RULES],
                    ['tokens', TOKENS],
                ] as const
            ).map(([key, href]) => (
                <Link
                    key={key}
                    href={href}
                    aria-current={key === current ? 'page' : undefined}
                    className={cn(
                        'inline-flex min-h-touch items-center rounded-md border px-4 text-label',
                        key === current
                            ? 'border-border-focus bg-surface-primary-subtle text-text-link underline underline-offset-4'
                            : 'border-border-default bg-surface-card text-text-primary',
                    )}
                >
                    {t(`perks_admin.nav.${key}`)}
                </Link>
            ))}
        </nav>
    );
}

/** "50 taka", "3%, at most 100 taka": the server says the same in its requests. */
export function useDiscountWords(): (
    percentBp: number | null,
    taka: number | null,
) => string {
    const { t } = useI18n();
    const format = useFormat();

    return (percentBp, taka) => {
        if (percentBp === null) {
            return format.money(taka ?? 0);
        }

        return taka === null
            ? t('perks_admin.discount.percent', {
                  percent: format.share(percentBp),
              })
            : t('perks_admin.up_to', {
                  percent: format.share(percentBp),
                  taka: format.money(taka),
              });
    };
}

/** What it may be used for, as one line. */
export function usePurposes(): (purposes: PerkPurpose[]) => string {
    const { t } = useI18n();

    return (purposes) =>
        purposes.map((one) => t(`perks_admin.purpose.${one}`)).join(', ');
}

/** A whole number as it was typed, in Bangla or Latin digits. Null: empty. NaN: not a whole number in these bounds. */
export function wholeOf(text: string, min: number, max: number): number | null {
    if (text.trim() === '') {
        return null;
    }

    const read = parseMoney(text, { min, max });

    return read.ok ? read.value : Number.NaN;
}

export function WholeField({
    label,
    hint,
    error,
    value,
    onChange,
    required = false,
}: {
    label: string;
    hint?: string;
    error?: string;
    value: string;
    onChange: (value: string) => void;
    required?: boolean;
}) {
    return (
        <FormField
            label={label}
            hint={hint}
            error={error}
            required={required}
            className="w-full"
        >
            {(control) => (
                <TextInput
                    {...control}
                    inputMode="numeric"
                    autoComplete="off"
                    maxLength={12}
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                />
            )}
        </FormField>
    );
}

export function PurposeField({
    value,
    onChange,
    error,
}: {
    value: PerkPurpose[];
    onChange: (value: PerkPurpose[]) => void;
    error?: string;
}) {
    const { t } = useI18n();

    return (
        <fieldset className="flex flex-col gap-1">
            <legend className="text-label text-text-primary">
                {t('perks_admin.field.applies_to')}
            </legend>
            {PURPOSES.map((one) => (
                <Checkbox
                    key={one}
                    label={t(`perks_admin.purpose.${one}`)}
                    checked={value.includes(one)}
                    onCheckedChange={(checked) =>
                        onChange(
                            PURPOSES.filter((other) =>
                                other === one
                                    ? checked === true
                                    : value.includes(other),
                            ),
                        )
                    }
                />
            ))}
            {error === undefined ? null : <FieldError>{error}</FieldError>}
        </fieldset>
    );
}

export type Fields = Record<
    string,
    string | number | boolean | null | string[]
>;

/** A form in the sheet. `read` gives what is sent, or the words of what is wrong by field. */
export function PerkSheet({
    title,
    description,
    submitLabel,
    url,
    run,
    read,
    onClose,
    children,
}: {
    title: string;
    description: string;
    submitLabel: string;
    url: string;
    run: ReturnType<typeof useAdminRun>['run'];
    read: () => { data: Fields } | { wrong: Record<string, string> };
    onClose: () => void;
    children: (errors: Record<string, string>) => ReactNode;
}) {
    const { t } = useI18n();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const send = (event: FormEvent) => {
        event.preventDefault();
        const found = read();
        setFailed(null);

        if ('wrong' in found) {
            setErrors(found.wrong);

            return;
        }

        if (busy) {
            return;
        }

        setErrors({});
        setBusy(true);
        run(
            { method: 'post', url, data: found.data },
            {
                onSuccess: onClose,
                onError: (sent) => setErrors(sent as Record<string, string>),
                onServerFailed: () => setFailed(t('perks_admin.server_failed')),
                onLineDead: () => setFailed(t('perks_admin.line_dead')),
                onFinish: () => setBusy(false),
            },
        );
    };
    const words = failed ?? errors.form;

    return (
        <Sheet
            open
            onOpenChange={(open) => (open ? null : onClose())}
            title={title}
            description={description}
        >
            <form
                noValidate
                className="flex flex-col gap-4 px-4 pb-4"
                onSubmit={send}
            >
                {words === undefined ? null : (
                    <Alert tone="danger" title={words} announce />
                )}
                {children(errors)}
                <Button
                    type="submit"
                    loading={busy}
                    className="self-start max-sm:w-full"
                >
                    {submitLabel}
                </Button>
            </form>
        </Sheet>
    );
}
