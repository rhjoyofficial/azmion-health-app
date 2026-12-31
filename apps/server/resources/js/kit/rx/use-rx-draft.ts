// The draft of a prescription that saves itself (plan-WP-17 decisions 2 and 3). Two seconds after the last key the whole draft goes to
// the server with the version the page knows. No answer: it tries again after 2, 5, 10 and then every 15 seconds and says since when.
// Another window was faster: nothing is mixed, the page keeps the words only to be copied. The unsaved words live in the memory of
// this page and nowhere else: a shared computer must not keep the illness of a patient.
import { useCallback, useEffect, useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import type {
    RxCheck,
    RxDraft,
    RxFacts,
    RxLine,
    RxTest,
} from '@/types/prescriptions-pages';
import { without } from './without';

export type RxInput = {
    diagnosis: string;
    adviceBn: string;
    adviceEn: string;
    followUpAfterDays: number | null;
    facts: RxFacts;
    lines: RxLine[];
    tests: RxTest[];
    /** By the key of the finding. */
    answers: Record<string, string | null>;
    /** The draft of the AI the doctor took a line from. */
    aiDraftId?: string | null;
};

/** What the page knows from the last save. */
export type RxSaved = Pick<
    RxDraft,
    | 'prescriptionId'
    | 'number'
    | 'versionNo'
    | 'version'
    | 'savedAt'
    | 'check'
    | 'actions'
>;

export type RxSaveState =
    | { is: 'saved' }
    /** Typed, not sent yet, or on its way. */
    | { is: 'waiting' }
    /** No answer; it tries again by itself. */
    | { is: 'unsaved'; since: Date }
    /** The server does not take it as it stands: the page shows where. */
    | { is: 'wrong'; errors: Record<string, string> }
    /** Saved in another window meanwhile. */
    | { is: 'stale' }
    /** It cannot be written any more (signed, closed, too late), or the login has ended. */
    | { is: 'refused'; words: string | null };

export const SAVE_AFTER_MS = 2_000;
export const AGAIN_AFTER_MS = [2_000, 5_000, 10_000, 15_000];

export const noFacts: RxFacts = {
    allergies: { answer: null, said: [] },
    pregnancy: null,
    weight: { kg: null, not_known: false, said_by: null },
    age_years: null,
};

export function inputOf(draft: RxDraft | null): RxInput {
    return {
        diagnosis: draft?.diagnosis ?? '',
        adviceBn: draft?.adviceBn ?? '',
        adviceEn: draft?.adviceEn ?? '',
        followUpAfterDays: draft?.followUpAfterDays ?? null,
        facts: draft?.facts ?? noFacts,
        lines: draft?.lines ?? [],
        tests: draft?.tests ?? [],
        answers: Object.fromEntries(
            (draft?.check.findings ?? [])
                .filter((one) => one.answered)
                .map((one) => [one.key, one.answer]),
        ),
    };
}

function savedOf(draft: RxDraft): RxSaved {
    const { prescriptionId, number, versionNo, version, savedAt } = draft;
    const { check, actions } = draft;

    return {
        prescriptionId,
        number,
        versionNo,
        version,
        savedAt,
        check,
        actions,
    };
}

const orNull = (words: string) => (words.trim() === '' ? null : words);

function bodyOf(input: RxInput, version: string | null) {
    return {
        version,
        ...(input.aiDraftId ? { aiDraftId: input.aiDraftId } : {}),
        diagnosis: orNull(input.diagnosis),
        adviceBn: orNull(input.adviceBn),
        adviceEn: orNull(input.adviceEn),
        followUpAfterDays: input.followUpAfterDays,
        facts: input.facts,
        lines: input.lines.map((line) => ({
            ...without(line, 'contents', 'sentence'),
            contentIds: line.contents.map((one) => one.id),
        })),
        tests: input.tests,
        answers: Object.entries(input.answers).map(([key, text]) => ({
            key,
            text,
        })),
    };
}

/** Are these the words we sent? Only the keys of the lines are the server's; an empty amount and a zero are the same to it. */
export function isSame(draft: RxDraft, sent: RxInput): boolean {
    const number = (amount: string | null) => Number(amount ?? 0);
    const plain = (input: RxInput) => {
        const place = new Map(
            input.lines.map((line, index) => [line.key, index]),
        );

        return JSON.stringify({
            ...bodyOf(input, null),
            // The answers follow the findings, and those change with the rules.
            answers: null,
            aiDraftId: null,
            lines: input.lines.map((line) => ({
                ...without(line, 'key', 'sentence'),
                name: line.name.toUpperCase(),
                contents: line.contents.map((one) => one.id).sort(),
                morning: number(line.morning),
                noon: number(line.noon),
                night: number(line.night),
                amount: number(line.amount),
                maxPerDay: number(line.maxPerDay),
                continuesKey:
                    line.continuesKey === null
                        ? null
                        : place.get(line.continuesKey),
            })),
        });
    };

    return plain(inputOf(draft)) === plain(sent);
}

/** The server gave the lines their keys and their sentences; what was typed while it answered stays. */
export function withAnswer(
    now: RxInput,
    sent: RxInput,
    draft: RxDraft,
): RxInput {
    const answerOf = new Map(
        sent.lines.map((line, index) => [line.key, draft.lines[index]]),
    );
    const keyOf = (key: string | null) =>
        key === null ? null : (answerOf.get(key)?.key ?? key);
    const sentBy = new Map(sent.lines.map((line) => [line.key, line]));

    return {
        ...now,
        lines: now.lines.map((line) => {
            const answer = answerOf.get(line.key);

            if (answer === undefined) {
                return { ...line, continuesKey: keyOf(line.continuesKey) };
            }

            return sentBy.get(line.key) === line
                ? answer
                : {
                      ...line,
                      key: answer.key,
                      continuesKey: keyOf(line.continuesKey),
                  };
        }),
    };
}

export function useRxDraft(first: RxDraft | null, saveUrl: string) {
    const [input, setInput] = useState<RxInput>(() => inputOf(first));
    const [saved, setSaved] = useState<RxSaved | null>(() =>
        first === null ? null : savedOf(first),
    );
    const [state, setState] = useState<RxSaveState>({ is: 'saved' });
    // What the timers and the running request read: always the newest.
    const now = useRef(input);
    const version = useRef(first?.version ?? null);
    const isDirty = useRef(false);
    const running = useRef<Promise<string | null> | null>(null);
    const timer = useRef<number | undefined>(undefined);
    const failures = useRef(0);
    const since = useRef<Date | null>(null);
    const isOver = useRef(false);
    // The words of a save whose answer never came.
    const unknown = useRef<RxInput | null>(null);
    // `save` for itself: it follows on a running one and tries again after a while.
    const again = useRef<() => Promise<string | null>>(() =>
        Promise.resolve(null),
    );

    /** Saves now. The version the server has when nothing is unsaved any more, else null. */
    const save = useCallback((): Promise<string | null> => {
        window.clearTimeout(timer.current);
        const isClean = () => (isDirty.current ? null : version.current);

        if (running.current !== null) {
            // One at a time: the next one carries what this one does not.
            return running.current.then(() =>
                isDirty.current && !isOver.current
                    ? again.current()
                    : isClean(),
            );
        }

        if (!isDirty.current || isOver.current) {
            return Promise.resolve(isClean());
        }

        const sent = now.current;
        isDirty.current = false;

        const send = async (): Promise<string | null> => {
            const answer = await requestJson<RxDraft>(saveUrl, {
                method: 'PUT',
                body: bodyOf(sent, version.current),
            });

            const take = (draft: RxDraft, words: RxInput) => {
                version.current = draft.version;
                failures.current = 0;
                since.current = null;
                unknown.current = null;
                now.current = withAnswer(now.current, words, draft);
                setInput(now.current);
                setSaved(savedOf(draft));
                setState({ is: isDirty.current ? 'waiting' : 'saved' });

                return isClean();
            };

            if (answer.ok) {
                return take(answer.data, sent);
            }

            isDirty.current = true;

            if (answer.code === 'stale_write' && unknown.current !== null) {
                // The other window may have been this one: a save whose answer got lost. Look before saying so.
                const lost = unknown.current;
                const look = await requestJson<{ draft: RxDraft | null }>(
                    saveUrl,
                    { method: 'GET' },
                );

                if (
                    look.ok &&
                    look.data.draft !== null &&
                    isSame(look.data.draft, lost)
                ) {
                    take(look.data.draft, lost);
                    timer.current = window.setTimeout(
                        () => void again.current(),
                        0,
                    );

                    return null;
                }
            }

            if (answer.status === 422) {
                setState({ is: 'wrong', errors: answer.errors });

                return null;
            }

            if (answer.status === 409 && answer.code === 'stale_write') {
                isOver.current = true;
                setState({ is: 'stale' });

                return null;
            }

            if ([401, 403, 404, 409, 419].includes(answer.status)) {
                isOver.current = true;
                setState({ is: 'refused', words: answer.message });

                return null;
            }

            // Nobody knows whether it was saved. Sending the same words again does no harm: the server refuses an old version.
            unknown.current = sent;
            since.current ??= new Date();
            setState({ is: 'unsaved', since: since.current });
            const wait =
                AGAIN_AFTER_MS[
                    Math.min(failures.current, AGAIN_AFTER_MS.length - 1)
                ];
            failures.current += 1;
            timer.current = window.setTimeout(() => void again.current(), wait);

            return null;
        };

        const request = send().finally(() => {
            running.current = null;
        });
        running.current = request;

        return request;
    }, [saveUrl]);

    useEffect(() => {
        again.current = save;
    }, [save]);

    const change = useCallback(
        (next: (input: RxInput) => RxInput) => {
            if (isOver.current) {
                return;
            }

            now.current = next(now.current);
            isDirty.current = true;
            setInput(now.current);

            // While the line is dead the clock of the next try goes on; a key pressed meanwhile does not start it anew.
            if (since.current === null) {
                setState({ is: 'waiting' });
                window.clearTimeout(timer.current);
                timer.current = window.setTimeout(
                    () => void save(),
                    SAVE_AFTER_MS,
                );
            }
        },
        [save],
    );

    useEffect(() => () => window.clearTimeout(timer.current), []);

    return { input, saved, state, change, save };
}

export type RxDraftHook = ReturnType<typeof useRxDraft>;

export const emptyCheck: RxCheck = {
    findings: [],
    pairs: 0,
    contents: 0,
    pregnancyRules: 0,
    sampleRules: false,
};
