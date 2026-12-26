// WB-25 and PA-53, the list of papers (plan-WP-18 decisions 4, 20, 21 and 41): what each reader sees,
// the filters of the address, the search word that is only ever a header, and every state.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { vaultPageStates } from '@/kit/test/vault-pages';
import VaultIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
const states = vaultPageStates['patient/vault/index'];
const vault = '/app/people/p1/vault';

type Options = {
    only: string[];
    headers?: Record<string, string>;
    onStart: () => void;
    onFinish: () => void;
    onHttpException: (response: { status: number }) => false;
    onNetworkError: () => false;
};

/** The last list request: its query and its options. */
function asked() {
    const [path, query, options] = get.mock.lastCall ?? [];

    return { path, query, options: options as unknown as Options };
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, vault);
});

describe.each(looks)('the list of papers, %s, %s', (locale, theme) => {
    it.each(['full', 'empty', 'badSearch', 'familyAdult'] as const)(
        'has no axe violation: %s',
        async (name) => {
            const state = states[name];
            wear(theme);
            signedIn({ errors: 'errors' in state ? state.errors : {} }, vault);

            const { container } = renderKit(<VaultIndex {...state.props} />, {
                locale,
            });

            await expectNoAxeViolations(container);
        },
    );
});

describe('the list of papers', () => {
    it('names the person in the heading and shows each paper as one link', () => {
        renderKit(<VaultIndex {...states.full.props} />);

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'Health records of Rahima Begum',
            }),
        ).toBeInTheDocument();

        const rows = within(
            screen.getByRole('list', { name: 'Papers' }),
        ).getAllByRole('link');

        expect(rows.map((row) => row.getAttribute('href'))).toEqual([
            `${vault}/items/i1`,
            `${vault}/items/i2`,
        ]);
        expect(rows[0]).toHaveTextContent('Blood test');
        expect(rows[0]).toHaveTextContent('Report · 01/12/2026 · 3 pages');
        expect(rows[1]).toHaveTextContent('Picture · 20/11/2026 · 1 page');
    });

    it('writes Bangla words and digits', () => {
        renderKit(<VaultIndex {...states.full.props} />, {
            locale: 'bn',
            digits: 'bangla',
        });

        expect(
            screen.getByRole('link', { name: /Blood test/ }),
        ).toHaveTextContent('রিপোর্ট · ০১/১২/২০২৬ · ৩ পাতা');
        expect(
            screen.getByText('এখন ২ জন ডাক্তারের সাথে শেয়ার করা আছে'),
        ).toBeInTheDocument();
    });

    it('gives the own side Add, the timeline, My shares and the line about the shares', () => {
        renderKit(<VaultIndex {...states.full.props} />);

        expect(
            screen.getByRole('link', { name: 'Add a report or photo' }),
        ).toHaveAttribute('href', `${vault}/add`);
        expect(
            screen.getByRole('link', { name: 'Health timeline' }),
        ).toHaveAttribute('href', `${vault}/timeline`);
        expect(screen.getByRole('link', { name: 'My shares' })).toHaveAttribute(
            'href',
            `${vault}/shares`,
        );
        expect(
            screen.getByText('Shared with 2 doctors now'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('A paper was shared with a doctor on 20/12/2026'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'See or stop it' }),
        ).toHaveAttribute('href', `${vault}/shares`);
    });

    it('shows a reader of the family the way back to it, and nobody else', () => {
        const back = () =>
            screen.queryByRole('link', { name: 'Back to the family' });
        const { unmount } = renderKit(
            <VaultIndex {...states.familyAdult.props} />,
        );
        expect(back()).toHaveAttribute('href', '/app/family');
        expect(
            screen.getByRole('heading', { level: 1, name: /Rahima Begum/ }),
        ).toBeInTheDocument();
        unmount();

        renderKit(<VaultIndex {...states.full.props} />);
        expect(back()).toBeNull();
    });

    it('keeps the trace of a share after its end, without "now"', () => {
        renderKit(<VaultIndex {...states.expired.props} />);

        expect(
            screen.getByText('A paper was shared with a doctor on 20/12/2026'),
        ).toBeInTheDocument();
        expect(screen.queryByText(/now/)).not.toBeInTheDocument();
    });

    it.each([
        ['caregiver', true],
        ['familyAdult', false],
    ] as const)('tells a %s nothing about shares', (name, adds) => {
        renderKit(<VaultIndex {...states[name].props} />);

        expect(screen.queryByText(/share/i)).not.toBeInTheDocument();
        expect(screen.queryByText(/You decide/)).not.toBeInTheDocument();
        expect(
            screen.queryAllByRole('link', { name: 'Add a report or photo' }),
        ).toHaveLength(adds ? 1 : 0);
    });

    it('says that there is nothing yet, and offers Add only to who may', () => {
        const { unmount } = renderKit(<VaultIndex {...states.empty.props} />);

        expect(screen.getByText('No papers yet')).toBeInTheDocument();
        expect(
            screen.getByText(/Take a photo of a report or prescription/),
        ).toBeInTheDocument();
        unmount();

        renderKit(<VaultIndex {...states.empty.props} addUrl={null} />);
        expect(
            screen.getByText('Papers appear here when they are added.'),
        ).toBeInTheDocument();
    });

    it('filters by kind through the address, and All takes the filter away', async () => {
        const user = userEvent.setup();
        const { unmount } = renderKit(<VaultIndex {...states.full.props} />);

        expect(screen.getByRole('button', { name: 'All' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await user.click(screen.getByRole('button', { name: 'Picture' }));
        expect(asked().path).toBe(vault);
        expect(asked().query).toEqual({ filter: { kind: 'image' } });
        expect(asked().options.only).toEqual(['items']);
        unmount();

        signedIn({}, `${vault}?filter[kind]=image`);
        renderKit(<VaultIndex {...states.full.props} />);
        expect(screen.getByRole('button', { name: 'Picture' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await user.click(screen.getByRole('button', { name: 'All' }));
        expect(asked().query).toEqual({});
    });

    it('says that the days are the wrong way round, and not only that nothing matches', () => {
        signedIn({}, `${vault}?filter[from]=2026-12-20&filter[to]=2026-12-01`);
        renderKit(<VaultIndex {...states.empty.props} />);

        expect(
            screen.getByText('The first day is after the last day'),
        ).toBeInTheDocument();
        expect(screen.queryByText('No results match')).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Clear filters' }),
        ).toBeInTheDocument();
    });

    it('sends the days as filters', async () => {
        renderKit(<VaultIndex {...states.full.props} />);
        await userEvent.type(screen.getByLabelText('From'), '01/11/2026');

        expect(asked().query).toEqual({ filter: { from: '2026-11-01' } });
    });

    it('sends a search word in the header and never in the address', async () => {
        renderKit(<VaultIndex {...states.full.props} />);
        await userEvent.type(
            screen.getByRole('searchbox', { name: 'Search by name' }),
            'রক্ত',
        );

        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(asked().query).toEqual({});
        expect(asked().options.headers).toEqual({
            'X-Dorodi-Search': encodeURIComponent('রক্ত'),
        });
        expect(JSON.stringify([asked().path, asked().query])).not.toContain(
            'রক্ত',
        );
    });

    it('sends the word with "Load more" only once its rows are on the screen', async () => {
        renderKit(<VaultIndex {...states.full.props} />);
        await userEvent.click(
            screen.getByRole('button', { name: 'Load more' }),
        );

        expect(asked().query).toEqual({ cursor: 'next-1' });
        expect(asked().options.headers).toBeUndefined();
    });

    it('empties the filters and the word with one request', async () => {
        const user = userEvent.setup();
        signedIn({}, `${vault}?filter[kind]=image&filter[from]=2026-11-01`);
        renderKit(
            <VaultIndex {...states.empty.props} own={states.full.props.own} />,
        );
        await user.type(
            screen.getByRole('searchbox', { name: 'Search by name' }),
            'xy',
        );
        await waitFor(() => expect(get).toHaveBeenCalledTimes(1));

        expect(screen.getByText('No results match')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Clear filters' }));

        expect(get).toHaveBeenCalledTimes(2);
        expect(asked().query).toEqual({});
        expect(asked().options.headers).toBeUndefined();
        expect(
            screen.getByRole('searchbox', { name: 'Search by name' }),
        ).toHaveValue('');
    });

    it('shows the words about a bad search word, and no rows that do not fit it', () => {
        signedIn({ errors: states.badSearch.errors }, vault);
        renderKit(<VaultIndex {...states.badSearch.props} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'Type 2 to 60 characters.',
        );
        expect(
            screen.queryByRole('list', { name: 'Papers' }),
        ).not.toBeInTheDocument();
    });

    it('offers to clear a filter the server refused', async () => {
        signedIn(
            { errors: { list: 'This list cannot be searched that way.' } },
            `${vault}?filter[from]=2026-12-01&filter[to]=2026-01-01`,
        );
        renderKit(<VaultIndex {...states.full.props} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This list cannot be searched that way.',
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'Clear filters' }),
        );
        expect(asked().query).toEqual({});
    });

    it('says that the list is loading, and offers a retry when it failed', async () => {
        renderKit(<VaultIndex {...states.full.props} />);
        await userEvent.click(screen.getByRole('button', { name: 'Report' }));
        act(() => asked().options.onStart());

        expect(screen.getByText('Updating the list')).toBeInTheDocument();
        expect(screen.getByRole('list', { name: 'Papers' })).toHaveAttribute(
            'aria-busy',
            'true',
        );

        act(() => {
            asked().options.onNetworkError();
            asked().options.onFinish();
        });
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Something went wrong',
        );
        expect(
            screen.queryByRole('list', { name: 'Papers' }),
        ).not.toBeInTheDocument();
        await userEvent.click(
            screen.getByRole('button', { name: 'Try again' }),
        );
        expect(get).toHaveBeenCalledTimes(2);
    });

    it.each([403, 404])(
        'takes the papers off the screen when the right has ended (%i)',
        async (status) => {
            renderKit(<VaultIndex {...states.familyAdult.props} />);
            await userEvent.click(
                screen.getByRole('button', { name: 'Report' }),
            );
            act(() => {
                asked().options.onHttpException({ status });
            });

            expect(screen.queryByText('Blood test')).not.toBeInTheDocument();
            expect(screen.getByRole('alert')).toBeInTheDocument();
        },
    );
});
