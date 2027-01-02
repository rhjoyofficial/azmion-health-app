// What a template or a favourite brings into the draft of a prescription (plan-WP-19 decision 10). Nothing that stands there goes away.
import { newLine } from '@/kit/rx/new-line';
import type { RxInput } from '@/kit/rx/use-rx-draft';
import { without } from '@/kit/rx/without';
import type { RxLine } from '@/types/prescriptions-pages';
import type { WorkFavourite, WorkTakenTemplate } from '@/types/work-pages';

/** The ends of one draft at the server (DraftInput). */
const MOST_LINES = 30;
export const MOST_TESTS = 20;

const joined = (words: string, more: string | null) =>
    more === null || words.includes(more.trim())
        ? words
        : [words.trim(), more.trim()].filter(Boolean).join('\n');

/** The draft with the template in it; null when there is no room. */
export function withTemplate(
    input: RxInput,
    taken: WorkTakenTemplate,
    newKey: () => string,
): RxInput | null {
    const keys = new Map(taken.lines.map((line) => [line.key, newKey()]));
    const names = new Set(input.tests.map((test) => test.name.toLowerCase()));
    const lines = [
        ...input.lines,
        ...taken.lines.map((line) => ({
            ...line,
            key: keys.get(line.key) ?? newKey(),
            continuesKey:
                line.continuesKey === null
                    ? null
                    : (keys.get(line.continuesKey) ?? null),
        })),
    ];
    const tests = [
        ...input.tests,
        ...taken.tests
            .filter((test) => !names.has(test.name.toLowerCase()))
            .map((test) => ({ name: test.name, note: test.note ?? null })),
    ];

    return lines.length > MOST_LINES || tests.length > MOST_TESTS
        ? null
        : {
              ...input,
              lines,
              tests,
              adviceBn: joined(input.adviceBn, taken.adviceBn),
              adviceEn: joined(input.adviceEn, taken.adviceEn),
              followUpAfterDays:
                  input.followUpAfterDays ?? taken.followUpAfterDays,
          };
}

/** What goes to the server to be kept. The diagnosis, the facts of the patient and the paper of an earlier doctor stay behind. */
export function bodyFor(
    kind: 'prescription' | 'advice' | 'test_set',
    input: RxInput,
): Record<string, unknown> {
    const orNull = (words: string) =>
        words.trim() === '' ? null : words.trim();
    const advice = {
        adviceBn: orNull(input.adviceBn),
        adviceEn: orNull(input.adviceEn),
        followUpAfterDays: input.followUpAfterDays,
    };

    return kind === 'advice'
        ? advice
        : kind === 'test_set'
          ? { tests: input.tests }
          : {
                ...advice,
                tests: input.tests,
                lines: input.lines.map((line) => ({
                    ...without(
                        line,
                        'contents',
                        'sentence',
                        'priorPaperId',
                        'priorPaperSeen',
                    ),
                    contentIds: line.contents.map((one) => one.id),
                })),
            };
}

/** The dose as the favourites keep it: three marks of a medicine that is taken every day. Null: the doctor writes it anew each time. */
export function marksOf(line: RxLine): string | null {
    const marks = [line.morning, line.noon, line.night].map(
        (amount) => amount ?? '0',
    );

    return line.kind === 'marks' &&
        marks.every((amount) => /^\d{1,2}(\.[05])?$/.test(amount))
        ? marks.join('-')
        : null;
}

/** A line with the usual dose. It opens in the editor: the doctor reads it before it is in the draft. */
export function lineOf(favourite: WorkFavourite, key: string): RxLine | null {
    if (favourite.medicine === null) {
        return null;
    }

    const [morning = null, noon = null, night = null] =
        favourite.marks?.split('-') ?? [];

    return {
        ...newLine(key, { medicine: favourite.medicine }),
        morning,
        noon,
        night,
        food: favourite.food,
        foodMinutes: favourite.foodMinutes,
        days: favourite.days,
        ownWords: favourite.ownWords,
    };
}
