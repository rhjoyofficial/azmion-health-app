// The one write of the website (plan-WP-15 decision 32). There is no session, so no CSRF token: the form brings a token of its own. As
// JSON and not as a visit, so that what was typed stays on the page whatever comes back.
export type SiteAnswer<T> =
    | { ok: true; data: T }
    | {
          ok: false;
          /** The first words of each field; empty when the line is down or the server broke. */
          errors: Record<string, string>;
          /** Words about the whole form. */
          message: string | null;
          /** A fresh token, where the old one is spent. */
          token: string | null;
      };

type Refusal = {
    code?: unknown;
    title?: unknown;
    errors?: Record<string, unknown>;
    token?: unknown;
};

const text = (value: unknown): string | null =>
    typeof value === 'string' && value !== '' ? value : null;

export async function sendJson<T>(
    url: string,
    body: Record<string, unknown>,
): Promise<SiteAnswer<T>> {
    try {
        const answer = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
            },
            body: JSON.stringify(body),
            credentials: 'same-origin',
            cache: 'no-store',
        });
        const json: unknown = await answer.json();

        if (answer.ok) {
            return { ok: true, data: json as T };
        }

        const refusal = json as Refusal;
        const errors = Object.fromEntries(
            Object.entries(refusal.errors ?? {}).flatMap(([field, words]) => {
                const first = text(Array.isArray(words) ? words[0] : words);

                return first === null ? [] : [[field, first]];
            }),
        );

        return {
            ok: false,
            errors,
            // Only words of ours: a broken server speaks English.
            message: text(refusal.code) === null ? null : text(refusal.title),
            token: text(refusal.token),
        };
    } catch {
        return { ok: false, errors: {}, message: null, token: null };
    }
}
