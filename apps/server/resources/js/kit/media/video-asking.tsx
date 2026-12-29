// A button of a video page that asks once more before it sends (plan-WP-23, 23a). What the server refuses stands in the question,
// which stays open with what was typed.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import type { PendingAction } from '@/kit/auth/step-up-dialog';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import type { ConfirmDialogProps } from '@/kit/feedback/confirm-dialog';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useVideoSend } from './video-send';
import type { VideoWrite } from './video-send';
import { useNow } from './write-line';

export function Asking({
    button,
    write,
    onPress,
    ...dialog
}: Pick<
    ConfirmDialogProps,
    'title' | 'description' | 'confirmLabel' | 'reasonRequired'
> & {
    button: string;
    /** What a yes sends. Asked again for its data when its turn has come. */
    write: (
        reason: string | undefined,
    ) => VideoWrite & Pick<PendingAction, 'data'>;
    /** Just before it is sent. */
    onPress?: () => void;
}) {
    const { send, busy, errors, setErrors } = useVideoSend();
    const now = useNow({ write, onPress });
    const [isOpen, setOpen] = useState(false);
    const close = () => setOpen(false);

    return (
        <>
            <Button
                variant="secondary"
                className="self-start"
                onClick={() => setOpen(true)}
            >
                {button}
            </Button>
            <ConfirmDialog
                {...dialog}
                open={isOpen}
                onOpenChange={(open) => {
                    setOpen(open);
                    setErrors({});
                }}
                tone="danger"
                busy={busy !== null}
                onConfirm={(reason) => {
                    send(
                        {
                            ...write(reason),
                            data: () => {
                                now().onPress?.();

                                return now().write(reason).data;
                            },
                        },
                        { onDone: close, onStale: close },
                    );
                }}
            >
                <OtherErrors errors={errors} fields={[]} />
            </ConfirmDialog>
        </>
    );
}
