// What the pages of the support desk share (AD-17, AD-18): states as words with a colour.
import type { BadgeTone } from '@/kit/display/badge';
import { Badge } from '@/kit/display/badge';
import { useI18n } from '@/kit/i18n/i18n';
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
