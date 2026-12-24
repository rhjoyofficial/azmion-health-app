// A request without an answer (review of the patient pages): the line was dead, or the server had a
// fault. The page must not stay silent: somebody who pressed "Stop sharing" would believe that the
// doctor is locked out. An open dialog says it itself (`FailedLine`), everything else says it at
// the top of the page (`FailedAlert`, in VaultFrame). A visit that handles its own failure (a list, the
// picture links) returns false there, and Inertia then fires no global event.
//
// The words are careful on purpose. An answer can also be lost AFTER the server did the work, so
// each says what to go by until it is tried again, on the safe side for the person's papers.
import { router } from '@inertiajs/react';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import { useIntoView } from '@/kit/accounts/account-page';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';

export type FailedWrite = 'change' | 'stop' | 'share' | 'add';

type Failure = { what: FailedWrite | 'open'; why: 'offline' | 'server' };

/** The failures an open dialog has shown, so that the page does not show them again. */
const claimed = new WeakSet<object>();

function listen(heard: (answer: object, why: Failure['why']) => void) {
    const offs = [
        router.on('networkError', (event) => {
            event.preventDefault();
            heard(event.detail.error, 'offline');
        }),
        router.on('httpException', (event) => {
            const { response } = event.detail;

            if (response.status >= 500) {
                // Without this, Inertia opens the raw page of the server in a dialog of its own.
                event.preventDefault();
                heard(response, 'server');
            }
        }),
    ];

    return () => offs.forEach((off) => off());
}

function FailureWords({ failure }: { failure: Failure }) {
    const { t } = useI18n();
    const place = useIntoView(failure);

    return (
        <div ref={place}>
            <Alert
                tone="danger"
                announce
                title={t(`vault_pages.failed.${failure.what}`)}
            >
                {`${t(`vault_pages.failed.${failure.why}`)} ${t(`vault_pages.failed.${failure.what}_hint`)}`}
            </Alert>
        </div>
    );
}

/** In a form or a dialog: `sending` = its own write is on its way, only then the failure is its own. */
export function FailedLine({
    sending,
    what = 'change',
}: {
    sending: boolean;
    what?: FailedWrite;
}) {
    const [failure, setFailure] = useState<Failure | null>(null);
    const [wasSending, setWasSending] = useState(sending);

    // A new send takes the old words away (adjusting state on a prop change, during render).
    if (sending !== wasSending) {
        setWasSending(sending);

        if (sending) {
            setFailure(null);
        }
    }

    const heard = useEffectEvent((answer: object, why: Failure['why']) => {
        if (sending) {
            claimed.add(answer);
            setFailure({ what, why });
        }
    });

    useEffect(() => listen((answer, why) => heard(answer, why)), []);

    return failure === null ? null : <FailureWords failure={failure} />;
}

/** At the top of the page: what no dialog has said. The words go when the next request starts. */
export function FailedAlert({ what }: { what: FailedWrite }) {
    const [failure, setFailure] = useState<Failure | null>(null);
    const opening = useRef(false);
    const heard = useEffectEvent((why: Failure['why']) =>
        setFailure({ what: opening.current ? 'open' : what, why }),
    );

    useEffect(() => {
        const offs = [
            router.on('start', ({ detail: { visit } }) => {
                opening.current = visit.method === 'get';
                setFailure(null);
            }),
            listen((answer, why) => {
                // After every open dialog has heard the same event.
                queueMicrotask(() => {
                    if (!claimed.has(answer)) {
                        heard(why);
                    }
                });
            }),
        ];

        return () => offs.forEach((off) => off());
    }, []);

    return failure === null ? null : <FailureWords failure={failure} />;
}
