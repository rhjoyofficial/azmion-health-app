// The proposals of the AI inside the notes and the prescription of the workspace (plan-WP-20). What the doctor takes goes into the fields
// of the page as if they had typed it, and is saved and checked by the same doors.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { AiMark } from '@/kit/ai/ai-mark';
import { Proposals, clock } from '@/kit/ai/proposals';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { newLine } from '@/kit/rx/new-line';
import type { RxInput } from '@/kit/rx/use-rx-draft';
import type { RxShelf } from '@/kit/rx/writing';
import type { WorkAiItem, WorkNoteWords, WorkTalk } from '@/types/work-pages';
import { MOST_TESTS } from './shelf-lines';
import type { AiHook } from './use-ai';
import { NOTE_FIELDS } from './use-notes';

type RxTools = Parameters<RxShelf>[0];

const under = (words: string, more: string) =>
    [words.trimEnd(), more].filter(Boolean).join('\n');

/** Only when the server has the decision do the words go into the page. */
async function taken(
    hook: AiHook,
    item: WorkAiItem,
    words: string,
    put: () => void,
): Promise<void> {
    if (await hook.decide(item, words === item.text ? 'kept' : 'edited')) {
        put();
    }
}

/** Above the fields of the note. It also says why there is nothing, and opens the text of the call. */
export function NoteProposals({
    hook,
    input,
    onChange,
}: {
    hook: AiHook;
    input: WorkNoteWords;
    onChange: (
        field: keyof WorkNoteWords,
        words: string,
        aiDraftId: string | null,
    ) => void;
}) {
    const { t } = useI18n();
    const { ai } = hook;

    if (ai === null) {
        return null;
    }

    if (ai.state !== 'ready') {
        return (
            <div className="flex flex-wrap items-center gap-3">
                <AiMark isPractice={false} />
                <p role="status" className="text-body text-text-primary">
                    {t(`ai.work.state.${ai.state}`)}
                </p>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-3">
            <Proposals
                ai={ai}
                draft={ai.drafts.soap}
                title={t('ai.work.title.soap')}
                isBusy={hook.isBusy}
                actions={{
                    decide: (item, decision) =>
                        void hook.decide(item, decision),
                    again: () => void hook.again('soap'),
                    take: (item) => {
                        const field = NOTE_FIELDS.find(
                            (one) => one === item.section,
                        );

                        return field === undefined
                            ? null
                            : (words) =>
                                  void taken(hook, item, words, () =>
                                      onChange(
                                          field,
                                          under(input[field], words),
                                          ai.drafts.soap.id,
                                      ),
                                  );
                    },
                }}
            />
            {ai.notHeard.length === 0 ? null : (
                <p className="text-body text-text-primary">
                    {t('ai.work.not_heard', {
                        what: ai.notHeard
                            .map((one) => t(`ai.work.heard.${one}`))
                            .join(', '),
                    })}
                </p>
            )}
            <Talk url={ai.urls.transcript} recording={ai.urls.recording} />
            <Problem hook={hook} />
        </div>
    );
}

/** Above the medicines: medicines one by one, tests and advice. There is no way to take them all at once. */
export function RxProposals({
    hook,
    input,
    change,
    onLine,
}: RxTools & { hook: AiHook }) {
    const { t } = useI18n();
    const { ai } = hook;

    if (ai === null || ai.state !== 'ready') {
        return null;
    }

    const { prescription, care_plan: carePlan } = ai.drafts;
    const from = (now: RxInput): string | null =>
        prescription.items.length > 0
            ? prescription.id
            : (now.aiDraftId ?? carePlan.id);

    /** The medicine opens in the editor, so the doctor reads it before it is in the draft. */
    const takeMedicine = (item: WorkAiItem) => {
        const hit = item.medicine?.hit ?? null;

        return hit === null || onLine === null
            ? null
            : () =>
                  void taken(hook, item, item.text, () => {
                      change((now) => ({ ...now, aiDraftId: from(now) }));
                      onLine({
                          ...newLine(`ai-${item.id}`, { medicine: hit }),
                          days: item.medicine?.days ?? null,
                      });
                  });
    };
    const takeTest = (item: WorkAiItem) =>
        input.tests.length >= MOST_TESTS
            ? null
            : (words: string) =>
                  void taken(hook, item, words, () =>
                      change((now) => ({
                          ...now,
                          aiDraftId: from(now),
                          tests: [...now.tests, { name: words, note: null }],
                      })),
                  );
    const takeAdvice = (item: WorkAiItem) => (words: string) =>
        void taken(hook, item, words, () =>
            change((now) => ({
                ...now,
                aiDraftId: from(now),
                adviceBn: under(now.adviceBn, words),
            })),
        );

    return (
        <div className="flex flex-col gap-4">
            {(['prescription', 'care_plan'] as const).map((kind) => (
                <Proposals
                    key={kind}
                    ai={ai}
                    draft={ai.drafts[kind]}
                    title={t(`ai.work.title.${kind}`)}
                    isBusy={hook.isBusy}
                    actions={{
                        decide: (item, decision) =>
                            void hook.decide(item, decision),
                        again: () => void hook.again(kind),
                        take: (item) =>
                            item.section === 'rx_item'
                                ? takeMedicine(item)
                                : item.section === 'test'
                                  ? takeTest(item)
                                  : item.section === 'advice' ||
                                      item.section === 'follow_up'
                                    ? takeAdvice(item)
                                    : null,
                    }}
                />
            ))}
            <Problem hook={hook} />
        </div>
    );
}

function Problem({ hook }: { hook: AiHook }) {
    const { t } = useI18n();

    return hook.problem === null ? null : (
        <Alert
            tone="danger"
            announce
            title={hook.problem || t('ai.work.no_answer')}
        />
    );
}

/** The text of the call. Every page of it is written into the access log, so it is asked for when it is opened and not before. */
function Talk({ url, recording }: { url: string; recording: string }) {
    const { t } = useI18n();
    const [isOpen, setOpen] = useState(false);
    const [talk, setTalk] = useState<WorkTalk | null>(null);
    const [isBusy, setBusy] = useState(false);
    const [hasFailed, setFailed] = useState(false);

    const ask = async (cursor: string | null) => {
        setBusy(true);
        const got = await requestJson<WorkTalk>(
            cursor === null
                ? url
                : `${url}?cursor=${encodeURIComponent(cursor)}`,
            { method: 'GET' },
        );
        setBusy(false);
        setFailed(!got.ok);

        if (got.ok) {
            setTalk((before) => ({
                ...got.data,
                data: [
                    ...(cursor === null ? [] : (before?.data ?? [])),
                    ...got.data.data,
                ],
            }));
        }
    };

    return (
        <>
            <Button
                variant="ghost"
                className="self-start"
                onClick={() => {
                    setOpen(true);
                    setTalk(null);
                    void ask(null);
                }}
            >
                {t('ai.work.talk.open')}
            </Button>
            <Sheet
                open={isOpen}
                onOpenChange={(next) => {
                    setOpen(next);

                    if (!next) {
                        setTalk(null);
                    }
                }}
                title={t('ai.work.talk.title')}
                className="md:w-[min(48rem,90vw)]"
            >
                <div className="flex flex-col gap-4 px-4">
                    {talk === null ? (
                        hasFailed ? (
                            <StateBlock
                                kind="error"
                                title={t('ai.work.talk.failed')}
                                onRetry={() => void ask(null)}
                                retrying={isBusy}
                            />
                        ) : (
                            <StateBlock
                                kind="loading"
                                title={t('ai.work.talk.loading')}
                            />
                        )
                    ) : talk.data.length === 0 ? (
                        <p className="text-body text-text-primary">
                            {t('ai.work.talk.empty')}
                        </p>
                    ) : (
                        <>
                            <AiMark isPractice={talk.practice} />
                            <a
                                href={recording}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                            >
                                {t('ai.work.talk.recording')}
                            </a>
                            <ol className="flex flex-col gap-3">
                                {talk.data.map((line) => (
                                    <li
                                        key={line.id}
                                        className="text-body wrap-anywhere text-text-primary"
                                    >
                                        <strong>
                                            {t(
                                                `ai.work.speaker.${line.speaker}`,
                                            )}
                                        </strong>{' '}
                                        <span className="text-text-secondary">
                                            {clock(line.atMs)}
                                        </span>{' '}
                                        {line.text}
                                    </li>
                                ))}
                            </ol>
                            {hasFailed ? (
                                <Alert
                                    tone="danger"
                                    announce
                                    title={t('ai.work.talk.failed')}
                                />
                            ) : null}
                            {talk.nextCursor === null ? null : (
                                <Button
                                    variant="secondary"
                                    className="self-start"
                                    disabled={isBusy}
                                    onClick={() => void ask(talk.nextCursor)}
                                >
                                    {t('ai.work.talk.more')}
                                </Button>
                            )}
                        </>
                    )}
                </div>
            </Sheet>
        </>
    );
}
