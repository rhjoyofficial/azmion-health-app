// The lines beside a call (plan-WP-16 decision 19). They are kept by our server, so a break of the call loses none. A page of them is
// asked for with the last line it has; an own line stands at the end until it comes back in its place.
import { Send } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { CallMessage, CallMessages } from '@/types/calls-pages';
import { POLL, useAskAgain } from './beside';

/** So near to the end somebody reads the newest line, and the next one is scrolled to. */
const NEAR_END_PX = 80;

type Reading = {
    lines: CallMessage[];
    isOpen: boolean;
    takenOver: CallMessages['takenOver'];
    /** `null`: nothing was asked yet. */
    isFailed: boolean | null;
};

const NOTHING: Reading = {
    lines: [],
    isOpen: false,
    takenOver: null,
    isFailed: null,
};

export function CallChat({ url, news }: { url: string; news: number }) {
    const { t } = useI18n();
    const [reading, setReading] = useState(NOTHING);
    const [sent, setSent] = useState<CallMessage[]>([]);
    const last = useRef<string | null>(null);
    const list = useRef<HTMLDivElement>(null);
    const isNearEnd = useRef(true);

    const ask = useCallback(async () => {
        let hasMore = true;

        while (hasMore) {
            const answer = await requestJson<CallMessages>(
                last.current === null ? url : `${url}?after=${last.current}`,
                { method: 'GET', headers: POLL },
            );

            if (!answer.ok) {
                setReading((old) => ({ ...old, isFailed: true }));

                return;
            }
            const { messages, isOpen, takenOver } = answer.data;
            last.current = messages.at(-1)?.id ?? last.current;
            hasMore = answer.data.hasMore && messages.length > 0;
            setReading((old) => ({
                lines: [...old.lines, ...messages],
                isOpen,
                takenOver,
                isFailed: false,
            }));
        }
    }, [url]);
    const askNow = useAskAgain(ask, news);

    const known = new Set(reading.lines.map(({ id }) => id));
    const lines = [
        ...reading.lines,
        ...sent.filter(({ id }) => !known.has(id)),
    ];

    const { takenOver } = reading;
    // Both moments are written the same way, so they compare as they are.
    const before =
        takenOver === null
            ? lines
            : lines.filter(({ sentAt }) => sentAt <= takenOver.at);

    useEffect(() => {
        if (isNearEnd.current && list.current !== null) {
            list.current.scrollTop = list.current.scrollHeight;
        }
    }, [lines.length]);

    const isLoaded = reading.isFailed !== null;

    return (
        <section
            aria-label={t('call.chat.title')}
            className="flex min-w-0 flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4"
        >
            <h2 className="text-h3 text-text-primary">
                {t('call.chat.title')}
            </h2>
            {reading.isFailed === true ? (
                <Alert tone="warning" title={t('call.chat.not_loaded')} />
            ) : null}
            <div
                ref={list}
                role="log"
                aria-label={t('call.chat.lines')}
                // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- the lines scroll; the keyboard must reach them to read on (WCAG 2.1.1)
                tabIndex={0}
                onScroll={({ currentTarget: box }) => {
                    isNearEnd.current =
                        box.scrollHeight - box.scrollTop - box.clientHeight <
                        NEAR_END_PX;
                }}
                className="max-h-80 min-w-0 overflow-y-auto rounded-md"
            >
                {lines.length === 0 && takenOver === null ? (
                    isLoaded && reading.isFailed === false ? (
                        <p className="text-body text-text-secondary">
                            {t('call.chat.empty')}
                        </p>
                    ) : null
                ) : (
                    <ul className="flex min-w-0 flex-col gap-2">
                        {before.map((line) => (
                            <Line key={line.id} line={line} />
                        ))}
                        {takenOver === null ? null : (
                            <li className="self-center text-center text-caption-regular text-text-secondary">
                                {t('call.chat.taken_over', {
                                    name: takenOver.name,
                                })}
                            </li>
                        )}
                        {lines.slice(before.length).map((line) => (
                            <Line key={line.id} line={line} />
                        ))}
                    </ul>
                )}
            </div>
            {reading.isOpen ? (
                <Write
                    url={url}
                    onSent={(line) => {
                        isNearEnd.current = true;
                        setSent((old) => [...old, line]);
                        void askNow();
                    }}
                />
            ) : isLoaded ? (
                <p className="text-body text-text-secondary">
                    {t('call.chat.closed')}
                </p>
            ) : null}
        </section>
    );
}

function Line({ line }: { line: CallMessage }) {
    const { t } = useI18n();

    return (
        <li
            className={cn(
                'flex max-w-[85%] min-w-0 flex-col gap-1 rounded-md px-3 py-2',
                line.isMe
                    ? 'self-end bg-surface-primary-subtle'
                    : 'self-start bg-surface-sunken',
            )}
        >
            <span className="flex flex-wrap items-baseline gap-x-2 text-caption-regular text-text-secondary">
                <span className="min-w-0 break-words">
                    {line.isMe
                        ? t('call.you')
                        : (line.name ?? t('call.chat.somebody'))}
                </span>
                <DateText value={line.sentAt} mode="moment" />
            </span>
            <span className="text-body break-words whitespace-pre-wrap text-text-primary">
                {line.body}
            </span>
        </li>
    );
}

function Write({
    url,
    onSent,
}: {
    url: string;
    onSent: (line: CallMessage) => void;
}) {
    const { t } = useI18n();
    const [draft, setDraft] = useState('');
    const [problem, setProblem] = useState<string | null>(null);
    const [isBusy, setIsBusy] = useState(false);

    const send = async (event: FormEvent) => {
        event.preventDefault();

        if (draft.trim() === '' || isBusy) {
            return;
        }
        setIsBusy(true);
        setProblem(null);
        const answer = await requestJson<CallMessage>(url, {
            body: { body: draft },
        });
        setIsBusy(false);

        if (!answer.ok) {
            setProblem(
                answer.errors.body ?? answer.message ?? t('call.chat.not_sent'),
            );

            return;
        }
        // Only what went: somebody may have typed on meanwhile.
        setDraft((now) => (now === draft ? '' : now));
        onSent(answer.data);
    };

    return (
        <form
            onSubmit={(event) => void send(event)}
            className="flex min-w-0 flex-col gap-2"
        >
            <FormField
                label={t('call.chat.field')}
                error={problem ?? undefined}
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={2}
                        value={draft}
                        className="min-h-14"
                        onChange={({ target }) => setDraft(target.value)}
                    />
                )}
            </FormField>
            <Button
                type="submit"
                className="self-end"
                loading={isBusy}
                icon={Send}
            >
                {t('call.chat.send')}
            </Button>
        </form>
    );
}
