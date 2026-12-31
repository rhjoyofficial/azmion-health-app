// The form that counts the numbers of a day again (plan-WP-24 decision 9). home-work.tsx loads it when somebody opens it.
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { useI18n } from '@/kit/i18n/i18n';

export function CountAgainForm({
    url,
    takesFocus,
}: {
    url: string;
    /** It comes in place of the button that was pressed, so the keyboard goes on here. */
    takesFocus: boolean;
}) {
    const { t } = useI18n();
    const form = useRef<HTMLFormElement>(null);
    const [day, setDay] = useState<string | null>(null);
    const [error, setError] = useState<string>();
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (takesFocus) {
            form.current?.focus();
        }
    }, [takesFocus]);

    return (
        <form
            ref={form}
            tabIndex={-1}
            noValidate
            className="flex max-w-sm flex-col gap-4 outline-none"
            onSubmit={(event) => {
                event.preventDefault();

                if (day === null) {
                    setError(t('staff_home.again.wrong_day'));

                    return;
                }

                router.post(
                    `${url}/${day}/again`,
                    {},
                    {
                        preserveScroll: true,
                        onStart: () => {
                            setBusy(true);
                            setError(undefined);
                        },
                        onError: (errors) => setError(errors.day),
                        onFinish: () => setBusy(false),
                    },
                );
            }}
        >
            <FormField
                label={t('staff_home.again.day')}
                hint={t('staff_home.again.hint')}
                error={error}
                required
            >
                {(control) => (
                    <DateInput
                        {...control}
                        onValueChange={(result) => setDay(result.value)}
                    />
                )}
            </FormField>
            <Button type="submit" className="self-start" loading={busy}>
                {t('staff_home.again.go')}
            </Button>
        </form>
    );
}
