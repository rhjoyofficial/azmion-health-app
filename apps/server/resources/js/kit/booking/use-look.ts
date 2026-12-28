// "Look" after an answer that got lost. The address of a booking shows the steps until it is paid, and then the consult; a time that
// was let go shows that. Only a part is asked for: when the server fails again it answers with no other page, and nothing on this
// one is lost. Another page opens at its top, and it asks first when it would take away words or a recording (use-send.ts).
import { useSend } from './use-send';

const PARTS_OF_STEPS = [
    'booking',
    'payBy',
    'serverNow',
    'consent',
    'pay',
    'cancel',
];

export function useLook(parts: string[] = PARTS_OF_STEPS) {
    const { busy, send } = useSend();

    return {
        looking: busy,
        /** `same`: this page came again, so nothing has changed about the booking. */
        look: (same: () => void) =>
            send(
                'get',
                window.location.pathname,
                {},
                {
                    only: parts,
                    onDone: (_page, isElsewhere) => {
                        if (!isElsewhere) {
                            same();
                        }
                    },
                },
            ),
    };
}
