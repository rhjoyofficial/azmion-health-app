// "Keep your account?" (plan-WP-08 decision 51, CR-28): the gate of a switched-off account after
// code and PIN. The person must understand three things without help: what is switched off now,
// until which day they can still change their mind, and what is gone for good after it. Every date
// comes from the server. Signing in or closing the page changes nothing: only "Keep" does. When
// the required consent is not current, its text is ticked first. Both languages, Light and Night.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { KeepAccountPageProps } from '@/types/accounts-pages';
import KeepAccount from './keep-account';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const URL = '/app/sign-in/gates/keep-account';

const props: KeepAccountPageProps = {
    eraseAfter: '2027-02-20T10:00:00+06:00',
    datePassed: false,
    consent: null,
    problem: null,
    actions: { submit: URL },
};

const passed: KeepAccountPageProps = { ...props, datePassed: true };

const withConsent: KeepAccountPageProps = {
    ...props,
    consent: {
        key: 'signup_required',
        version: 5,
        locale: 'bn',
        required: true,
        title: 'Terms, privacy and recording',
        body: ['We keep your records safe.'],
        isDraft: false,
    },
};

const keepButton = () =>
    screen.getByRole('button', { name: 'Keep my account' });

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(looks)('keep your account, %s, %s', (locale, theme) => {
    it.each([
        ['before the date', props],
        ['after the date', passed],
        ['with the consent to tick', withConsent],
    ] as const)(
        'has one h1 and no axe violation, %s',
        async (_state, given) => {
            wear(theme);

            const { container } = renderKit(<KeepAccount {...given} />, {
                locale,
            });

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
                locale === 'en' ? 'Keep your account?' : 'অ্যাকাউন্টটি রাখবেন?',
            );
            await expectNoAxeViolations(container);
        },
    );
});

describe('keep your account: what the person reads', () => {
    it('says it is switched off and after which day it is deleted', () => {
        renderKit(<KeepAccount {...props} />);

        expect(
            screen.getByText(
                'Your account is switched off. After 20/02/2027 it will be deleted with your data, for good.',
            ),
        ).toBeVisible();
    });

    it('says the three things, each under its own heading', () => {
        renderKit(<KeepAccount {...props} />);

        const part = (name: string) => screen.getByRole('region', { name });

        expect(part('Switched off now')).toHaveTextContent(
            'You cannot use the app. The people you shared with cannot open your data. You get no reminders from us.',
        );
        expect(
            part('You can change your mind until 20/02/2027'),
        ).toHaveTextContent(
            'Press "Keep my account" and you have everything back, except what somebody else changed or what has run out. Signing in or closing this page changes nothing.',
        );
        expect(part('Gone for good after 20/02/2027')).toHaveTextContent(
            'Your profile and the health data you gave us. After that day nobody can bring them back, and neither can we.',
        );
        expect(part('Gone for good after 20/02/2027')).toHaveTextContent(
            'What a doctor or a lab wrote, such as consults and signed prescriptions, and your receipts, payments and consents stay locked for the years they have to be kept. The account behind them then has no name and no phone; only the paper of a signed prescription still shows the name.',
        );
    });

    it('after the date: says that it has passed, that nothing is deleted yet, and promises no day', () => {
        renderKit(<KeepAccount {...passed} />);

        expect(
            screen.getByText(
                'The date 20/02/2027 has passed. Your data has not been deleted yet. You can still keep your account.',
            ),
        ).toBeVisible();
        expect(
            screen.getByRole('region', {
                name: 'You can still change your mind',
            }),
        ).toBeVisible();
        expect(
            screen.getByRole('region', {
                name: 'Gone for good once it is deleted',
            }),
        ).toBeVisible();
        expect(screen.getAllByText(/20\/02\/2027/)).toHaveLength(1);
        expect(
            screen.queryByText(/Nothing changes before that date/),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Delete it on that date' }),
        ).toBeNull();
    });

    it('speaks Bangla with Latin digits', () => {
        renderKit(<KeepAccount {...props} />, { locale: 'bn' });

        expect(
            screen.getByText(
                'আপনার অ্যাকাউন্ট বন্ধ আছে। 20/02/2027 তারিখের পর এটি আপনার তথ্যসহ স্থায়ীভাবে মুছে যাবে।',
            ),
        ).toBeVisible();
        expect(
            screen.getByRole('button', { name: 'আমার অ্যাকাউন্ট রাখুন' }),
        ).toBeVisible();
        expect(
            screen.getByRole('button', { name: 'ওই তারিখেই মুছে ফেলুন' }),
        ).toBeVisible();
    });
});

