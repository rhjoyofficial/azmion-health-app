// What a person reads after they shared, stopped or extended (the look of 25 Dec at 360 px): the answer
// is brought into view, sharing says that it worked, a time never breaks before "am" or "pm", and the
// digits written in the words are the ones the rest of the program writes.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { signedIn, useBroughtIntoView } from '@/kit/test/accounts';
import { messagesFor, renderKit } from '@/kit/test/render';
import { doctorsFound, vaultPageStates } from '@/kit/test/vault-pages';
import VaultShareNew from './share-new';
import VaultShares from './shares';

/* oxlint-disable typescript/unbound-method */
const visit = vi.mocked(router.visit);
const post = vi.mocked(router.post);
/* oxlint-enable typescript/unbound-method */
const shares = vaultPageStates['patient/vault/shares'].full.props;
const shareNew = vaultPageStates['patient/vault/share-new'].full.props;
const SHARED = 'The papers are shared.';
const mine = <VaultShares {...shares} />;

type Callbacks = {
    onSuccess: (page: object) => void;
    onFinish: () => void;
};

/** The server says yes and opens the page of this name. */
function yes(options: unknown, component = 'patient/vault/shares') {
    act(() => {
        const { onSuccess, onFinish } = options as Callbacks;
        onSuccess({ component, props: { errors: {} } });
        onFinish();
    });
}

async function share() {
    const view = renderKit(<VaultShareNew {...shareNew} />);
    await userEvent.type(screen.getByLabelText(/Name of the doctor/), 'Anwar');
    await userEvent.click(
        await screen.findByRole('button', { name: /SAMPLE-1001/ }),
    );
    await userEvent.click(screen.getByRole('radio', { name: '7 days' }));
    await userEvent.click(
        screen.getByRole('button', { name: 'Look over and share' }),
    );
    const question = screen.getByRole('alertdialog');
    const words = question.textContent;
    await userEvent.click(
        within(question).getByRole('button', { name: 'Yes, share' }),
    );

    return { ...view, words };
}

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('fetch', () =>
        Promise.resolve(
            new Response(JSON.stringify(doctorsFound), {
                headers: { 'Content-Type': 'application/json' },
            }),
        ),
    );
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-24T06:00Z') });
    signedIn({}, '/app/people/p1/vault/shares');
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('the answer', () => {
    const seen = useBroughtIntoView();

    it('to a stop is brought into view, every time', async () => {
        renderKit(mine);

        for (const round of [1, 2]) {
            await userEvent.click(
                screen.getAllByRole('button', { name: 'Stop sharing' })[0],
            );
            yes(visit.mock.lastCall![1]);

            expect(
                seen.filter((text) => text.includes('The sharing has stopped')),
            ).toHaveLength(round);
        }
    });

    it('to a later end is brought into view', async () => {
        renderKit(mine);
        await userEvent.click(
            screen.getAllByRole('button', { name: 'Extend' })[0],
        );
        const sheet = within(screen.getByRole('dialog'));
        await userEvent.click(sheet.getByRole('radio', { name: '7 days' }));
        await userEvent.click(sheet.getByRole('button', { name: 'Extend' }));
        yes(post.mock.lastCall![2]);

        expect(seen.join()).toContain('The share has a new end.');
    });

    it.each(['before', 'after'] as const)(
        'to sharing stands on My shares, in view, and only once: that page came %s the answer',
        async (order) => {
            const { unmount } = await share();
            const options = post.mock.lastCall![2];

            if (order === 'after') {
                yes(options);
            }

            unmount();
            const opened = renderKit(mine);

            if (order === 'before') {
                yes(options);
            }

            expect(
                screen.getByText(SHARED).closest('[role=status]'),
            ).not.toBeNull();
            expect(seen.join()).toContain(SHARED);

            opened.unmount();
            renderKit(mine);
            expect(screen.queryByText(SHARED)).not.toBeInTheDocument();
        },
    );

    it('is not told when another page came', async () => {
        const { unmount } = await share();
        yes(post.mock.lastCall![2], 'patient/auth/sign-in');
        unmount();
        renderKit(mine);

        expect(screen.queryByText(SHARED)).not.toBeInTheDocument();
    });
});

describe('a time', () => {
    const broken = /\d [ap]m/;

    it('keeps "am" and "pm" on its line on My shares', async () => {
        const { container } = renderKit(mine);
        await userEvent.click(
            screen.getAllByRole('button', { name: 'Extend' })[0],
        );
        const sheet = screen.getByRole('dialog');
        await userEvent.click(
            within(sheet).getByRole('radio', { name: '7 days' }),
        );

        for (const place of [container, sheet]) {
            expect(place.textContent).toMatch(/\d\u00a0[ap]m/);
            expect(place.textContent).not.toMatch(broken);
        }
    });

    it('and in the question before sharing', async () => {
        const { words } = await share();

        expect(words).toMatch(/\d\u00a0[ap]m/);
        expect(words).not.toMatch(broken);
    });
});

it('writes its own digits as 1, 2, 3 in Bangla too: the numbers beside them are such digits', () => {
    const words = Object.entries(messagesFor('bn')).filter(([key]) =>
        key.startsWith('vault_'),
    );

    expect(words.length).toBeGreaterThan(100);
    expect(words.filter(([, text]) => /[০-৯]/.test(text))).toEqual([]);
});

it('writes the numbers of a sentence in the digits the person chose', () => {
    const chosen = { locale: 'bn', digits: 'bangla' } as const;
    const { container, unmount } = renderKit(mine, chosen);
    expect(container.textContent).toContain('গত ৩০ দিনে');
    unmount();

    renderKit(<VaultShareNew {...shareNew} />, chosen);
    expect(screen.getByText(/অন্তত ২টি/)).toBeInTheDocument();
});
