// The words every page about fees shares (plan-WP-11 group C): the name of something in the language
// of the page, a kind of consult and the way it is held.
import { useI18n } from '@/kit/i18n/i18n';
import type { Bilingual, ConsultMode, FeeKind } from '@/types/doctors-pages';

export const FEE_KINDS: readonly FeeKind[] = [
    'scheduled',
    'instant',
    'follow_up',
    'report_followup',
];

export const FEE_MODES: readonly ConsultMode[] = ['video', 'audio'];

/** The bounds of a fee and the days it may start on, as the server sent them. */
export type FeeBounds = { minTaka: number; maxTaka: number };
export type StartDays = { first: string; last: string };

export function useFeeWords() {
    const { t, locale } = useI18n();

    return {
        nameOf: (name: Bilingual) => (locale === 'bn' ? name.bn : name.en),
        kindOf: (kind: FeeKind) => t(`fees.kind.${kind}`),
        modeOf: (mode: ConsultMode) => t(`fees.mode.${mode}`),
    };
}
