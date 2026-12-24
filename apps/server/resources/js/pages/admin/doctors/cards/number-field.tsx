// A mobile number in a dialog of the doctor pages (plan-WP-11 decision 50): what was typed and the number it makes, or null.
import { FormField } from '@/kit/forms/form-field';
import { PhoneInput } from '@/kit/forms/phone-input';

export type Phone = { value: string | null; text: string };

export const emptyPhone: Phone = { value: null, text: '' };

export function NumberField({
    label,
    error,
    disabled,
    value,
    onChange,
}: {
    label: string;
    error?: string;
    disabled: boolean;
    value: Phone;
    onChange: (phone: Phone) => void;
}) {
    return (
        <FormField
            label={label}
            error={error}
            required
            disabled={disabled}
            className="w-full max-w-72"
        >
            {(control) => (
                <PhoneInput
                    {...control}
                    autoComplete="off"
                    value={value.value}
                    onValueChange={(result) =>
                        onChange({ value: result.value, text: result.text })
                    }
                />
            )}
        </FormField>
    );
}
