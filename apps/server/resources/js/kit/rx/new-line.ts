// A new line of a prescription, and the fields that belong to each way of taking a medicine (plan-WP-17 decision 5). The server decides
// whether a line is right (DoseFields); what stands here only spares the doctor a way to the server for a field that is empty.
import { applyDigits } from '@/kit/i18n/format';
import type {
    RxContent,
    RxKind,
    RxLine,
    RxMedicineHit,
    RxRoute,
    RxUnit,
} from '@/types/prescriptions-pages';

export const ROUTES: RxRoute[] = [
    'oral',
    'topical',
    'inhaled',
    'injection',
    'eye',
    'ear',
    'nasal',
    'rectal',
    'other',
];

/** A medicine is taken at the times of the day; the other kinds have one amount. */
export const hasMarks = (kind: RxKind) =>
    ['marks', 'every_days', 'weekly', 'monthly'].includes(kind);

/** Weeks for a weekly medicine, months for a monthly one: 28 days of it would be read as 28 times. */
export const daysPerStep = (kind: RxKind): 1 | 7 | 30 =>
    kind === 'weekly' ? 7 : kind === 'monthly' ? 30 : 1;

/** What the form of the list says plainly. For every other form, and for a typed medicine, nothing is guessed: the doctor chooses. */
const OF_FORM: [RegExp, RxUnit, RxRoute][] = [
    [/^tablet$/i, 'tablet', 'oral'],
    [/^capsule$/i, 'capsule', 'oral'],
    [/^syrup$/i, 'ml', 'oral'],
    [/^inhaler$/i, 'puff', 'inhaled'],
    [/^eye drops?$/i, 'drop', 'eye'],
    [/^ear drops?$/i, 'drop', 'ear'],
];

export function newLine(
    key: string,
    of:
        | { medicine: RxMedicineHit }
        | { name: string; strength: string; contents: RxContent[] },
): RxLine {
    const isListed = 'medicine' in of;
    const [, unit, route] =
        OF_FORM.find(([word]) => isListed && word.test(of.medicine.form)) ??
        ([null, null, null] as const);

    return {
        key,
        medicineId: isListed ? of.medicine.id : null,
        name: isListed ? of.medicine.name : of.name.trim().toUpperCase(),
        strength: isListed ? of.medicine.strength : of.strength.trim() || null,
        contents: isListed ? of.medicine.contents : of.contents,
        route,
        kind: 'marks',
        unit,
        morning: null,
        noon: null,
        night: null,
        amount: null,
        maxPerDay: null,
        everyHours: null,
        stepDays: null,
        weekDays: null,
        monthDay: null,
        food: null,
        foodMinutes: null,
        days: null,
        untilNextVisit: false,
        ownWords: null,
        ownWordsAgree: false,
        continuesKey: null,
        priorPaperId: null,
        priorPaperSeen: false,
        sentence: null,
    };
}

/** "১,৫" and "1.5" are one and a half. Null: no amount can be read. */
export function readAmount(text: string): string | null {
    const plain = applyDigits(text, 'latin').trim().replace(',', '.');

    return /^\d{1,4}(\.\d)?$/.test(plain)
        ? plain.replace(/^0+(?=\d)/, '').replace(/\.0$/, '')
        : null;
}

export function readWhole(text: string): number | null {
    const plain = applyDigits(text, 'latin').trim();

    return /^\d{1,3}$/.test(plain) ? Number(plain) : null;
}

/** The smallest and the biggest number the server takes (DraftInput::lineRules()). */
export const LIMITS: Partial<Record<keyof RxLine, [number, number]>> = {
    everyHours: [1, 72],
    stepDays: [2, 90],
    monthDay: [1, 28],
    foodMinutes: [1, 240],
    days: [1, 365],
};

/** "Come again in ... days", and the age of somebody without a birth date. */
export const VISIT_DAYS: [number, number] = [1, 365];
export const AGE_YEARS: [number, number] = [0, 120];

export const isWithin = (value: number, [min, max]: [number, number]) =>
    value >= min && value <= max;

/** The fields that go with this line and hold a number that is too small or too big. */
export function outsideIn(line: RxLine): Set<keyof RxLine> {
    const sent = cleaned(line);

    return new Set(
        (Object.keys(LIMITS) as (keyof RxLine)[]).filter((field) => {
            const value = sent[field];

            return (
                typeof value === 'number' && !isWithin(value, LIMITS[field]!)
            );
        }),
    );
}

/** Only the fields of its kind go with a line: a weekly one keeps no hours of an earlier choice. */
export function cleaned(line: RxLine): RxLine {
    const { kind } = line;
    const marks = hasMarks(kind);

    return {
        ...line,
        morning: marks ? line.morning : null,
        noon: marks ? line.noon : null,
        night: marks ? line.night : null,
        amount: marks ? null : line.amount,
        maxPerDay: kind === 'as_needed' ? line.maxPerDay : null,
        everyHours:
            kind === 'every_hours' || kind === 'as_needed'
                ? line.everyHours
                : null,
        stepDays: kind === 'every_days' ? line.stepDays : null,
        weekDays: kind === 'weekly' ? line.weekDays : null,
        monthDay: kind === 'monthly' ? line.monthDay : null,
        foodMinutes:
            line.food === 'before_food' || line.food === 'after_food'
                ? line.foodMinutes
                : null,
        days: kind === 'once' || line.untilNextVisit ? null : line.days,
        untilNextVisit: kind !== 'once' && line.untilNextVisit,
        ownWordsAgree: line.ownWords !== null && line.ownWordsAgree,
        priorPaperSeen: line.priorPaperId !== null && line.priorPaperSeen,
    };
}

/** The empty fields that must be filled, with the word of rx_errors that asks for them. */
export function missingIn(line: RxLine): Partial<Record<keyof RxLine, string>> {
    const isZero = (amount: string | null) =>
        amount === null || Number(amount) === 0;
    const missing: Partial<Record<keyof RxLine, string>> = {};

    if (
        hasMarks(line.kind)
            ? [line.morning, line.noon, line.night].every(isZero)
            : isZero(line.amount)
    ) {
        missing[hasMarks(line.kind) ? 'morning' : 'amount'] = 'amount_missing';
    }

    if (line.unit === null) {
        missing.unit = 'unit_missing';
    }

    if (line.route === null) {
        missing.route = 'route_missing';
    }

    if (line.kind === 'every_days' && line.stepDays === null) {
        missing.stepDays = 'step_missing';
    }

    if (line.kind === 'weekly' && !line.weekDays?.length) {
        missing.weekDays = 'week_days_missing';
    }

    if (line.kind === 'monthly' && line.monthDay === null) {
        missing.monthDay = 'month_day_missing';
    }

    if (line.kind === 'every_hours' && line.everyHours === null) {
        missing.everyHours = 'hours_missing';
    }

    if (line.kind === 'as_needed' && isZero(line.maxPerDay)) {
        missing.maxPerDay = 'most_missing';
    }

    if (line.kind !== 'once' && line.days === null && !line.untilNextVisit) {
        missing.days = 'days_missing';
    }

    if (line.ownWords !== null && !line.ownWordsAgree) {
        missing.ownWordsAgree = 'own_words_agree';
    }

    return missing;
}
