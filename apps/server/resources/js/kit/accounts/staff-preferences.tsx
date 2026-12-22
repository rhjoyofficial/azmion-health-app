// The preferences part of DC-30 (plan-WP-08 decision 10): a staff account's own display choices,
// saved on the account so they follow the person to every device. One card for the console and the
// admin security page; each page gives its own surface's address. The current choices are the
// shared `prefs`; Save sends all four in one PUT and the server answers with the page in the new
// language and digits. Radios and ticks, not switches: nothing changes until Save is pressed.
//
// The card holds only what was changed on it and shows it on top of `prefs`, so a choice made
// somewhere else (the language button in the top bar) is never put back by a later Save.
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { sendAction } from '@/kit/auth/step-up-dialog';
import { Alert } from '@/kit/feedback/alert';
import { Checkbox } from '@/kit/forms/checkbox';
import { RadioGroup } from '@/kit/forms/radio-group';
import type { Digits } from '@/kit/i18n/format';
import { usePrefs } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { Locale } from '@/types/ui-kit';

/** Each language is named in its own words, whatever the page language. */
const ownName: Record<Locale, string> = { bn: 'বাংলা', en: 'English' };

type Choices = {
    locale: Locale;
    digits: Digits;
    large_text: boolean;
    low_data_mode: boolean;
};

export function StaffPreferences({
    saveUrl,
    className,
}: {
    /** PUT { locale, digits, large_text, low_data_mode } of this surface. */
    saveUrl: string;
    className?: string;
}) {
    const { t } = useI18n();
    const prefs = usePrefs();
    const headingId = useId();
    const [changed, setChanged] = useState<Partial<Choices>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saved, setSaved] = useState(false);
    const [busy, setBusy] = useState(false);
    const choices: Choices = {
        locale: prefs.locale,
        digits: prefs.digits,
        large_text: prefs.large_text,
        low_data_mode: prefs.low_data,
        ...changed,
    };

    const change = (choice: Partial<Choices>) => {
        // A changed choice is not saved yet: the "saved" line goes away.
        setSaved(false);
        setChanged((current) => ({ ...current, ...choice }));
    };

    const save = () => {
        if (busy) {
            return;
        }

        setBusy(true);
        setSaved(false);
        setErrors({});
        sendAction(
            { method: 'put', url: saveUrl, data: choices },
            {
                onSuccess: () => {
                    // A choice changed while the save was on its way is kept, still unsaved.
                    setChanged((current) =>
                        Object.fromEntries(
                            Object.entries(current).filter(
                                ([field, value]) =>
                                    choices[field as keyof Choices] !== value,
                            ),
                        ),
                    );
                    setSaved(true);
                },
                onError: (failed) =>
                    setErrors(
                        Object.fromEntries(
                            Object.entries(failed).map(([field, message]) => [
                                field,
                                String(message),
                            ]),
                        ),
                    ),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <section
            aria-labelledby={headingId}
            className={cn(
                'mx-auto flex w-full max-w-3xl flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-6 max-sm:p-4',
                className,
            )}
        >
            <div className="flex flex-col gap-1">
                <h2 id={headingId} className="text-h2 text-text-primary">
                    {t('accounts.staff_prefs.title')}
                </h2>
                <p className="text-small text-text-secondary">
                    {t('accounts.staff_prefs.intro')}
                </p>
            </div>
            <form
                noValidate
                className="flex flex-col gap-5"
                onSubmit={(event) => {
                    event.preventDefault();
                    save();
                }}
            >
                {prefs.locales.length > 1 ? (
                    <RadioGroup<Locale>
                        label={t('accounts.staff_prefs.language')}
                        hint={t('accounts.staff_prefs.language_hint')}
                        error={errors.locale}
                        value={choices.locale}
                        onChange={(locale) => change({ locale })}
                        orientation="horizontal"
                        options={prefs.locales.map((code) => ({
                            value: code,
                            label: <span lang={code}>{ownName[code]}</span>,
                        }))}
                    />
                ) : null}
                <RadioGroup<Digits>
                    label={t('accounts.staff_prefs.digits')}
                    hint={t('accounts.staff_prefs.digits_hint')}
                    error={errors.digits}
                    value={choices.digits}
                    onChange={(digits) => change({ digits })}
                    orientation="horizontal"
                    options={[
                        {
                            value: 'latin',
                            label: t('accounts.staff_prefs.digits_latin'),
                        },
                        {
                            value: 'bangla',
                            label: t('accounts.staff_prefs.digits_bangla'),
                        },
                    ]}
                />
                <Checkbox
                    label={t('accounts.staff_prefs.large_text')}
                    hint={t('accounts.staff_prefs.large_text_hint')}
                    error={errors.large_text}
                    checked={choices.large_text}
                    onCheckedChange={(state) =>
                        change({ large_text: state === true })
                    }
                />
                <Checkbox
                    label={t('accounts.staff_prefs.low_data')}
                    hint={t('accounts.staff_prefs.low_data_hint')}
                    error={errors.low_data_mode}
                    checked={choices.low_data_mode}
                    onCheckedChange={(state) =>
                        change({ low_data_mode: state === true })
                    }
                />
                {saved ? (
                    <Alert
                        tone="success"
                        announce
                        title={t('accounts.staff_prefs.saved')}
                    />
                ) : null}
                <Button type="submit" loading={busy} className="self-start">
                    {t('accounts.staff_prefs.save')}
                </Button>
            </form>
        </section>
    );
}
