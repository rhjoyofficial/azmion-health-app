// The office pages about discounts (plan-WP-14 decisions 8 and 9): what stands there, what a press sends, and the
// two sums an admin reads before a code is saved.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { givenAway } from './cards/new-coupon';
import Coupons from './coupons';
import EarnRules from './earn-rules';
import {
    january,
    narrow,
    numbers,
    off,
    on,
    page,
    regular,
    rules,
    silver,
    steps,
} from './samples';
import Steps from './steps';
import Tokens from './tokens';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const sent = () => post.mock.lastCall?.slice(0, 2);
const NOTE = 'For the week of the opening.';

const word = (key: string, facts?: Record<string, string | number>) =>
    w('en', `perks_admin.${key}`, facts);
const press = (
    name: string,
    inside: Pick<typeof screen, 'getByRole'> = screen,
) => userEvent.click(inside.getByRole('button', { name }));
const dialog = () => within(screen.getByRole('alertdialog'));
const write = (label: string, text: string) =>
    userEvent.type(
        screen.getByRole('textbox', { name: new RegExp(`^${label}`) }),
        text,
    );

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/perks/coupons', {
        permissions: ['perks.settings.manage', 'settings.edit'],
    });
});

const pages: Record<string, ReactElement> = {
    codes: <Coupons {...page} />,
    'no codes, paused': (
        <Coupons {...page} isPaused coupons={{ ...page.coupons, data: [] }} />
    ),
    steps: <Steps {...steps} />,
    rules: <EarnRules {...rules} />,
    'no rules': <EarnRules {...rules} rules={{ ...rules.rules, data: [] }} />,
    tokens: <Tokens {...numbers} />,
    'no tokens yet': <Tokens {...numbers} sources={[]} />,
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'discounts, %s',
    (_name, { locale, theme }) => {
        it.each(Object.keys(pages))(
            '%s has words for everything and is axe clean',
            async (name) => {
                applyTheme(theme);
                const { container } = renderKit(pages[name], { locale });

                expect(container.textContent).not.toMatch(/perks_admin\.[a-z]/);
                await expectNoAxeViolations(container);
            },
        );
    },
);

describe('a code', () => {
    it('goes on with a reason', async () => {
        renderKit(<Coupons {...page} />);
        await press(word('press.on_of', { name: 'OPENING' }));
        await userEvent.type(dialog().getByRole('textbox'), NOTE);
        await press(word('press.on'), dialog());

        expect(sent()).toEqual([off.onUrl, { note: NOTE }]);
    });

    it('gets more uses, never fewer', async () => {
        renderKit(<Coupons {...page} />);
        await press(word('press.uses_of', { name: 'TENPERCENT' }));
        const [uses, note] = [
            dialog().getByRole('textbox', {
                name: new RegExp(`^${word('field.max_uses')}`),
            }),
            () => dialog().getAllByRole('textbox').at(-1) as HTMLElement,
        ];
        await userEvent.type(note(), NOTE);
        await userEvent.type(uses, '40');
        await press(word('press.uses'), dialog());
        expect(post).not.toHaveBeenCalled();
        await userEvent.clear(uses);
        await userEvent.type(uses, '60');
        await press(word('press.uses'), dialog());

        expect(sent()).toEqual([on.usesUrl, { note: NOTE, max_uses: 60 }]);
    });

    it('that waits has no button, and finance only looks', () => {
        renderKit(<Coupons {...page} makeUrl={null} />);

        expect(
            screen.queryByRole('button', { name: /WAITING/ }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: word('coupons.new') }),
        ).not.toBeInTheDocument();
    });
});

