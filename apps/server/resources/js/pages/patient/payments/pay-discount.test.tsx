// A code and tokens on the page with the sum (plan-WP-14, price step). Every sum comes from the server, a sum that the person has not seen is
// never paid, and what the page forgets when it comes anew is asked for once more.
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { forgetPayments } from '@/kit/booking/pay-desk';
import { lastVisit, visit } from '@/kit/booking/visits';
import { PAY_AT, payPage } from '@/kit/money/test-fixtures';
import { signedIn } from '@/kit/test/accounts';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    PayPage,
    PriceAnswer,
    PriceDiscount,
} from '@/types/payment-pages';
import Pay from './pay';

const QUOTE_AT = `${PAY_AT}/quote`;

const said = (key: string, facts: Record<string, string> = {}) =>
    Object.entries(facts).reduce(
        (words, [name, value]) => words.replace(`{${name}}`, value),
        w('en', `payments.pay.${key}`),
    );
const button = (name: string) => screen.getByRole('button', { name });
const pay = (taka: string) => button(said('button', { taka }));

const none: PriceDiscount = {
    url: QUOTE_AT,
    takesCodes: true,
    code: null,
    codeTaka: 0,
    usesTokens: false,
    mostTokenTaka: 100,
    mostTokens: 12000,
    freeTokens: 13300,
    firstEnd: { at: '2027-02-28T17:59:59Z', tokens: 300 },
};
const page: PayPage = { ...payPage, withWallet: null, discount: none };

/** 550 taka without this code and these tokens. */
function answer(code: string | null, usesTokens: boolean): PriceAnswer {
    const [codeTaka, tokenTaka] = [
        code === null ? 0 : 50,
        usesTokens ? 100 : 0,
    ];

    return {
        withWallet: null,
        withoutWallet: {
            lines: [
                ...payPage.withoutWallet.lines,
                ...(code === null
                    ? []
                    : [{ kind: 'coupon_discount' as const, taka: -codeTaka }]),
                ...(usesTokens
                    ? [{ kind: 'token_discount' as const, taka: -tokenTaka }]
                    : []),
            ],
            to_pay_taka: 550 - codeTaka - tokenTaka,
        },
        discount: { ...none, code, codeTaka, usesTokens },
    };
}

const fetched = vi.fn<typeof fetch>();
const asked = () =>
    fetched.mock.calls.map(([url, options]) => [
        url,
        JSON.parse(options?.body as string),
    ]);
const json = (data: unknown, status = 200) =>
    new Response(JSON.stringify(data), { status });
/** The server as it is: any code but this one is wrong. */
const server = (right: string | null = 'WELCOME50') =>
    fetched.mockImplementation((_url, options) => {
        const wish = JSON.parse(options?.body as string) as {
            coupon: string | null;
            use_tokens: boolean;
        };

        return Promise.resolve(
            wish.coupon !== null && wish.coupon.toUpperCase() !== right
                ? json(
                      {
                          code: 'coupon_wrong',
                          detail: 'This code does not work.',
                          errors: { coupon: ['This code does not work.'] },
                      },
                      422,
                  )
                : json(answer(wish.coupon && right, wish.use_tokens)),
        );
    });

beforeEach(() => {
    visit.mockReset();
    fetched.mockReset();
    vi.stubGlobal('fetch', fetched);
    signedIn({}, PAY_AT);
});
afterEach(() => {
    vi.unstubAllGlobals();
    forgetPayments();
});

const field = () => screen.getByLabelText(new RegExp(said('code.label')));

describe('a code', () => {
    it('makes the sum less, and is sent with the payment', async () => {
        const user = userEvent.setup();
        server();
        renderKit(<Pay {...page} />);
        await expectNoAxeViolations();

        await user.type(field(), ' welcome50 ');
        await user.click(button(said('code.use')));
        expect(
            await screen.findByText(
                said('code.on', { code: 'WELCOME50', taka: '50৳' }),
            ),
        ).toBeVisible();
        expect(asked()).toEqual([
            [QUOTE_AT, { coupon: 'welcome50', use_tokens: false }],
        ]);
        await user.click(pay('500৳'));

        expect(lastVisit()).toMatchObject([
            PAY_AT,
            {
                data: {
                    total: 500,
                    coupon: 'WELCOME50',
                    use_tokens: false,
                },
            },
        ]);
    });

    it('that is wrong says so at its field, and the sum stays', async () => {
        const user = userEvent.setup();
        server();
        renderKit(<Pay {...page} />);
        await user.type(field(), 'GUESS{Enter}');

        expect(
            await screen.findByText(/This code does not work\./),
        ).toBeVisible();
        expect(field()).toHaveAttribute('aria-invalid', 'true');
        expect(field()).toHaveValue('GUESS');
        expect(pay('550৳')).toBeEnabled();
        await expectNoAxeViolations();

        // The sentence is about the code that was sent: it goes with it.
        await user.clear(field());
        expect(screen.queryByText(/This code does not work\./)).toBeNull();
        expect(field()).not.toHaveAttribute('aria-invalid', 'true');
    });

    it('that was typed and not used yet: the first press on "Pay" shows the new sum and pays nothing', async () => {
        const user = userEvent.setup();
        server();
        renderKit(<Pay {...page} />);
        await user.type(field(), 'WELCOME50');
        await user.click(pay('550৳'));

        expect(await screen.findByText(said('code.first'))).toBeVisible();
        expect(visit).not.toHaveBeenCalled();
        await user.click(pay('500৳'));
        expect(visit).toHaveBeenCalledOnce();
    });

    it('can be taken off again', async () => {
        const user = userEvent.setup();
        server();
        renderKit(<Pay {...page} {...answer('WELCOME50', false)} />);
        await user.click(button(said('code.off')));

        await waitFor(() => expect(pay('550৳')).toBeEnabled());
        expect(asked()).toEqual([
            [QUOTE_AT, { coupon: null, use_tokens: false }],
        ]);
    });

    it('has no field while codes are paused', () => {
        renderKit(<Pay {...page} discount={{ ...none, takesCodes: false }} />);

        expect(
            screen.queryByLabelText(new RegExp(said('code.label'))),
        ).toBeNull();
        expect(screen.getByRole('switch')).toBeVisible();
    });
});

