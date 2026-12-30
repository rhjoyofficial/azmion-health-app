// Somebody was invited into a call (plan-WP-16 decision 6): they type the code of the SMS and accept the terms of a guest. The page
// says the same to everybody, invited or not. The answer of the server leads into the call.
import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { Checkbox } from '@/kit/forms/checkbox';
import { FormField } from '@/kit/forms/form-field';
import { OtpInput } from '@/kit/forms/otp-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { CallCodePage } from '@/types/calls-pages';

export default function CallCode({ terms, postUrl }: CallCodePage) {
    const { t } = useI18n();
    const errors = usePageErrors();
    const [code, setCode] = useState('');
    const [hasAgreed, setHasAgreed] = useState(false);
    const [isBusy, setIsBusy] = useState(false);
    const [missing, setMissing] = useState<{ code?: string; agreed?: string }>(
        {},
    );
    const title = t('call.code.title');

    const join = (event: FormEvent) => {
        event.preventDefault();
        const now = {
            ...(code.length === 6 ? {} : { code: t('call.code.incomplete') }),
            ...(hasAgreed ? {} : { agreed: t('call.code.agree_first') }),
        };
        setMissing(now);

        if (isBusy || Object.keys(now).length > 0) {
            return;
        }
        router.post(
            postUrl,
            {
                code,
                version: terms.version,
                locale: terms.locale,
                agreed: true,
            },
            {
                preserveScroll: true,
                onStart: () => setIsBusy(true),
                onFinish: () => setIsBusy(false),
            },
        );
    };

    return (
        <AuthWorkArea
            surface="patient_web"
            title={title}
            activeKey="home"
            actingFor={null}
        >
            <form
                noValidate
                onSubmit={join}
                className="mx-auto flex w-full max-w-xl min-w-0 flex-col gap-6"
            >
                <header className="flex flex-col gap-2">
                    <h1 className="text-h1 text-text-primary">{title}</h1>
                    <p className="text-body text-text-secondary">
                        {t('call.code.intro')}
                    </p>
                </header>
                <FormField
                    label={t('call.code.field')}
                    error={missing.code ?? errors.code}
                >
                    {(control) => (
                        <OtpInput
                            {...control}
                            value={code}
                            onChange={setCode}
                        />
                    )}
                </FormField>
                <section
                    lang={terms.locale}
                    aria-label={terms.title}
                    className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4"
                >
                    <h2 className="text-h3 text-text-primary">{terms.title}</h2>
                    {terms.body.split(/\n{2,}/).map((paragraph) => (
                        <p
                            key={paragraph}
                            className="text-body break-words text-text-primary"
                        >
                            {paragraph}
                        </p>
                    ))}
                </section>
                <Checkbox
                    label={t('call.code.agree')}
                    checked={hasAgreed}
                    onCheckedChange={(checked) =>
                        setHasAgreed(checked === true)
                    }
                    error={missing.agreed ?? errors.agreed}
                    required
                />
                <Button type="submit" loading={isBusy} className="self-start">
                    {t('call.join')}
                </Button>
            </form>
        </AuthWorkArea>
    );
}