describe('a new code', () => {
    it('says before it is saved what it can cost, and that it is more than our share', async () => {
        renderKit(<Coupons {...page} />);
        await press(word('coupons.new'));
        await write(word('field.value_taka'), '100');
        await write(word('field.max_uses'), '30');

        expect(
            screen.getByText(word('can_cost_two', { taka: '3,000৳' })),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                word('example_too_much', {
                    list: '500৳',
                    given: '185৳',
                    ours: '100৳',
                }),
            ),
        ).toBeInTheDocument();
    });

    it('names what is missing and sends nothing', async () => {
        renderKit(<Coupons {...page} />);
        await press(word('coupons.new'));
        await press(word('coupons.save'));

        expect(screen.getByText(word('wrong.uses'))).toBeInTheDocument();
        expect(screen.getByText(word('wrong.last_day'))).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it.each([
        // The step takes 50 of 500; the code 50; a tenth of the 400 that are left in tokens.
        [50, 140],
        [0, 95],
        // Never more than the price.
        [2000, 500],
    ])('with %i taka we give away %i', (coupon, given) => {
        expect(givenAway(page.example, coupon)).toBe(given);
    });
});

it('writes a part of the price with its sign, and never "1 tokens"', () => {
    const { unmount } = renderKit(<Steps {...steps} />);
    expect(screen.getByText(/3%, at most 100৳/)).toBeVisible();
    // The step of the shop has no upper limit: the sign alone says that it is no amount.
    expect(screen.getByText(/3%$/)).toBeVisible();
    unmount();

    renderKit(<EarnRules {...rules} />);
    expect(
        screen.getByText(/Tokens are never worth more than 10% of what/),
    ).toBeVisible();
    expect(document.body).not.toHaveTextContent(/\b1 tokens/);
});

describe('a step', () => {
    it('is asked to go on', async () => {
        renderKit(<Steps {...steps} />);
        await press(word('press.on_of', { name: 'Silver' }));
        await userEvent.type(dialog().getByRole('textbox'), NOTE);
        await press(word('press.on'), dialog());

        expect(sent()).toEqual([silver.onUrl, { note: NOTE }]);
    });

    it('of the shop gets another discount, in percent on the page and in basis points on the way', async () => {
        renderKit(<Steps {...steps} />);
        await press(word('press.terms_of', { name: 'Regular' }));
        const percent = dialog().getByRole('textbox', {
            name: new RegExp(`^${word('field.percent')}`),
        });
        await userEvent.clear(percent);
        await userEvent.type(percent, '5');
        await userEvent.type(
            dialog().getAllByRole('textbox').at(-1) as HTMLElement,
            NOTE,
        );
        await press(word('press.terms'), dialog());

        expect(sent()).toEqual([
            regular.termsUrl,
            { note: NOTE, discount_bp: 500, max_discount_taka: null },
        ]);
    });
});

describe('a rule for earning', () => {
    it.each([
        ['on', january],
        ['off', narrow],
    ] as const)(
        'goes %s with a reason and the version of the page',
        async (way, row) => {
            renderKit(<EarnRules {...rules} />);
            await press(word(`press.${way}_of`, { name: row.name }));
            await userEvent.type(dialog().getByRole('textbox'), NOTE);
            await press(word(`press.${way}`), dialog());

            expect(sent()).toEqual([
                row[`${way}Url`],
                { note: NOTE, version: row.version },
            ]);
        },
    );

    it('is written down for one kind of consult', async () => {
        renderKit(<EarnRules {...rules} />);
        await press(word('rules.new'));
        await press(word('save'));
        expect(screen.getByText(word('wrong.name'))).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();

        await write(word('field.rule_name'), 'Double at night');
        await write(word('field.tokens_per_taka'), '2');
        await userEvent.selectOptions(
            screen.getByRole('combobox', { name: word('field.booking_kind') }),
            'instant',
        );
        await write(word('field.min_amount'), '600');
        await press(word('save'));

        expect(sent()).toEqual([
            rules.makeUrl,
            {
                name: 'Double at night',
                booking_kind: 'instant',
                mode: null,
                speciality_id: null,
                doctor_bmdc: null,
                min_amount_taka: 600,
                max_amount_taka: null,
                gives: 'rate',
                tokens_per_taka: 2,
                fixed_tokens: null,
                priority: 100,
                valid_from: rules.today,
                valid_to: null,
            },
        ]);
    });

    it('that waits or is over has no button to go on', () => {
        renderKit(<EarnRules {...rules} />);

        for (const name of ['It waits', 'It is over']) {
            expect(
                screen.queryByRole('button', {
                    name: word('press.on_of', { name }),
                }),
            ).not.toBeInTheDocument();
        }
    });
});

it('tokens and invites are numbers, with what is still open', () => {
    renderKit(<Tokens {...numbers} />);

    for (const text of ['12,34,567', '10,288\u09f3', '25']) {
        expect(screen.getByText(text)).toBeInTheDocument();
    }
});
