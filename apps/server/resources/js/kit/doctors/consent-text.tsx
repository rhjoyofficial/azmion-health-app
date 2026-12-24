// The text a doctor agrees to, and the tick (plan-WP-11 decision 9). Plain paragraphs from the server.
// The tick belongs to one version: the caller gives the version as `key`, so a newer text starts
// without it.
import { DraftMark } from '@/kit/display/draft-mark';
import { Checkbox } from '@/kit/forms/checkbox';
import { useI18n } from '@/kit/i18n/i18n';
import type { DoctorConsentText } from '@/types/doctors-pages';

export function ConsentText({ consent }: { consent: DoctorConsentText }) {
    const { t } = useI18n();

    return (
        <div className="flex flex-col gap-3 rounded-md bg-surface-sunken p-4">
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="text-body-strong text-text-primary">
                    {consent.title}
                </h3>
                {consent.isDraft ? <DraftMark /> : null}
            </div>
            {consent.body.map((paragraph, index) => (
                <p key={index} className="text-body text-text-primary">
                    {paragraph}
                </p>
            ))}
            <p className="text-caption-regular text-text-secondary">
                {t('doctors.consent.version', { n: consent.version })}
            </p>
        </div>
    );
}

export function ConsentTick({
    checked,
    onChange,
    error,
}: {
    checked: boolean;
    onChange: (checked: boolean) => void;
    error?: string;
}) {
    const { t } = useI18n();

    return (
        <Checkbox
            id="consent"
            required
            label={t('doctors.consent.tick')}
            checked={checked}
            error={error}
            onCheckedChange={(value) => onChange(value === true)}
        />
    );
}
