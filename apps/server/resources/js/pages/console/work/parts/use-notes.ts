// The notes of a consult that save themselves (plan-WP-19 decision 9): two seconds after the last key, with the version the page knows.
// No answer: it tries again by itself and says since when. Another window was faster: both texts stand side by side and the doctor
// chooses; nothing is mixed and nothing is thrown away. What is not saved lives in the memory of this page only.
import { useCallback, useEffect, useRef, useState } from 'react';
import { requestJson } from '@/kit/admin/request-json';
import { AGAIN_AFTER_MS, SAVE_AFTER_MS } from '@/kit/rx/use-rx-draft';
import type { WorkNotes, WorkNoteWords } from '@/types/work-pages';

export const NOTE_FIELDS = [
    'subjective',
    'objective',
    'assessment',
    'plan',
] as const;

export type NotesState =
    | { is: 'saved' }
    | { is: 'waiting' }
    | { is: 'unsaved'; since: Date }
    | { is: 'wrong'; errors: Record<string, string> }
    /** Saved in another window meanwhile; `theirs` is what stands there. */
    | { is: 'stale'; theirs: WorkNotes }
    | { is: 'refused'; words: string | null };

export const wordsOf = (note: WorkNoteWords): WorkNoteWords => ({
    subjective: note.subjective,
    objective: note.objective,
    assessment: note.assessment,
    plan: note.plan,
});

/** The server cuts white space at both ends. */
export const isSameNote = (a: WorkNoteWords, b: WorkNoteWords) =>
    NOTE_FIELDS.every((field) => a[field].trim() === b[field].trim());

export function useNotes(first: WorkNotes, url: string) {
    const [input, setInput] = useState(() => wordsOf(first));
    const [savedAt, setSavedAt] = useState(first.savedAt);
    const [state, setState] = useState<NotesState>({ is: 'saved' });
    const now = useRef(input);
    const version = useRef(first.version);
    const isDirty = useRef(false);
    const isHeld = useRef(false);
    const running = useRef<Promise<boolean> | null>(null);
    const timer = useRef<number | undefined>(undefined);
    const failures = useRef(0);
    const since = useRef<Date | null>(null);
    // The words of a save whose answer never came.
    const unknown = useRef<WorkNoteWords | null>(null);
    // The draft of the AI the doctor took words from: it goes with the save.
    const fromDraft = useRef<string | null>(null);
    const again = useRef<() => Promise<boolean>>(() => Promise.resolve(true));

    /** Saves now. True when the server has everything that is typed. */
    const save = useCallback((): Promise<boolean> => {
        window.clearTimeout(timer.current);

        if (running.current !== null) {
            return running.current.then(() =>
                isDirty.current && !isHeld.current
                    ? again.current()
                    : !isDirty.current,
            );
        }

        if (!isDirty.current || isHeld.current) {
            return Promise.resolve(!isDirty.current);
        }

        const sent = now.current;
        isDirty.current = false;

        const take = (notes: WorkNotes) => {
            version.current = notes.version;
            failures.current = 0;
            since.current = null;
            unknown.current = null;
            setSavedAt(notes.savedAt);
            setState({ is: isDirty.current ? 'waiting' : 'saved' });

            // Typed while the answer was on its way.
            if (isDirty.current) {
                window.clearTimeout(timer.current);
                timer.current = window.setTimeout(
                    () => void again.current(),
                    SAVE_AFTER_MS,
                );
            }

            return !isDirty.current;
        };

        const plan = () => {
            unknown.current ??= sent;
            since.current ??= new Date();
            setState({ is: 'unsaved', since: since.current });
            const wait =
                AGAIN_AFTER_MS[
                    Math.min(failures.current, AGAIN_AFTER_MS.length - 1)
                ];
            failures.current += 1;
            timer.current = window.setTimeout(() => void again.current(), wait);

            return false;
        };

        const send = async (): Promise<boolean> => {
            const answer = await requestJson<WorkNotes>(url, {
                method: 'PUT',
                body: {
                    version: version.current,
                    ...sent,
                    ...(fromDraft.current === null
                        ? {}
                        : { ai_draft_id: fromDraft.current }),
                },
            });

            if (answer.ok) {
                return take(answer.data);
            }

            isDirty.current = true;

            if (answer.status === 409 && answer.code === 'stale_write') {
                const look = await requestJson<WorkNotes>(url, {
                    method: 'GET',
                });

                if (!look.ok) {
                    return plan();
                }

                // The other window was this one: a save whose answer got lost, or the same words twice.
                const lost = unknown.current;

                if (
                    isSameNote(look.data, sent) ||
                    (lost !== null && isSameNote(look.data, lost))
                ) {
                    isDirty.current = !isSameNote(look.data, now.current);

                    return take(look.data);
                }

                isHeld.current = true;
                setState({ is: 'stale', theirs: look.data });

                return false;
            }

            if (answer.status === 422) {
                setState({ is: 'wrong', errors: answer.errors });

                return false;
            }

            if ([401, 403, 404, 409, 419].includes(answer.status)) {
                isHeld.current = true;
                setState({ is: 'refused', words: answer.message });

                return false;
            }

            return plan();
        };

        const request = send().finally(() => {
            running.current = null;
        });
        running.current = request;

        return request;
    }, [url]);

    useEffect(() => {
        again.current = save;
    }, [save]);

    const change = useCallback(
        (
            field: keyof WorkNoteWords,
            words: string,
            aiDraftId: string | null = null,
        ) => {
            fromDraft.current = aiDraftId ?? fromDraft.current;
            now.current = { ...now.current, [field]: words };
            setInput(now.current);

            // Beside another text the own words can still be mended; they go when the doctor has chosen.
            if (isHeld.current) {
                return;
            }

            isDirty.current = true;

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

    /** After "changed in another window": this text goes over theirs, or theirs comes into the fields. */
    const choose = useCallback(
        (whose: 'mine' | 'theirs', theirs: WorkNotes) => {
            version.current = theirs.version;
            unknown.current = null;
            isHeld.current = false;

            if (whose === 'mine') {
                isDirty.current = true;
                setState({ is: 'waiting' });
                void save();

                return;
            }

            isDirty.current = false;
            now.current = wordsOf(theirs);
            setInput(now.current);
            setSavedAt(theirs.savedAt);
            setState({ is: 'saved' });
        },
        [save],
    );

    // Leaving the field, hiding the window: what is typed goes at once.
    useEffect(() => {
        const onHide = () => {
            if (document.hidden) {
                void again.current();
            }
        };
        document.addEventListener('visibilitychange', onHide);

        return () => {
            document.removeEventListener('visibilitychange', onHide);
            window.clearTimeout(timer.current);
        };
    }, []);

    return { input, savedAt, state, change, save, choose };
}

export type NotesHook = ReturnType<typeof useNotes>;
