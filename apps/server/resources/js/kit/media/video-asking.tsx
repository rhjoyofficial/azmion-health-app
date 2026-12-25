// A button of a video page that asks once more before it sends (plan-WP-23, 23a). What the server refuses stands in the question,
// which stays open with what was typed.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import type { ConfirmDialogProps } from '@/kit/feedback/confirm-dialog';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useVideoSend } from './video-send';
import type { VideoWrite } from './video-send';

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
    /** What a yes sends. */
    write: (reason: string | undefined) => VideoWrite;
    /** With the yes, before it is sent. */
    onPress?: () => void;
}) {
    const { send, busy, errors, setErrors } = useVideoSend();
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
                    onPress?.();
                    send(write(reason), { onDone: close, onStale: close });
                }}
            >
                <OtherErrors errors={errors} fields={[]} />
            </ConfirmDialog>
        </>
    );
}
