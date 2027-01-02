// "This call is recorded", on every side and as long as it is so (plan-WP-16 decision 26). It comes from the server; the page never works
// it out. The doctor also gets the sentence to say aloud, and the way on when the recorder does not come.
import { Circle, CircleSlash, Sparkles } from 'lucide-react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { CallPage } from '@/types/calls-pages';
import type { CallRoomStore, CallView } from './room-store';

export function RecordingLine({
    page,
    view,
    room,
}: {
    page: CallPage;
    view: CallView;
    room: CallRoomStore;
}) {
    const { t } = useI18n();
    const { recording, doctor } = view.state;

    if (recording === null) {
        return null;
    }
    const isRunning = recording === 'runs';

    return (
        <div className="flex min-w-0 flex-col gap-2 rounded-md bg-surface-sunken px-4 py-3">
            <p
                role="status"
                className="flex min-w-0 items-center gap-2 text-body text-text-primary"
            >
                <Icon
                    icon={isRunning ? Circle : CircleSlash}
                    size="sm"
                    className={
                        isRunning
                            ? 'fill-current text-text-danger'
                            : 'text-text-secondary'
                    }
                />
                {t(`call.recording.${recording}`)}
            </p>
            {view.state.aiListens ? (
                <p
                    role="status"
                    className="flex min-w-0 items-center gap-2 text-body text-text-primary"
                >
                    <Icon icon={Sparkles} size="sm" />
                    {t('call.ai_listens')}
                </p>
            ) : null}
            {isRunning && doctor !== null ? (
                <p className="text-body-strong text-text-primary">
                    {t('call.recording.say')}
                </p>
            ) : null}
            {doctor?.mayBeginWithout === true ? (
                <Button
                    variant="secondary"
                    loading={view.isBusy}
                    className="self-start"
                    onClick={() => void room.act(page.urls.withoutRecording)}
                >
                    {t('call.recording.go_on')}
                </Button>
            ) : null}
        </div>
    );
}
