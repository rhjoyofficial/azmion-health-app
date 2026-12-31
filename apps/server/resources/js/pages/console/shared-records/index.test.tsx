// "Shared with me" (plan-WP-18 decision 42): the patients whose papers this doctor may open now, in
// every state. What happens when a share ends while the page is open is in ends.browser.test.tsx,
// with the real Inertia client.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { vaultPageStates } from '@/kit/test/vault-pages';
import SharedRecordsIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router.get);
const states = vaultPageStates['console/shared-records/index'];
const url = '/console/shared-records';

type Options = {
    only: string[];
    headers?: Record<string, string>;
    onNetworkError: () => false;
};

const asked = () => ({
    query: get.mock.lastCall?.[1],
    options: get.mock.lastCall?.[2] as unknown as Options,
});

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, url);
});

describe.each(looks)('Shared with me, %s, %s', (locale, theme) => {
    it.each(['full', 'empty', 'expired', 'mayNotRead'] as const)(
        'has no axe violation: %s',
        async (name) => {
            wear(theme);
            const { container } = renderKit(
                <SharedRecordsIndex {...states[name].props} />,
                { locale },
            );

            await expectNoAxeViolations(container);
        },
    );
});

describe('Shared with me', () => {
    it('lists each patient with the number of papers and the end, in the order of the server', () => {
        renderKit(<SharedRecordsIndex {...states.full.props} />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Shared with me' }),
        ).toBeInTheDocument();

        const [, ...rows] = within(
            screen.getByRole('table', { name: 'Patients' }),
        ).getAllByRole('row');

        expect(rows).toHaveLength(2);
        expect(
            within(rows[0]).getByRole('link', { name: 'Kamal Hossain' }),
        ).toHaveAttribute('href', `${url}/p3`);
        expect(within(rows[0]).getByText('1')).toBeInTheDocument();
        expect(rows[0]).toHaveTextContent('25/12/2026 4:30 pm');
        expect(
            within(rows[1]).getByRole('link', { name: 'Rahima Begum' }),
        ).toHaveAttribute('href', `${url}/p1`);
        expect(rows[1]).toHaveTextContent('27/12/2026 10:00 am');
    });

    it('writes Bangla words and digits', () => {
        renderKit(<SharedRecordsIndex {...states.full.props} />, {
            locale: 'bn',
            digits: 'bangla',
        });

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'আমার সাথে শেয়ার করা',
            }),
        ).toBeInTheDocument();
        expect(screen.getByText('২৭/১২/২০২৬')).toBeInTheDocument();
        expect(screen.getByText('১০:০০ am')).toBeInTheDocument();
    });

    it('says in plain words that nobody shares papers now', () => {
        renderKit(<SharedRecordsIndex {...states.empty.props} />);

        expect(
            screen.getByText('No patient shares papers with you now'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
    });

    it.each(['bn', 'en'] as const)(
        'tells a doctor who may not read now, and does not say that nobody shares (%s)',
        (locale) => {
            renderKit(<SharedRecordsIndex {...states.mayNotRead.props} />, {
                locale,
            });

            const said = within(screen.getByRole('alert'));
            expect(
                said.getByText(w(locale, 'console_vault.people.closed')),
            ).toBeInTheDocument();
            expect(
                said.getByText(w(locale, 'console_vault.people.closed_hint')),
            ).toBeInTheDocument();
            for (const key of ['empty', 'empty_hint', 'intro']) {
                expect(
                    screen.queryByText(
                        w(locale, `console_vault.people.${key}`),
                    ),
                ).toBeNull();
            }
            const main = within(screen.getByRole('main'));
            for (const role of ['table', 'searchbox', 'button', 'link']) {
                expect(main.queryByRole(role)).toBeNull();
            }
        },
    );

    it('says nothing about a patient whose share has ended', () => {
        renderKit(<SharedRecordsIndex {...states.expired.props} />);

        expect(screen.queryByText('Kamal Hossain')).not.toBeInTheDocument();
        expect(screen.queryByText(/ended/)).not.toBeInTheDocument();
    });

    it('asks for the next page by the cursor alone, and says when that failed', async () => {
        renderKit(
            <SharedRecordsIndex
                mayRead
                withdrawn={[]}
                people={{
                    ...states.full.props.people,
                    meta: { limit: 20, has_more: true, next_cursor: 'next-1' },
                    links: { next: `${url}?cursor=next-1` },
                }}
            />,
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'Load more' }),
        );

        expect(asked().query).toEqual({ cursor: 'next-1' });
        expect(asked().options.only).toEqual(['people']);
        expect(asked().options.headers).toBeUndefined();

        act(() => {
            asked().options.onNetworkError();
        });
        expect(screen.getByRole('alert')).toHaveTextContent(
            'Could not load more.',
        );
        expect(screen.getByText('Kamal Hossain')).toBeInTheDocument();
    });

    it('marks no other menu item as the current one', () => {
        renderKit(<SharedRecordsIndex {...states.full.props} />);

        expect(
            screen.queryByRole('link', { current: 'page', name: 'Today' }),
        ).not.toBeInTheDocument();
    });
});

describe('the words for what can no longer be opened', () => {
    it.each(['en', 'bn'] as const)('name no reason (%s)', (locale) => {
        // The server answers one 404 for every cause, so a reason here would be a guess, and for some
        // causes an untrue word about the patient.
        for (const key of [
            'ended.title',
            'ended.hint',
            'people.lost',
            'papers.lost',
        ]) {
            const words = w(locale, `console_vault.${key}`);
            expect(words).not.toMatch(
                /ended|stopped|over|ask the patient|share it again|শেষ|বন্ধ|আবার/,
            );
        }
    });
});
