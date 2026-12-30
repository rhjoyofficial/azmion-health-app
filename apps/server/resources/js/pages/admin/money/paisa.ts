// The bank counts in paisa, the books in whole taka: here a sum of the bank with both decimals.
import { useFormat } from '@/kit/i18n/hooks';

export function usePaisa(): (paisa: number) => string {
    const format = useFormat();

    return (paisa) => {
        const size = Math.abs(paisa);
        const rest = size % 100;

        return `${paisa < 0 ? '-' : ''}${format.number((size - rest) / 100)}${format.percent(rest).slice(1)}৳`;
    };
}
