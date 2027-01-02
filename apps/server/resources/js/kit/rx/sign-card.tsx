// Look, then sign (plan-WP-17 decisions 21, 22 and 25). First the draft is saved, then the server gives the words, then one tap signs
// exactly these words. No answer: the page asks until it knows, and says neither "signed" nor "not signed" before.
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { StepUpDialog } from '@/kit/auth/step-up-dialog';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { RxPreview, RxWritingPage } from '@/types/prescriptions-pages';
import { AGAIN_AFTER_MS } from './use-rx-draft';
import type { RxSaved } from './use-rx-draft';
import { useOnce } from './use-once';
import { WordsView } from './words-view';
import type { RxClosing } from './writing';

type Look = {
    /** The version of the draft these words were made of. */
    version: string;
    preview: RxPreview;
};

export function SignCard({
    saved,
    isSaved,
    save,
    page,
    closing,
    onSigned,
}: {
    saved: RxSaved | null;
    /** Nothing is typed that the server does not have. */
    isSaved: boolean;
    save: () => Promise<string | null>;
    page: Pick<
        RxWritingPage,
        'consult' | 'actions' | 'missingForSigning' | 'ownStepUp'
    >;
    closing?: RxClosing;
    onSigned: () => void;
}) {
    const { t } = useI18n();
    const { consult, actions, ownStepUp, missingForSigning } = page;
    const [look, setLook] = useState<Look | null>(null);
    const [isLooking, setLooking] = useState(false);
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [isStepUp, setStepUp] = useState(false);
    // unknown: the press went out and no answer came. there: the server says it still is a draft.
    const [doubt, setDoubt] = useState<'unknown' | 'there' | null>(null);
    const { run, busy } = useOnce();
    const tries = useRef(0);
    // The words that are signed: the second half of a double tap may come after a fast answer.
    const signedHash = useRef<string | null>(null);

    const isRunning = consult.status !== 'ended' && consult.status !== 'closed';
    // Words of an older draft may not be signed, and may not be read as today's.
    const isFresh = look !== null && isSaved && look.version === saved?.version;
    const needsReason =
        consult.status === 'ended' && consult.openPoints.length > 0;
    const versionNo = saved?.versionNo;

    // Asks until it knows (decision 25).
    useEffect(() => {
        if (doubt !== 'unknown') {
            return;
        }

        let timer: number | undefined;
        let isGone = false;
        const ask = async () => {
            const answer = await requestJson<RxWritingPage>(actions.page, {
                method: 'GET',
            });

            if (isGone) {
                return;
            }

            if (answer.ok) {
                tries.current = 0;

                if (answer.data.signed?.version === versionNo) {
                    onSigned();
                } else {
                    setDoubt('there');
                }

                return;
            }

            plan();
        };
        const plan = () => {
            const wait =
                AGAIN_AFTER_MS[
                    Math.min(tries.current, AGAIN_AFTER_MS.length - 1)
                ];
            tries.current += 1;
            timer = window.setTimeout(() => void ask(), wait);
        };

        plan();

        return () => {
            isGone = true;
            window.clearTimeout(timer);
        };
    }, [doubt, actions.page, versionNo, onSigned]);

    const preview = async () => {
        setError(null);
        setLooking(true);
        const version = await save();

        if (version === null) {
            setLooking(false);
            setError(t('rx_page.sign.not_saved'));

            return;
        }

        const answer = await requestJson<RxPreview>(actions.preview, {
            body: { version },
        });
        setLooking(false);

        if (answer.ok) {
            setLook({ version, preview: answer.data });
        } else {
            setLook(null);
            setError(answer.message ?? t('rx_page.not_known'));
        }
    };

    const sign = async () => {
        if (
            look === null ||
            saved === null ||
            signedHash.current === look.preview.wordsHash
        ) {
            return;
        }

        setError(null);
        setDoubt(null);

        // The signature closes the consult, and with it everything else that is written in it.
        if (
            closing !== undefined &&
            consult.status === 'ended' &&
            !(await closing.before())
        ) {
            setError(closing.failed);

            return;
        }

        const result = await run(saved.actions.sign, {
            wordsHash: look.preview.wordsHash,
            closeReason: needsReason ? reason.trim() : null,
        });

        if (result === null) {
            return;
        }

        if (result.is === 'done') {
            signedHash.current = look.preview.wordsHash;
            setLook(null);
            onSigned();
        } else if (result.is === 'unknown') {
            setDoubt('unknown');
        } else if (result.failure.code === 'second_step_needed') {
            if (ownStepUp === null) {
                setError(result.failure.message);
            } else {
                setStepUp(true);
            }
        } else {
            setError(result.failure.message ?? t('rx_page.not_known'));

            if (result.failure.code === 'changed_since_preview') {
                setLook(null);
            }
        }
    };

    const check = look?.preview.check;
    const waiting = (check?.findings ?? []).filter(
        (one) =>
            one.level === 'stop' ||
            ((one.level === 'serious' || one.level === 'tick') &&
                !one.answered),
    );
    const missing = look?.preview.missingFacts ?? [];
    const maySign =
        isFresh &&
        waiting.length === 0 &&
        missing.length === 0 &&
        !isRunning &&
        missingForSigning.length === 0 &&
        (!needsReason || reason.trim() !== '');

    return (
        <div className="flex flex-col gap-4">
            {missingForSigning.length > 0 ? (
                <Alert tone="warning" title={t('rx_page.lock.title')}>
                    <ul className="list-disc pl-5">
                        {missingForSigning.map((one) => (
                            <li key={one}>{t(`rx_page.lock.${one}`)}</li>
                        ))}
                    </ul>
                </Alert>
            ) : null}
            {isRunning ? (
                <p className="text-body text-text-primary">
                    {t('rx_page.sign.after_call')}
                </p>
            ) : null}
            <Button
                variant={isFresh ? 'secondary' : 'primary'}
                className="h-auto min-h-touch max-w-full self-start py-2 whitespace-normal"
                loading={isLooking}
                onClick={() => void preview()}
            >
                {t(isFresh ? 'rx_page.sign.look_again' : 'rx_page.sign.look')}
            </Button>
            {look !== null && !isFresh ? (
                <p role="status" className="text-body text-text-primary">
                    {t('rx_page.sign.changed')}
                </p>
            ) : null}
            {look !== null && isFresh ? (
                <>
                    <WordsView words={look.preview.words} />
                    {missing.length > 0 || waiting.length > 0 ? (
                        <Alert
                            tone="danger"
                            announce
                            title={t('rx_page.sign.open')}
                        >
                            <ul className="list-disc pl-5">
                                {missing.map((one) => (
                                    <li key={one}>
                                        {t(`rx_page.sign.missing.${one}`)}
                                    </li>
                                ))}
                                {waiting.map((one) => (
                                    <li key={one.key}>{one.text}</li>
                                ))}
                            </ul>
                        </Alert>
                    ) : null}
                    {needsReason ? (
                        <ul className="flex list-disc flex-col gap-1 pl-5 text-body text-text-primary">
                            {consult.openPoints.map((point) => (
                                <li key={point}>
                                    {t(`rx_page.sign.open.${point}`)}
                                </li>
                            ))}
                        </ul>
                    ) : null}
                    {needsReason ? (
                        <FormField
                            label={t('rx_page.sign.close_reason')}
                            hint={t('rx_page.sign.close_reason_hint')}
                            required
                        >
                            {(control) => (
                                <Textarea
                                    {...control}
                                    rows={2}
                                    maxLength={500}
                                    value={reason}
                                    onChange={(event) =>
                                        setReason(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                    ) : null}
                    {closing === undefined ||
                    consult.status !== 'ended' ? null : (
                        <p className="text-body text-text-primary">
                            {closing.hint}
                        </p>
                    )}
                    <Button
                        className="self-start"
                        disabled={!maySign || doubt === 'unknown'}
                        loading={busy}
                        onClick={() => void sign()}
                    >
                        {t('rx_page.sign.sign')}
                    </Button>
                </>
            ) : null}
            {doubt === null ? null : (
                <Alert
                    tone="warning"
                    announce
                    title={t(`rx_page.sign.doubt_${doubt}`)}
                />
            )}
            {error === null ? null : (
                <Alert tone="danger" announce title={error} />
            )}
            {ownStepUp === null ? null : (
                <StepUpDialog
                    open={isStepUp}
                    onOpenChange={setStepUp}
                    method={ownStepUp.method}
                    stepUpUrl={ownStepUp.url}
                    stepUpMinutes={ownStepUp.minutes}
                    onConfirmed={() => {
                        setStepUp(false);
                        void sign();
                    }}
                />
            )}
        </div>
    );
}
