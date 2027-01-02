// Shared-prop hooks of the kit: preferences, formatters bound to them, low data, online state.
import { usePage } from '@inertiajs/react';
import { useMemo, useSyncExternalStore } from 'react';
import type { UiPrefs } from '@/types/ui-kit';
import {
    formatDate,
    formatDateTime,
    formatMoment,
    formatMoney,
    formatNumber,
    formatPercent,
    formatShare,
    formatTime,
} from './format';

const fallbackPrefs: UiPrefs = {
    locale: 'en',
    locales: ['bn', 'en'],
    digits: 'latin',
    number_grouping: 'lakh',
    large_text: false,
    low_data: false,
    theme: 'light',
};

/** The `prefs` shared prop (server-decided language, digits, grouping, large text, low data, theme). */
export function usePrefs(): UiPrefs {
    const { props } = usePage();

    // `?? fallback`: component tests may render without the shared props.
    return props.prefs ?? fallbackPrefs;
}

/** FR-WEB-06: the low-data preference (smaller list pages, no decorative images). */
export function useLowData(): boolean {
    return usePrefs().low_data;
}

/** Formatters bound to the user's digits and grouping. */
export function useFormat() {
    const { digits, number_grouping: grouping } = usePrefs();

    return useMemo(() => {
        const options = { digits, grouping };

        return {
            number: (value: number | bigint | string) =>
                formatNumber(value, options),
            money: (taka: number | bigint | string) =>
                formatMoney(taka, options),
            /** Basis points as a percent, two decimals, in the same digits as money. */
            percent: (bp: number) => formatPercent(bp, options),
            /** A share of a price inside a sentence: decimals only when there are some. */
            share: (bp: number) => formatShare(bp, options),
            date: (moment: string | Date) => formatDate(moment, options),
            time: (moment: string | Date) => formatTime(moment, options),
            /** A time of today; on another day with its day. */
            moment: (moment: string | Date) => formatMoment(moment, options),
            dateTime: (moment: string | Date) =>
                formatDateTime(moment, options),
        };
    }, [digits, grouping]);
}

function subscribeOnline(callback: () => void): () => void {
    window.addEventListener('online', callback);
    window.addEventListener('offline', callback);

    return () => {
        window.removeEventListener('online', callback);
        window.removeEventListener('offline', callback);
    };
}

/** navigator.onLine, updated by the online and offline events (the offline banner and state block). */
export function useOnline(): boolean {
    return useSyncExternalStore(
        subscribeOnline,
        () => navigator.onLine,
        () => true,
    );
}
