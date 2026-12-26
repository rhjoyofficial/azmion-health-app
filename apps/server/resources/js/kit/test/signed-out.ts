// The three answers that say "nobody is signed in any more" to a plain request (lib/forget-history.ts): the sign-in page that
// fetch() went on to by itself, which is a 200, a 401 and a 419.
export function signInPage(): Response {
    return Object.defineProperties(
        new Response('<!doctype html><title>Sign in</title>'),
        {
            url: { value: `${window.location.origin}/app/sign-in` },
            redirected: { value: true },
        },
    );
}

export const signedOutAnswers: [what: string, answer: () => Response][] = [
    ['the sign-in page', signInPage],
    ['a 401', () => Response.json({ message: 'x' }, { status: 401 })],
    ['a 419', () => Response.json({ message: 'x' }, { status: 419 })],
];
