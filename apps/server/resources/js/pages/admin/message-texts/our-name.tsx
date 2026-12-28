// Our name stands in a message text only as {{brand}}, so that it is right after the name has changed (plan-WP-15 decision 19). Whoever
// types it as letters sees that at once and puts the value in with one press; the server refuses it (TextRules::holdsOneOf, same rule).
import { usePage } from '@inertiajs/react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';
import type { BrandProp } from '@/types/ui-kit';

const VALUE = '{{brand}}';
const LETTER = '[\\p{L}\\p{M}\\p{N}]';

/** The words with the value in the place of each typed name. A Bangla name may carry an ending. */
export function withBrandValue(words: string, names: string[]): string {
    return names
        .map((name) => name.trim())
        .filter((name) => name !== '')
        .sort((a, b) => b.length - a.length)
        .reduce((text, name) => {
            const plain = name.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&');
            const end = /\p{Script=Bengali}$/u.test(name)
                ? ''
                : `(?!${LETTER})`;

            return text.replace(
                new RegExp(`(?<!${LETTER})${plain}${end}`, 'giu'),
                () => VALUE,
            );
        }, words);
}

export function OurNameTyped({
    words,
    field,
    onReplace,
}: {
    words: string;
    /** Which field it is, for whoever hears the button only. */
    field: string;
    onReplace: (words: string) => void;
}) {
    const { t } = useI18n();
    const brand = usePage().props.brand as BrandProp | undefined;
    const right = withBrandValue(words, [
        brand?.name_en ?? '',
        brand?.name_bn ?? '',
    ]);
    const isTyped = right !== words;
    const press = t('message_texts.our_name.replace', { place: VALUE });

    return (
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <p role="status" className="text-small text-text-primary">
                {isTyped ? t('message_texts.our_name.typed') : null}
            </p>
            {isTyped ? (
                <Button
                    variant="secondary"
                    aria-label={`${press}, ${field}`}
                    onClick={() => onReplace(right)}
                >
                    {press}
                </Button>
            ) : null}
        </div>
    );
}
