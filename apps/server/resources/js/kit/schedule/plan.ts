// The weekly plan as the editor holds it (plan-WP-11 decision 32): pure functions, no component. Every time here is a
// wall-clock time of Dhaka, "HH:MM", and a day ends at "24:00". The server checks all of it again; these checks only
// save the person a round trip.
import { applyDigits, formatDate, formatTime } from '@/kit/i18n/format';
import type { Digits } from '@/kit/i18n/format';
import type { Translate } from '@/kit/i18n/i18n';
import type {
    ClockTime,
    IsoDay,
    IsoTime,
    PlanBlock,
    SpecialityChoice,
    Weekday,
} from '@/types/doctors-pages';

/** A working block in the form: the plan's block without its days. */
export type BlockDraft = Omit<PlanBlock, 'validFrom' | 'validTo'>;

/** The week as it is shown here: Saturday first, Friday last. */
export const WEEK: readonly Weekday[] = [6, 7, 1, 2, 3, 4, 5];

/** The lengths a consult may have: the range of `consult.default_minutes`, in steps of 5. */
export const MINUTE_CHOICES: readonly number[] = Array.from(
    { length: 12 },
    (_, index) => (index + 1) * 5,
);

export const DAY_END: ClockTime = '24:00';

export function toMinutes(clock: ClockTime): number {
    return Number(clock.slice(0, 2)) * 60 + Number(clock.slice(3, 5));
}

/** "9:00 am"; the end of the day is "12:00 am". */
export function clockText(clock: ClockTime, digits: Digits): string {
    const minutes = toMinutes(clock) % (24 * 60);
    const hour = Math.floor(minutes / 60);
    const minute = String(minutes % 60).padStart(2, '0');

    return applyDigits(
        `${hour % 12 === 0 ? 12 : hour % 12}:${minute} ${hour < 12 ? 'am' : 'pm'}`,
        digits,
    );
}

export function weekdayName(t: Translate, weekday: Weekday): string {
    // The calendar's words count from Sunday (0), the plan from Monday (1) to Sunday (7).
    return t(`forms.calendar.weekday_long.${weekday % 7}`);
}

/** The blocks that are in force on this day of the calendar, in the order of the week. */
export function blocksOn(blocks: PlanBlock[], day: IsoDay): BlockDraft[] {
    return sorted(
        blocks
            .filter(
                (block) =>
                    block.validFrom <= day &&
                    (block.validTo === null || block.validTo >= day),
            )
            .map(({ validFrom: _from, validTo: _to, ...draft }) => draft),
    );
}

/** The first day after this one on which other hours are planned to begin, or null. */
export function laterStart(blocks: PlanBlock[], day: IsoDay): IsoDay | null {
    return (
        blocks
            .map((block) => block.validFrom)
            .filter((from) => from > day)
            .sort()[0] ?? null
    );
}

export function sorted(blocks: BlockDraft[]): BlockDraft[] {
    return [...blocks].sort(
        (a, b) =>
            WEEK.indexOf(a.weekday) - WEEK.indexOf(b.weekday) ||
            toMinutes(a.start) - toMinutes(b.start),
    );
}

/** Whether two plans say the same; no speciality means the primary one, which comes first in the list. */
export function samePlan(
    a: BlockDraft[],
    b: BlockDraft[],
    specialities: SpecialityChoice[],
): boolean {
    const text = (blocks: BlockDraft[]) =>
        JSON.stringify(
            sorted(blocks).map((block) => [
                block.weekday,
                block.start,
                block.end,
                block.slotMinutes,
                [...block.modes].sort(),
                block.specialityId ?? specialities[0]?.id ?? null,
            ]),
        );

    return text(a) === text(b);
}

export type BlockProblem = {
    field: 'start' | 'end' | 'modes';
    key: string;
    values?: Record<string, number>;
};

/** What the server would refuse in one block next to the others of the plan, or null. */
export function blockProblem(
    block: BlockDraft,
    others: BlockDraft[],
): BlockProblem | null {
    const [start, end] = [toMinutes(block.start), toMinutes(block.end)];

    if (start % 5 !== 0) {
        return { field: 'start', key: 'schedule.error.five_minutes' };
    }

    if (end % 5 !== 0) {
        return { field: 'end', key: 'schedule.error.five_minutes' };
    }

    if (end <= start) {
        return { field: 'end', key: 'schedule.error.end_before_start' };
    }

    if ((end - start) % block.slotMinutes !== 0) {
        return {
            field: 'end',
            key: 'schedule.error.whole_consults',
            values: { n: block.slotMinutes },
        };
    }

    if (block.modes.length === 0) {
        return { field: 'modes', key: 'schedule.error.no_mode' };
    }

    const isOver = others.some(
        (other) =>
            other.weekday === block.weekday &&
            toMinutes(other.start) < end &&
            toMinutes(other.end) > start,
    );

    return isOver
        ? { field: 'start', key: 'schedule.error.blocks_overlap' }
        : null;
}

/** How many consults fit into a block. */
export function consultsIn(block: BlockDraft): number {
    return Math.floor(
        (toMinutes(block.end) - toMinutes(block.start)) / block.slotMinutes,
    );
}

/** The body of the preview and of the save. */
export function planBody(day: IsoDay, blocks: BlockDraft[]) {
    return {
        effective_from: day,
        blocks: blocks.map((block) => ({
            weekday: block.weekday,
            start: block.start,
            end: block.end,
            slot_minutes: block.slotMinutes,
            modes: block.modes,
            speciality_id: block.specialityId,
        })),
    };
}

/** The day after (or n days after) a day of the calendar. */
export function addDays(day: IsoDay, days: number): IsoDay {
    const date = new Date(`${day}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);

    return date.toISOString().slice(0, 10);
}

/** The next mark of five minutes in Dhaka that is still to come, "2027-01-15 12:05": the start of a day off that begins today. */
export function nextMark(now: Date = new Date()): string {
    const mark = new Date((Math.floor(now.getTime() / 300_000) + 1) * 300_000);

    return new Intl.DateTimeFormat('sv-SE', {
        timeZone: 'Asia/Dhaka',
        dateStyle: 'short',
        timeStyle: 'short',
    }).format(mark);
}

const isMidnight = (moment: IsoTime) => formatTime(moment) === '12:00 am';

/** Two moments as one text: whole days as days, times of one day with the day once, else both in full. */
export function spanText(
    t: Translate,
    digits: Digits,
    startsAt: IsoTime,
    endsAt: IsoTime,
): string {
    const lastMoment = new Date(new Date(endsAt).getTime() - 1);
    const firstDay = formatDate(startsAt, { digits });
    const lastDay = formatDate(lastMoment, { digits });

    if (isMidnight(startsAt) && isMidnight(endsAt)) {
        return firstDay === lastDay
            ? t('schedule.span.day', { day: firstDay })
            : t('schedule.span.days', { from: firstDay, to: lastDay });
    }

    const from = formatTime(startsAt, { digits });
    const to = formatTime(endsAt, { digits });

    return firstDay === lastDay
        ? t('schedule.span.times', { day: firstDay, from, to })
        : t('schedule.span.long', {
              from: `${firstDay} ${from}`,
              to: `${formatDate(endsAt, { digits })} ${to}`,
          });
}
