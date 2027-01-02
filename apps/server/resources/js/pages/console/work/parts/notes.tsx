// The notes of the doctor beside a consult (plan-WP-19 decision 9). They are for doctors: the patient does not see them on the site.
import { useEffect, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { useUnsaved } from '@/kit/booking/leave-guard';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useOnce } from '@/kit/rx/use-once';
import type {
    WorkNotes,
    WorkNoteVersion,
    WorkNoteWords,
} from '@/types/work-pages';
import { NoteProposals } from './ai-part';
import { NoteShelf } from './shelf';
import type { ShelfUrls } from './shelf';
import type { AiHook } from './use-ai';
import { NOTE_FIELDS, isSameNote, useNotes, wordsOf } from './use-notes';
import type { NotesHook } from './use-notes';

const MOST = 20_000;

export function NotesPart({
    notes,
    urls,
    reasonMinChars,
    ai,
    onSaver,
    onChanged,
}: {
    notes: WorkNotes;
    ai: AiHook;
    urls: { notes: string; correct: string } & ShelfUrls;
    reasonMinChars: number;
    /** Gives the page the way to save now: before the consult is closed. */
    onSaver: (save: () => Promise<boolean>) => void;
    /** A correction was written: the page asks for the notes again. */
    onChanged: () => void;
}) {
    const { t } = useI18n();
    // Closed by somebody else while words stand here that nobody has: they stay, to be copied.
    const [holdsWords, setHoldsWords] = useState(false);

    return (
        <AdminCard
            title={t('work_page.notes.title')}
            description={t('work_page.notes.who')}
        >
            {notes.mayWrite || holdsWords ? (
                <Writing
                    notes={notes}
                    urls={urls}
                    ai={ai}
                    onSaver={onSaver}
                    onHolds={setHoldsWords}
                />
            ) : (
                <Closed
                    key={notes.version}
                    notes={notes}
                    url={urls.correct}
                    reasonMinChars={reasonMinChars}
                    onChanged={onChanged}
                />
            )}
        </AdminCard>
    );
}

function Writing({
    notes,
    urls,
    ai,
    onSaver,
    onHolds,
}: {
    notes: WorkNotes;
    ai: AiHook;
    urls: { notes: string } & ShelfUrls;
    onSaver: (save: () => Promise<boolean>) => void;
    onHolds: (holds: boolean) => void;
}) {
    const hook = useNotes(notes, urls.notes);
    const { input, state, change, save } = hook;

    useUnsaved('words', state.is !== 'saved');
    useEffect(() => onSaver(save), [onSaver, save]);
    useEffect(() => onHolds(state.is !== 'saved'), [onHolds, state.is]);

    return (
        <>
            <NoteProposals hook={ai} input={input} onChange={change} />
            <NoteShelf input={input} onChange={change} urls={urls} />
            <SaveLine hook={hook} />
            <Fields
                input={input}
                errors={state.is === 'wrong' ? state.errors : {}}
                onChange={change}
                onLeave={() => void save()}
            />
        </>
    );
}

function Fields({
    input,
    errors,
    onChange,
    onLeave,
}: {
    input: WorkNoteWords;
    errors: Record<string, string>;
    onChange: (field: keyof WorkNoteWords, words: string) => void;
    onLeave?: () => void;
}) {
    const { t } = useI18n();

    return NOTE_FIELDS.map((field) => (
        <FormField
            key={field}
            label={t(`work_page.notes.${field}`)}
            error={errors[field]}
            optional
        >
            {(control) => (
                <Textarea
                    {...control}
                    rows={3}
                    maxLength={MOST}
                    value={input[field]}
                    onChange={(event) => onChange(field, event.target.value)}
                    onBlur={onLeave}
                />
            )}
        </FormField>
    ));
}

function SaveLine({
    hook: { input, savedAt, state, save, choose },
}: {
    hook: NotesHook;
}) {
    const { t } = useI18n();
    const format = useFormat();

    if (state.is === 'saved' || state.is === 'waiting') {
        return (
            <p role="status" className="text-label text-text-secondary">
                {state.is === 'waiting'
                    ? t('work_page.notes.saving')
                    : savedAt === null
                      ? t('work_page.notes.nothing')
                      : t('work_page.notes.saved', {
                            time: format.moment(savedAt),
                        })}
            </p>
        );
    }

    if (state.is === 'unsaved') {
        return (
            <Alert
                tone="warning"
                announce
                title={t('work_page.notes.unsaved', {
                    time: format.moment(state.since),
                })}
            >
                <div className="flex flex-col items-start gap-3">
                    <p>{t('work_page.notes.unsaved_hint')}</p>
                    <Button variant="secondary" onClick={() => void save()}>
                        {t('work_page.notes.try')}
                    </Button>
                </div>
            </Alert>
        );
    }

    if (state.is === 'stale') {
        const { theirs } = state;

        return (
            <Alert tone="danger" announce title={t('work_page.notes.stale')}>
                <div className="flex flex-col gap-4">
                    <p>{t('work_page.notes.stale_hint')}</p>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="flex min-w-0 flex-col items-start gap-2">
                            <h3 className="text-body-strong">
                                {t('work_page.notes.mine')}
                            </h3>
                            <NoteWords note={input} />
                            <Button
                                variant="secondary"
                                onClick={() => choose('mine', theirs)}
                                disabled={!theirs.mayWrite}
                            >
                                {t('work_page.notes.take_mine')}
                            </Button>
                        </div>
                        <div className="flex min-w-0 flex-col items-start gap-2">
                            <h3 className="text-body-strong">
                                {t('work_page.notes.theirs')}
                            </h3>
                            <NoteWords note={theirs} />
                            <Button
                                variant="secondary"
                                onClick={() => choose('theirs', theirs)}
                            >
                                {t('work_page.notes.take_theirs')}
                            </Button>
                        </div>
                    </div>
                </div>
            </Alert>
        );
    }

    return (
        <Alert
            tone="danger"
            announce
            title={
                state.is === 'wrong'
                    ? t('work_page.notes.wrong')
                    : (state.words ?? t('work_page.notes.refused'))
            }
        >
            {state.is === 'wrong' ? null : t('work_page.notes.copy')}
        </Alert>
    );
}

