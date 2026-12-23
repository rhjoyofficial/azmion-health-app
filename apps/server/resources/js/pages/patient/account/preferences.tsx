// PA-93 Preferences (WB-27 tab, plan-WP-08 decision 10): language, digits, large text and low-data
// mode, saved on the account so they follow the person to every device. The current choices are the
// shared `prefs`; Save sends all four in one PUT to the URL from the props, and the server answers
// with the page in the new language and digits. Radios and ticks, not a segmented control or a
// switch: every target is 44 px, and nothing changes until Save is pressed.
import { useState } from 'react';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import {
    AccountCard,
    AccountPage,
    useBusy,
    usePlainRun,
} from '@/kit/accounts/account-page';
import { usePageErrors } from '@/kit/auth/code-step';
import { Alert } from '@/kit/feedback/alert';
import { Checkbox } from '@/kit/forms/checkbox';
import { RadioGroup } from '@/kit/forms/radio-group';
import type { Digits } from '@/kit/i18n/format';
import { usePrefs } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { PreferencesPageProps } from '@/types/accounts-pages';
import type { Locale } from '@/types/ui-kit';

// Each language in its own words, whatever the page language.
const languageWord: Record<Locale, string> = { bn: 'বাংলা', en: 'English' };

export default function Preferences({ tabs, actions }: PreferencesPageProps) {
    const { t } = useI18n();
    const prefs = usePrefs();
    const errors = usePageErrors();
    const { busy, send } = useBusy(usePlainRun());
    const [locale, setLocale] = useState<Locale>(prefs.locale);
    const [digits, setDigits] = useState<Digits>(prefs.digits);
    const [largeText, setLargeText] = useState(prefs.large_text);
    const [lowData, setLowData] = useState(prefs.low_data);
    const [saved, setSaved] = useState(false);

    // A changed choice is not saved yet: the "saved" line goes away.
    function change<T>(set: (value: T) => void): (value: T) => void {
        return (value) => {
            setSaved(false);
            set(value);
        };
    }

    return (
        <AccountPage
            title={t('accounts.tabs.preferences')}
            intro={t('accounts.preferences.intro')}
            tabs={tabs}
            activeTab="preferences"
        >
            <AccountCard title={t('accounts.preferences.card')}>
                <form
                    noValidate
                    className="flex flex-col gap-5"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (busy) {
                            return;
                        }

                        setSaved(false);
                        send(
                            {
                                method: 'put',
                                url: actions.save,
                                data: {
                                    locale,
                                    digits,
                                    large_text: largeText,
                                    low_data_mode: lowData,
                                },
                            },
                            { onSuccess: () => setSaved(true) },
                        );
                    }}
                >
                    {prefs.locales.length > 1 ? (
                        <RadioGroup<Locale>
                            label={t('accounts.preferences.language')}
                            error={errors.locale}
                            value={locale}
                            onChange={change(setLocale)}
                            orientation="horizontal"
                            options={prefs.locales.map((code) => ({
                                value: code,
                                label: (
                                    <span lang={code}>
                                        {languageWord[code]}
                                    </span>
                                ),
                            }))}
                        />
                    ) : null}
                    <RadioGroup<Digits>
                        label={t('accounts.preferences.digits')}
                        hint={t('accounts.preferences.digits_hint')}
                        error={errors.digits}
                        value={digits}
                        onChange={change(setDigits)}
                        orientation="horizontal"
                        options={[
                            {
                                value: 'latin',
                                label: t('accounts.preferences.digits_latin'),
                            },
                            {
                                value: 'bangla',
                                label: t('accounts.preferences.digits_bangla'),
                            },
                        ]}
                    />
                    <Checkbox
                        label={t('accounts.preferences.large_text')}
                        hint={t('accounts.preferences.large_text_hint')}
                        error={errors.large_text}
                        checked={largeText}
                        onCheckedChange={(state) =>
                            change(setLargeText)(state === true)
                        }
                    />
                    <Checkbox
                        label={t('accounts.preferences.low_data')}
                        hint={t('accounts.preferences.low_data_hint')}
                        error={errors.low_data_mode}
                        checked={lowData}
                        onCheckedChange={(state) =>
                            change(setLowData)(state === true)
                        }
                    />
                    {saved ? (
                        <Alert
                            tone="success"
                            announce
                            title={t('accounts.preferences.saved')}
                        />
                    ) : null}
                    <LimitLine sending={busy} />
                    <Button type="submit" loading={busy} className="self-start">
                        {t('common.actions.save')}
                    </Button>
                </form>
            </AccountCard>
        </AccountPage>
    );
}
