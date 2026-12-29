// What the pages of the support desk share (AD-17, AD-18): states as words with a colour, whom to call, and a write by one button.
import { Phone } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { BadgeTone } from '@/kit/display/badge';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
import type { useAdminRun } from '@/kit/layouts/admin-page';
import type {
    SupportTaskState,
    SupportThreadState,
} from '@/types/support-pages';

const threadTones: Record<SupportThreadState, BadgeTone> = {
    waiting: 'warning',
    answered: 'success',
    closed: 'neutral',
};

const taskTones: Record<SupportTaskState, BadgeTone> = {
    open: 'warning',
    in_progress: 'info',
    done: 'success',
    unreachable: 'danger',
    cancelled: 'neutral',
};

export function ThreadState({ state }: { state: SupportThreadState }) {
    const { t } = useI18n();

    return (
        <Badge tone={threadTones[state]}>
            {t(`support_office.state.${state}`)}
        </Badge>
    );
}

export function TaskState({ state }: { state: SupportTaskState }) {
    const { t } = useI18n();

    return (
        <Badge tone={taskTones[state]}>
            {t(`support_office.task_state.${state}`)}
        </Badge>
    );
}

export function CallLink({ phone }: { phone: string }) {
    const { t } = useI18n();

    return (
        <a
            href={`tel:${phone}`}
            className="inline-flex min-h-touch items-center gap-2 self-start text-body-strong whitespace-nowrap text-text-link underline underline-offset-4"
        >
            <Phone aria-hidden className="size-4 shrink-0" />
            {t('support_office.call', { phone })}
        </a>
    );
}

/** One press, one write without a form. What it refuses is heard by the page. */
export function ActButton({
    url,
    label,
    run,
    onRefused,
    variant = 'secondary',
}: {
    url: string;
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
                    { method: 'post', url, data: {} },
                    {
                        onError: (errors) => onRefused(errors as Record<string, string>),
                        onFinish: () => setBusy(false),
                    },
                );
            }}
        >
            {label}
        </Button>
    );
}
