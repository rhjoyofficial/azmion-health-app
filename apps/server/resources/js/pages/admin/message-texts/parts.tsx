// The small pieces of the page of one message text: how it looks, how many SMS it is, who wrote it.
import { MessageSquare } from 'lucide-react';
import { Badge } from '@/kit/display/badge';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { MessageLanguage, MessageTextWords } from './types';

/** The words as a person gets them, with example values, and their number of SMS. */
export function Preview({
    words,
    language,
}: {
    words: MessageTextWords;
    language: MessageLanguage;
}) {
    const { t } = useI18n();

    return (
        <figure className="flex min-w-0 flex-col gap-2">
            <blockquote
                lang={language}
                className="flex flex-col gap-1 rounded-md border border-border-default bg-surface-sunken p-3 text-body break-words whitespace-pre-wrap text-text-primary"
            >
                {words.preview.title === null ? null : (
                    <strong className="text-body-strong">
                        {words.preview.title}
                    </strong>
                )}
                <span>{words.preview.body}</span>
            </blockquote>
            <figcaption className="flex flex-wrap items-center gap-2 text-caption-regular text-text-secondary">
                {t('message_texts.preview.example')}
                <SmsParts parts={words.parts} />
            </figcaption>
        </figure>
    );
}

export function SmsParts({ parts }: { parts: number | null }) {
    const { t } = useI18n();

    return parts === null ? null : (
        <Badge tone={parts > 1 ? 'warning' : 'neutral'} icon={MessageSquare}>
            {t('message_texts.parts', { count: parts })}
        </Badge>
    );
}

export function WrittenBy({ words }: { words: MessageTextWords }) {
    const { t } = useI18n();
    const format = useFormat();
    const who =
        words.by === null
            ? t('message_texts.by.ours')
            : words.by === ''
              ? t('message_texts.by.unknown')
              : words.by;

    return (
        <p className="text-caption-regular text-text-secondary">
            {t('message_texts.version_by', {
                n: words.number,
                who,
                when: format.dateTime(words.at),
            })}
        </p>
    );
}
