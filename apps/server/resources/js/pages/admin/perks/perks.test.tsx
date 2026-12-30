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
import type { CouponRow, CouponsPage, StepRow } from '@/types/perks-pages';
import { givenAway } from './cards/new-coupon';
import Coupons from './coupons';
import Steps from './steps';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const sent = () => post.mock.lastCall?.slice(0, 2);
const NOTE = 'For the week of the opening.';
const at = '/admin/perks/coupons/c-1';

const off: CouponRow = {
    id: 'c-1',
    code: 'OPENING',
    state: 'off',
    isWaiting: false,
    takaOff: 50,
    percentBp: null,
    mostTaka: null,
    minSpendTaka: 0,
    appliesTo: ['booking'],
    from: '2027-01-15',
    until: '2027-01-31',
    uses: 3,
    mostUses: 40,
    usesEach: 1,
    givenTaka: 150,
    canCostTaka: 2000,
    onUrl: `${at}/on`,
    offUrl: null,
    usesUrl: null,
    endUrl: `${at}/end`,
};
const on: CouponRow = {
    ...off,
    id: 'c-2',
    code: 'TENPERCENT',
    state: 'on',
    takaOff: null,
    percentBp: 1000,
    mostTaka: 80,
    onUrl: null,
    offUrl: '/admin/perks/coupons/c-2/off',
    usesUrl: '/admin/perks/coupons/c-2/uses',
};
const waits: CouponRow = {
    ...off,
    id: 'c-3',
    code: 'WAITING',
    isWaiting: true,
    onUrl: null,
    endUrl: null,
};
const page: CouponsPage = {
    coupons: {
        data: [off, on, waits],
        meta: { limit: 20, has_more: false, next_cursor: null },
    },
    makeUrl: '/admin/perks/coupons',
    isPaused: false,
    today: '2027-01-15',
    aloneUpToTaka: 2000,
    example: { listTaka: 500, stepTaka: 50, tokensBp: 1000, ourTaka: 100 },
};
const silver: StepRow = {
    id: 's-1',
    nameEn: 'Silver',
    nameBn: 'সিলভার',
    isOn: false,
    isWaiting: false,
    percentBp: 300,
    mostTaka: 100,
    appliesTo: ['booking', 'doctor_chat'],
    measure: 'spend_taka',
    threshold: 2000,
    onUrl: '/admin/perks/steps/loyalty/s-1/on',
    offUrl: null,
    termsUrl: null,
    namesUrl: '/admin/perks/steps/loyalty/s-1/names',
};
const regular: StepRow = {
    ...silver,
    id: 's-2',
    nameEn: 'Regular',
    nameBn: 'নিয়মিত',
    isOn: true,
    mostTaka: null,
    measure: null,
    threshold: null,
    onUrl: null,
    offUrl: '/admin/perks/steps/shop/s-2/off',
    termsUrl: '/admin/perks/steps/shop/s-2/terms',
};
const steps = {
    loyalty: {
        isPaused: false,
        makeUrl: '/admin/perks/steps/loyalty',
        rows: [silver],
    },
    shop: {
        isPaused: true,
        makeUrl: '/admin/perks/steps/shop',
        rows: [regular],
    },
};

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
