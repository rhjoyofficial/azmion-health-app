// One row of the consent history (FR-ACC-15, PA-96, plan-WP-08 decision 28) and the reader of its
// text. The row says which text and version, in which language, the purposes one by one, given or
// withdrawn or not given in words (colour is never the only signal), how, by whom and when in Dhaka time.
// "Read the text" opens the frozen published text, which the server keeps and sends as JSON
// (`{ title, body }`); nothing of it is stored in the browser.
import { Check, FileText, Minus, Undo2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Badge } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { Dialog } from '@/kit/feedback/dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import type { ConsentHistoryRow } from '@/types/accounts-pages';

/** The texts this build knows by name; the key of a later module's text is shown as it is. */
const knownDocuments = [
    'signup_required',
    'signup_optional',
    'family_membership',
    'caregiver_link',
    'dependant_permission',
];

// Each language in its own words, whatever the page language.
const languageWord = { bn: 'বাংলা', en: 'English' } as const;

const answers = {
    given: {
        tone: 'success',
        icon: Check,
        word: 'accounts.consent.given',
    },
    withdrawn: {
        tone: 'warning',
        icon: Undo2,
        word: 'accounts.consent.withdrawn',
    },
    not_given: {
        tone: 'neutral',
        icon: Minus,
        word: 'accounts.consent.not_given',
    },
} as const;

/** The answer on a text in words: given, withdrawn after it was given, or never given. */
export function ConsentAnswerBadge({
    answer,
}: {
    answer: ConsentHistoryRow['action'];
}) {
    const { t } = useI18n();
    const { tone, icon, word } = answers[answer];

    return (
        <Badge tone={tone} icon={icon}>
            {t(word)}
        </Badge>
    );
}

export function ConsentRow({
    row,
    onRead,
}: {
    row: ConsentHistoryRow;
    /** "Read the text": the page opens ConsentTextDialog with `row.textUrl`. */
    onRead: (row: ConsentHistoryRow) => void;
}) {
    const { t } = useI18n();
    const giver =
        row.givenBy.kind === 'guardian'
            ? t('accounts.consent.by_guardian', { name: row.givenBy.name })
            : row.givenBy.kind === 'caregiver'
              ? t('accounts.consent.by_caregiver', { name: row.givenBy.name })
              : row.givenBy.name;

    return (
        <div className="flex min-w-0 flex-col gap-3">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <h3 className="min-w-0 text-body-strong break-words text-text-primary">
                    {knownDocuments.includes(row.documentKey)
                        ? t(`accounts.consent.document.${row.documentKey}`)
                        : row.documentKey}
                </h3>
                <ConsentAnswerBadge answer={row.action} />
            </div>
            <p className="flex flex-wrap gap-x-3 gap-y-1 text-small text-text-secondary">
                <span>{t('accounts.consent.version', { n: row.version })}</span>
                <span lang={row.locale}>{languageWord[row.locale]}</span>
                <span>{t(`accounts.consent.context.${row.context}`)}</span>
            </p>
            {row.purpose ? (
                <p className="text-body-strong text-text-primary">
                    {t('accounts.consent.only', {
                        purpose: t(`accounts.consent.purpose.${row.purpose}`),
                    })}
                </p>
            ) : null}
            <ul
                aria-label={t('accounts.consent.covers')}
                className="flex flex-wrap gap-1.5"
            >
                {row.purposes.map((purpose) => (
                    <li key={purpose}>
                        <Badge tone="neutral">
                            {t(`accounts.consent.purpose.${purpose}`)}
                        </Badge>
                    </li>
                ))}
            </ul>
            <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-body">
                {row.action === 'not_given' ? null : (
                    <>
                        <dt className="text-text-secondary">
                            {t('accounts.consent.how')}
                        </dt>
                        <dd className="min-w-0 break-words text-text-primary">
                            {t(`accounts.consent.method.${row.method}`)}
                        </dd>
                        <dt className="text-text-secondary">
                            {t('accounts.consent.who')}
                        </dt>
                        <dd className="min-w-0 break-words text-text-primary">
                            {giver}
                        </dd>
                    </>
                )}
                <dt className="text-text-secondary">
                    {t('accounts.consent.when')}
                </dt>
                <dd className="text-text-primary">
                    <DateText value={row.recordedAt} mode="datetime" />
                </dd>
            </dl>
            <Button
                variant="secondary"
                icon={FileText}
                className="self-start"
                onClick={() => onRead(row)}
            >
                {t('accounts.consent.read')}
            </Button>
        </div>
    );
}

type ConsentText = { title: string; body: string[] };

function isConsentText(data: unknown): data is ConsentText {
    const text = data as Partial<ConsentText> | null;

    return (
        typeof text?.title === 'string' &&
        Array.isArray(text.body) &&
        text.body.every((line) => typeof line === 'string')
    );
}

/**
 * The reader of one consent text: open while `url` is set. It asks the URL of the row for the
 * text, shows the title and the paragraphs, and says so when the text cannot be loaded.
 */
export function ConsentTextDialog({
    url,
    onClose,
}: {
    /** `ConsentHistoryRow.textUrl` of the row being read; null = closed. */
    url: string | null;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [tries, setTries] = useState(0);
    // The answer of one ask (`key`); an answer for another URL or an older try is ignored.
    const [answer, setAnswer] = useState<{
        key: string;
        text: ConsentText | null;
    } | null>(null);
    const key = url === null ? null : `${url}#${tries}`;

    useEffect(() => {
        if (url === null || key === null) {
            return;
        }

        const controller = new AbortController();

        void requestJson<unknown>(url, {
            method: 'GET',
            signal: controller.signal,
        }).then((result) => {
            if (controller.signal.aborted) {
                return;
            }

            setAnswer({
                key,
                text:
                    result.ok && isConsentText(result.data)
                        ? result.data
                        : null,
            });
        });

        return () => controller.abort();
    }, [url, key]);

    if (url === null) {
        return null;
    }

    const current = answer?.key === key ? answer : null;

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            icon={FileText}
            title={current?.text?.title ?? t('accounts.consent.text_title')}
            closeLabel={t('common.actions.close')}
        >
            {current === null ? (
                <StateBlock kind="loading" skeleton="text" rows={4} />
            ) : current.text === null ? (
                <StateBlock
                    kind="error"
                    message={t('accounts.consent.text_failed')}
                    onRetry={() => setTries((count) => count + 1)}
                />
            ) : (
                <div className="flex flex-col gap-3 text-left text-body text-text-primary">
                    {current.text.body.map((paragraph, index) => (
                        // The paragraphs of one frozen text never change order.
                        // oxlint-disable-next-line react/no-array-index-key
                        <p key={index}>{paragraph}</p>
                    ))}
                </div>
            )}
        </Dialog>
    );
}
