// ModeField: video, audio or both; the kinds of consult a working block or extra hours are open for.
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError } from '@/kit/forms/form-field';
import { useI18n } from '@/kit/i18n/i18n';
import type { ConsultMode } from '@/types/doctors-pages';

const MODES: readonly ConsultMode[] = ['video', 'audio'];

export function ModeField({
    modes,
    onChange,
    error,
}: {
    modes: ConsultMode[];
    onChange: (modes: ConsultMode[]) => void;
    error?: string;
}) {
    const { t } = useI18n();

    return (
        <fieldset className="flex flex-col gap-1">
            <legend className="text-label text-text-primary">
                {t('schedule.field.modes')}
            </legend>
            {MODES.map((mode) => (
                <Checkbox
                    key={mode}
                    label={t(`schedule.mode.${mode}`)}
                    checked={modes.includes(mode)}
                    onCheckedChange={(checked) =>
                        onChange(
                            MODES.filter((one) =>
                                one === mode
                                    ? checked === true
                                    : modes.includes(one),
                            ),
                        )
                    }
                />
            ))}
            <FieldError>{error}</FieldError>
        </fieldset>
    );
}
