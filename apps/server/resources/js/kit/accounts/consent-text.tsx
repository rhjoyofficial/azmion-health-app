// A consent text of an Accounts form (plan-WP-08 decisions 13, 14, 21, 26 and 50): the frozen
// published text to read, in a box the keyboard reaches, the draft mark while the legal text is a
// draft, and its own tick. Same look as the sign-up ticks of WP-07; the tick's words can be the
// page's own (the declaration of an adult dependant is a sentence, not "I agree").
import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { DraftMark } from '@/kit/display/draft-mark';
import { Checkbox } from '@/kit/forms/checkbox';
import { useI18n } from '@/kit/i18n/i18n';

/** What the block reads of a text: AccountConsentText and WP-07's ConsentDocument both fit. */
export type ConsentTextLike = {
    key: string;
    version: number;
    /** The language of these words. */
    locale: string;
    required: boolean;
    title: string;
    body: string[];
    isDraft: boolean;
};

export function ConsentTextBlock({
    text,
    label,
    checked,
    onCheckedChange,
    error,
    children,
}: {
    text: ConsentTextLike;
    /** The words of the tick; default "I agree (required)" or "I agree (optional)". */
    label?: string;
    checked: boolean;
    onCheckedChange: (checked: boolean) => void;
    error?: string;
    /** Shown between the title and the text ("What changed"). */
    children?: ReactNode;
}) {
    const { t } = useI18n();
    const titleId = useId();

    return (
        <section
            aria-labelledby={titleId}
            className="flex min-w-0 flex-col gap-3 rounded-md border border-border-default p-4"
        >
            <div className="flex flex-wrap items-center gap-2">
                <h3 id={titleId} className="text-body-strong text-text-primary">
                    {text.title}
                </h3>
                {text.isDraft ? <DraftMark /> : null}
            </div>
            {children}
            <div
                role="region"
                aria-label={t('auth.consent.text_of', { title: text.title })}
                // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- the text box scrolls; the keyboard must reach it to read the text (WCAG 2.1.1)
                tabIndex={0}
                className="flex max-h-48 flex-col gap-2 overflow-y-auto rounded-sm bg-surface-sunken p-3 text-body text-text-secondary"
            >
                {text.body.map((paragraph, index) => (
                    // The paragraphs of one frozen text never change order.
                    // oxlint-disable-next-line react/no-array-index-key
                    <p key={index}>{paragraph}</p>
                ))}
            </div>
            <Checkbox
                id={`consent-${text.key}`}
                label={
                    label ??
                    (text.required
                        ? t('auth.agree_required')
                        : t('auth.agree_optional'))
                }
                required={text.required}
                checked={checked}
                onCheckedChange={(state) => onCheckedChange(state === true)}
                error={error}
            />
        </section>
    );
}

/** `shown`: what else stood beside the tick and belongs to it (besideNames). */
type Ticked = Pick<ConsentTextLike, 'key' | 'version'> & { shown?: string };

const shownAs = ({ version, shown }: Ticked) => `${version} ${shown ?? ''}`;

/**
 * The ticks of the texts of a form. A tick belongs to the version it was put on: when a newer text
 * arrives while the page keeps its state (the server refused the save because the text changed),
 * the tick is off again, so nobody agrees to a text they did not tick.
 */
export function useConsentTicks(texts: Ticked[]) {
    const [ticked, setTicked] = useState<Record<string, string | null>>({});

    return {
        /** By key of the text: ticked in the version shown now. */
        ticks: Object.fromEntries(
            texts.map((text) => [text.key, ticked[text.key] === shownAs(text)]),
        ) as Record<string, boolean>,
        setTick: (text: Ticked, checked: boolean) =>
            setTicked((all) => ({
                ...all,
                [text.key]: checked ? shownAs(text) : null,
            })),
        /** Every tick off (the form starts again). */
        clearTicks: () => setTicked({}),
    };
}

/**
 * The tick payload: { ticks: { key: boolean }, versions: { key: number }, shownLocale }: the versions shown and the
 * language the server says the texts are in, never the toggle of the page. No text, no language.
 */
export function consentTextPayload(
    texts: ConsentTextLike[],
    ticks: Record<string, boolean>,
) {
    return {
        ticks: Object.fromEntries(
            texts.map((text) => [text.key, ticks[text.key] === true]),
        ),
        versions: Object.fromEntries(
            texts.map((text) => [text.key, text.version]),
        ),
        ...(texts[0] === undefined ? {} : { shownLocale: texts[0].locale }),
    };
}