describe('keep your account: the two choices', () => {
    it('sends nothing by itself', () => {
        renderKit(<KeepAccount {...props} />);

        expect(post).not.toHaveBeenCalled();
    });

    it('"Keep my account" comes first and sends the choice', async () => {
        const user = userEvent.setup();
        renderKit(<KeepAccount {...props} />);

        const main = within(screen.getByRole('main'));

        expect(
            main.getAllByRole('button').map((button) => button.textContent),
        ).toEqual(['Keep my account', 'Delete it on that date']);

        await user.click(keepButton());

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            URL,
            { choice: 'keep' },
            expect.any(Object),
        );
    });

    it('"Delete it on that date" says that nothing changes before it, and sends the choice alone', async () => {
        const user = userEvent.setup();
        renderKit(<KeepAccount {...withConsent} />);

        const button = screen.getByRole('button', {
            name: 'Delete it on that date',
        });

        expect(button).toHaveAccessibleDescription(
            'Nothing changes before that date. You can come back until then and press Keep.',
        );

        await user.click(button);

        // Whoever leaves gives no consent on the way out.
        expect(post).toHaveBeenCalledWith(
            URL,
            { choice: 'delete' },
            expect.any(Object),
        );
    });

    it('after the date the second choice sends the same word', async () => {
        const user = userEvent.setup();
        renderKit(<KeepAccount {...passed} />);

        await user.click(
            screen.getByRole('button', { name: 'Let it be deleted' }),
        );

        expect(post).toHaveBeenCalledWith(
            URL,
            { choice: 'delete' },
            expect.any(Object),
        );
    });

    it('is busy after one press: nothing is sent twice and no second choice goes out', async () => {
        const user = userEvent.setup();
        renderKit(<KeepAccount {...props} />);

        // A busy kit button hides its words, so it has no name to find it by.
        const keep = keepButton();

        await user.click(keep);

        const options = post.mock.calls[0]?.[2] as {
            onStart?: (visit: never) => void;
            onFinish?: (visit: never) => void;
        };

        act(() => options.onStart?.({} as never));

        expect(keep).toHaveAttribute('aria-busy', 'true');
        await user.click(keep);
        await user.click(
            screen.getByRole('button', { name: 'Delete it on that date' }),
        );
        expect(post).toHaveBeenCalledTimes(1);

        act(() => options.onFinish?.({} as never));

        expect(keep).not.toHaveAttribute('aria-busy', 'true');
    });
});

describe('keep your account: the terms again', () => {
    it('without the tick nothing is sent, and the tick says why', async () => {
        const user = userEvent.setup();
        renderKit(<KeepAccount {...withConsent} />);

        expect(
            screen.getByText(
                'To keep your account, please agree to these terms again.',
            ),
        ).toBeVisible();

        await user.click(keepButton());

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByRole('checkbox', { name: /I agree/ }),
        ).toHaveAccessibleDescription(
            /Please agree to the terms to keep your account\./,
        );
        expect(screen.getByRole('alert')).toHaveFocus();
    });

    it('with the tick it sends the version and the language that were shown', async () => {
        const user = userEvent.setup();
        renderKit(<KeepAccount {...withConsent} />);

        await user.click(keepButton());
        await user.click(screen.getByRole('checkbox', { name: /I agree/ }));

        expect(screen.queryByRole('alert')).toBeNull();

        await user.click(keepButton());

        expect(post).toHaveBeenCalledWith(
            URL,
            {
                choice: 'keep',
                ticks: { signup_required: true },
                versions: { signup_required: 5 },
                shownLocale: 'bn',
            },
            expect.any(Object),
        );
    });

    it('a consent that stands is not asked for', () => {
        renderKit(<KeepAccount {...props} />);

        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(screen.queryByText(/agree to these terms/)).toBeNull();
    });
});

describe('keep your account: a refusal', () => {
    it.each([
        [
            'keep_needs_consent',
            'Please agree to the terms to keep your account.',
        ],
        ['a_word_of_tomorrow', 'Something went wrong. Please try again.'],
    ])('the problem %s is said in words', (code, words) => {
        renderKit(<KeepAccount {...props} problem={{ code }} />);

        expect(screen.getByRole('alert')).toHaveTextContent(words);
    });

    it('an error of the form is said too', () => {
        setPageProps({ errors: { form: 'Please try again in a moment.' } });
        renderKit(<KeepAccount {...props} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'Please try again in a moment.',
        );
    });
});