describe('tokens', () => {
    it('say how many there are and when the first of them end', () => {
        renderKit(<Pay {...page} />);
        expect(
            screen.getByText(
                'Tokens you can use now: 13,300. 300 of them are good until 28/02/2027.',
            ),
        ).toBeInTheDocument();
    });

    it('say so also when they are too few to pay with, and one day is enough for all', () => {
        renderKit(
            <Pay
                {...page}
                discount={{
                    ...none,
                    mostTokenTaka: 0,
                    mostTokens: 0,
                    freeTokens: 100,
                    firstEnd: { at: '2027-02-28T17:59:59Z', tokens: 100 },
                }}
            />,
        );
        expect(
            screen.getByText(
                'Tokens you can use now: 100. They are good until 28/02/2027.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByRole('switch')).toBeNull();
    });

    it('are used when the person switches them on', async () => {
        const user = userEvent.setup();
        server();
        renderKit(<Pay {...page} />);
        const tokenSwitch = screen.getByRole('switch', {
            name: said('tokens'),
        });
        expect(tokenSwitch).not.toBeChecked();
        await user.click(tokenSwitch);

        await waitFor(() => expect(pay('450৳')).toBeEnabled());
        expect(tokenSwitch).toBeChecked();
        await user.click(pay('450৳'));
        expect(lastVisit()[1]).toMatchObject({
            data: { total: 450, coupon: null, use_tokens: true },
        });
    });

    it('have no switch when none can be used', () => {
        renderKit(<Pay {...page} discount={{ ...none, mostTokenTaka: 0 }} />);

        expect(screen.queryByRole('switch')).toBeNull();
    });
});

describe('the page comes anew', () => {
    it('and the code and the tokens are asked for once more', async () => {
        const user = userEvent.setup();
        server();
        const view = renderKit(<Pay {...page} />);
        await user.type(field(), 'WELCOME50{Enter}');
        await waitFor(() => expect(pay('500৳')).toBeEnabled());

        view.rerender(
            <Pay {...page} withoutWallet={{ ...page.withoutWallet }} />,
        );
        await waitFor(() => expect(asked()).toHaveLength(2));
        await waitFor(() => expect(pay('500৳')).toBeEnabled());
        expect(asked()[1]).toEqual([
            QUOTE_AT,
            { coupon: 'WELCOME50', use_tokens: false },
        ]);
    });

    it('and the code is gone meanwhile: the sum without it, and why', async () => {
        const user = userEvent.setup();
        server();
        const view = renderKit(<Pay {...page} />);
        await user.type(field(), 'WELCOME50{Enter}');
        await waitFor(() => expect(pay('500৳')).toBeEnabled());

        server(null);
        view.rerender(
            <Pay {...page} withoutWallet={{ ...page.withoutWallet }} />,
        );
        expect(
            await screen.findByText(/This code does not work\./),
        ).toBeVisible();
        await waitFor(() => expect(pay('550৳')).toBeEnabled());
    });
});

it('pays nothing while the new sum is on its way, and says when it did not come', async () => {
    const user = userEvent.setup();
    let fails = (_error: Error) => {};
    fetched.mockImplementation(
        () =>
            new Promise((_resolve, reject) => {
                fails = reject;
            }),
    );
    renderKit(<Pay {...page} />);
    await user.click(screen.getByRole('switch', { name: said('tokens') }));
    expect(pay('550৳')).toBeDisabled();
    await user.click(pay('550৳'));
    expect(visit).not.toHaveBeenCalled();

    await act(async () => {
        fails(new TypeError('Failed to fetch'));
        await Promise.resolve();
    });
    expect(await screen.findByText(said('price_lost'))).toBeVisible();
    expect(screen.getByRole('switch')).not.toBeChecked();
    expect(pay('550৳')).toBeEnabled();
});