/** The four fields as text that can be read and copied; an empty one is not named. */
export function NoteWords({ note }: { note: WorkNoteWords }) {
    const { t } = useI18n();
    const written = NOTE_FIELDS.filter((field) => note[field].trim() !== '');

    if (written.length === 0) {
        return (
            <p className="text-body text-text-secondary">
                {t('work_page.notes.empty')}
            </p>
        );
    }

    return (
        <dl className="flex w-full min-w-0 flex-col gap-3">
            {written.map((field) => (
                <div key={field}>
                    <dt className="text-label text-text-secondary">
                        {t(`work_page.notes.${field}`)}
                    </dt>
                    <dd className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                        {note[field]}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

function Closed({
    notes,
    url,
    reasonMinChars,
    onChanged,
}: {
    notes: WorkNotes;
    url: string;
    reasonMinChars: number;
    onChanged: () => void;
}) {
    const { t } = useI18n();
    const [isWriting, setWriting] = useState(false);

    return (
        <>
            {notes.versionNo === null ? (
                <p className="text-body text-text-secondary">
                    {t('work_page.notes.none')}
                </p>
            ) : (
                <Version note={notes} />
            )}
            {isWriting ? (
                <Correction
                    notes={notes}
                    url={url}
                    reasonMinChars={reasonMinChars}
                    onCancel={() => setWriting(false)}
                    onDone={() => {
                        setWriting(false);
                        onChanged();
                    }}
                />
            ) : notes.mayCorrect ? (
                <Button
                    variant="secondary"
                    className="self-start"
                    onClick={() => setWriting(true)}
                >
                    {t(
                        notes.versionNo === null
                            ? 'work_page.notes.add_late'
                            : 'work_page.notes.correct',
                    )}
                </Button>
            ) : null}
            {notes.older.length === 0 ? null : (
                <details className="min-w-0">
                    <summary className="min-h-touch cursor-pointer py-2 text-label text-text-link">
                        {t('work_page.notes.older')}
                    </summary>
                    <ul className="flex flex-col gap-5 pt-2">
                        {notes.older.map((one) => (
                            <li key={one.versionNo}>
                                <Version note={one} />
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </>
    );
}

function Version({ note }: { note: WorkNoteVersion }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <div className="flex min-w-0 flex-col gap-3">
            <p className="text-label text-text-secondary">
                {note.signedAt === null
                    ? t('work_page.notes.not_signed')
                    : t('work_page.notes.signed', {
                          n: note.versionNo ?? 1,
                          time: format.dateTime(note.signedAt),
                      })}
            </p>
            {note.reason === null ? null : (
                <p className="text-body wrap-anywhere text-text-primary">
                    {t('work_page.notes.because', { reason: note.reason })}
                </p>
            )}
            <NoteWords note={note} />
        </div>
    );
}

function Correction({
    notes,
    url,
    reasonMinChars,
    onCancel,
    onDone,
}: {
    notes: WorkNotes;
    url: string;
    reasonMinChars: number;
    onCancel: () => void;
    onDone: () => void;
}) {
    const { t } = useI18n();
    const [input, setInput] = useState(() => wordsOf(notes));
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failure, setFailure] = useState<string | null>(null);
    const { run, busy } = useOnce();
    const isChanged = !isSameNote(input, notes) || reason.trim() !== '';

    useUnsaved('words', isChanged);

    const send = async () => {
        setErrors({});
        setFailure(null);
        const result = await run<WorkNotes>(url, {
            version: notes.version,
            ...input,
            reason: reason.trim(),
        });

        if (result?.is === 'done') {
            onDone();
        } else if (result?.is === 'unknown') {
            setFailure(t('work_page.notes.unknown'));
        } else if (result?.is === 'refused') {
            setErrors(result.failure.errors);
            setFailure(
                result.failure.code === 'stale_write'
                    ? t('work_page.notes.corrected_elsewhere')
                    : Object.keys(result.failure.errors).length > 0
                      ? t('work_page.notes.wrong')
                      : (result.failure.message ??
                        t('work_page.notes.refused')),
            );
        }
    };

    return (
        <div className="flex flex-col gap-4 border-t border-border-default pt-4">
            <p className="text-body text-text-primary">
                {t('work_page.notes.correct_hint')}
            </p>
            <Fields
                input={input}
                errors={errors}
                onChange={(field, words) =>
                    setInput((now) => ({ ...now, [field]: words }))
                }
            />
            <FormField
                label={t('work_page.notes.reason')}
                hint={t('work_page.notes.reason_hint', { n: reasonMinChars })}
                error={errors.reason}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={2}
                        maxLength={500}
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                )}
            </FormField>
            {failure === null ? null : (
                <Alert tone="danger" announce title={failure} />
            )}
            <div className="flex flex-wrap gap-3">
                <Button
                    loading={busy}
                    disabled={reason.trim().length < reasonMinChars}
                    onClick={() => void send()}
                >
                    {t('work_page.notes.sign_correction')}
                </Button>
                <Button variant="ghost" onClick={onCancel}>
                    {t('work_page.notes.cancel')}
                </Button>
            </div>
        </div>
    );
}
