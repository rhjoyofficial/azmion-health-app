// What the server refused without naming a field of the form: a whole-request refusal (`form`), a
// version, a key. Said on top of the form, so that no refusal is ever silent. A stale write is left
// out: the page says that one itself, because it comes with fresh values.
import { Alert } from '@/kit/feedback/alert';

export function OtherErrors({
    errors,
    fields,
}: {
    errors: Record<string, string>;
    /** The fields that show their own error. */
    fields: readonly string[];
}) {
    const [first, ...others] = [
        ...new Set(
            Object.entries(errors)
                .filter(
                    ([key, words]) =>
                        words !== '' &&
                        key !== 'stale_write' &&
                        !fields.includes(key),
                )
                .map(([, words]) => words),
        ),
    ];

    return first === undefined ? null : (
        <Alert tone="danger" title={first} announce>
            {others.length > 0
                ? others.map((words) => <p key={words}>{words}</p>)
                : null}
        </Alert>
    );
}

/** The errors of a visit as words per field. */
export function errorWords(
    errors: Record<string, unknown>,
): Record<string, string> {
    return Object.fromEntries(
        Object.entries(errors).map(([key, value]) => [key, String(value)]),
    );
}
