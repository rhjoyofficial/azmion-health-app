// The times a person can choose for a call: every half hour inside what the server gives. The last one begins half an hour before we close.
const HALF_HOUR = 30 * 60_000;

export type CallDay = { key: string; times: string[] };

/** Days without a time left are not there. A time is ISO 8601 in UTC, as the server wants it back. */
export function callDays(ranges: { from: string; to: string }[]): CallDay[] {
    return ranges.flatMap(({ from, to }) => {
        const times: string[] = [];
        const end = Date.parse(to) - HALF_HOUR;

        for (
            let at = Math.ceil(Date.parse(from) / HALF_HOUR) * HALF_HOUR;
            at <= end;
            at += HALF_HOUR
        ) {
            times.push(new Date(at).toISOString());
        }

        return times.length === 0 ? [] : [{ key: from, times }];
    });
}
