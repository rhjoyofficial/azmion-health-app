// What went wrong, in the words of the server where it has any, and the one thing that helps.
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import type { CallRoomStore, CallView } from './room-store';

export function ProblemLine({
    view,
    room,
}: {
    view: CallView;
    room: CallRoomStore;
}) {
    const { t } = useI18n();
    const { problem, phase } = view;

    // While the page tries by itself the bar of the network says so.
    if (problem === null || phase === 'coming_back') {
        return null;
    }

    return (
        <Alert
            tone={problem.code === 'other_device' ? 'warning' : 'danger'}
            announce
            title={problem.words ?? t(`call.problem.${problem.code}`)}
        >
            {problem.code === 'other_device' ? (
                <Button
                    size="sm"
                    variant="secondary"
                    className="mt-2"
                    onClick={() => void room.join(true)}
                >
                    {t('call.problem.here')}
                </Button>
            ) : null}
        </Alert>
    );
}
