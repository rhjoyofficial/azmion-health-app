// What the desks of support and of complaints share: the number that is shown only when it is asked for, and a write by one button.
import { Phone } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { useI18n } from '@/kit/i18n/i18n';
import type { useAdminRun } from '@/kit/layouts/admin-page';

function CallLink({ phone }: { phone: string }) {
    const { t } = useI18n();

    return (
        <a
            href={`tel:${phone}`}
            className="inline-flex min-h-touch items-center gap-2 self-start text-body-strong whitespace-nowrap text-text-link underline underline-offset-4"
        >
            <Phone aria-hidden className="size-4 shrink-0" />
            {t('admin_common.phone.call', { phone })}
        </a>
    );
}

/** The whole number comes only when it is asked for, and stays on this page alone. */
export function WholeNumber({
    masked,
    url,
}: {
    masked: string | null;
    url: string;
}) {
    const { t } = useI18n();
    const [phone, setPhone] = useState<string | null>(null);
    const [state, setState] = useState<'idle' | 'busy' | 'failed'>('idle');

    if (masked === null) {
        return (
            <p className="text-body text-text-secondary">
                {t('admin_common.phone.none')}
            </p>
        );
    }

    if (phone !== null) {
        return <CallLink phone={phone} />;
    }

    return (
        <div className="flex flex-col items-start gap-1">
            <p
                dir="ltr"
                className="text-body whitespace-nowrap text-text-primary"
            >
                {masked}
            </p>
            <Button
                variant="secondary"
                className="h-auto min-h-touch max-w-full py-2 text-center whitespace-normal"
                loading={state === 'busy'}
                onClick={() => {
                    setState('busy');
                    void requestJson<{ phone: string | null }>(url).then(
                        (answer) => {
                            setPhone(answer.ok ? answer.data.phone : null);
                            setState(answer.ok ? 'idle' : 'failed');
                        },
                    );
                }}
            >
                {t('admin_common.phone.show')}
            </Button>
            <p
                role={state === 'failed' ? 'alert' : undefined}
                className="text-small text-text-secondary"
            >
                {t(
                    state === 'failed'
                        ? 'admin_common.phone.failed'
                        : 'admin_common.phone.hint',
                )}
            </p>
        </div>
    );
}

/** One press, one write without a form. What it refuses is heard by the page. */
export function ActButton({
    url,
    data = {},
    label,
    run,
    onRefused,
    variant = 'secondary',
}: {
    url: string;
    data?: Record<string, string>;
    label: string;
    run: ReturnType<typeof useAdminRun>['run'];
    onRefused: (errors: Record<string, string>) => void;
    variant?: 'primary' | 'secondary';
}) {
    const [busy, setBusy] = useState(false);

    return (
        <Button
            variant={variant}
            loading={busy}
            className="h-auto min-h-touch max-w-full py-2 text-center whitespace-normal"
            onClick={() => {
                setBusy(true);
                onRefused({});
                run(
                    { method: 'post', url, data },
                    {
                        onError: (errors) =>
                            onRefused(errors as Record<string, string>),
                        onFinish: () => setBusy(false),
                    },
                );
            }}
        >
            {label}
        </Button>
    );
}
