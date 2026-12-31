// The pages of the office about the orders at partners (AD-49, plan-WP-22): what each reader sees, and what each tap sends.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type {
    MoreList,
    OfficeOrderPage,
    OfficeOrdersPage,
    OfficeOwedPage,
} from '@/types/service-pages';
import ServiceOrders from './index';
import Owed from './owed';
import ServiceOrder from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const say = (key: string) => w('en', `office_orders.${key}`);

const AT = '/admin/service-orders/o1';
const list = <T,>(...data: T[]): MoreList<T> => ({
    data,
    meta: { limit: 20, has_more: false, next_cursor: null },
    links: { next: null },
});
const order = {
    id: 'o1',
    number: 'SO-20270115-0001',
    kind: 'lab_home_collection',
    partner: 'Green Lab',
    status: 'requested',
    isPaid: true,
    isCallDue: false,
    isLate: true,
    answerBy: '2027-01-16T06:00:00Z',
    orderedAt: '2027-01-15T06:00:00Z',
    totalTaka: 1000,
    moneyBack: null,
} as const;
const orders: OfficeOrdersPage = {
    orders: list({ ...order, url: AT }),
    late: 1,
    toCall: 0,
    seesOrders: true,
    owedUrl: '/admin/service-orders/owed',
};
const page: OfficeOrderPage = {
    order,
    partner: {
        name: 'Green Lab',
        phone: '02-9876543',
        url: '/admin/partners/p1',
    },
    money: {
        totalTaka: 1000,
        partnerTaka: 850,
        ourTaka: 150,
        partnerBackTaka: 0,
        backBp: null,
    },
    details: {
        visitFrom: '2027-01-17T03:00:00Z',
        visitTo: '2027-01-17T05:00:00Z',
        lines: [{ name: 'Blood sugar', quantity: 1 }],
        history: [
            {
                at: '2027-01-15T06:00:00Z',
                status: 'requested',
                step: null,
                note: 'sent',
            },
        ],
        reports: [
            {
                keptAt: '2027-01-16T06:00:00Z',
                pages: 2,
                withdrawnAt: null,
                withdrawUrl: `${AT}/report/r1/withdraw`,
            },
        ],
        withdrawReasons: ['wrong_person', 'wrong_file', 'unreadable'],
        phoneUrl: `${AT}/phone`,
        handledUrl: null,
    },
    stop: {
        url: `${AT}/stop`,
        reasons: [
            { reason: 'patient_asked', givesBack: false },
            { reason: 'partner_failed', givesBack: true },
        ],
    },
    listUrl: '/admin/service-orders',
};
const owed: OfficeOwedPage = {
    partners: list({
        id: 'p1',
        name: 'Green Lab',
        kind: 'lab',
        status: 'active',
        readyTaka: 850,
        waitingTaka: 0,
        url: null,
    }),
    readyTaka: 850,
    waitingTaka: 0,
    listUrl: '/admin/service-orders',
};

const show = (change: Partial<OfficeOrderPage> = {}) =>
    renderKit(<ServiceOrder {...page} {...change} />);

beforeEach(() => {
    setPageProps({});
    post.mockClear();
});
afterEach(() => {
    vi.unstubAllGlobals();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the pages in %s',
    (_name, look) => {
        it('have nothing against a screen reader', async () => {
            applyTheme(look.theme);

            for (const one of [
                <ServiceOrders key="list" {...orders} />,
                <ServiceOrder key="one" {...page} />,
                <Owed key="owed" {...owed} />,
            ]) {
                const { container, unmount } = renderKit(one, {
                    locale: look.locale,
                });
                await expectNoAxeViolations(container);
                unmount();
            }
        });
    },
);

describe('the list', () => {
    it('says how many are late, and leads to them', () => {
        renderKit(<ServiceOrders {...orders} />);

        expect(
            screen.getByRole('link', { name: say('late_show') }),
        ).toHaveAttribute('href', '/admin/service-orders?filter[state]=late');
        expect(screen.getAllByText(order.number)[0]).toBeVisible();
    });

    it('has no kind for whoever sees the money only', () => {
        renderKit(
            <ServiceOrders
                {...orders}
                late={0}
                seesOrders={false}
                orders={list({ ...order, kind: null, url: AT })}
            />,
        );

        expect(screen.queryByText(say('kind'))).toBeNull();
        expect(screen.queryByText(say('late_text'))).toBeNull();
    });
});

describe('one order', () => {
    it('says before the stop whether the money goes back, and sends the reason', async () => {
        const user = userEvent.setup();
        show();
        await user.click(screen.getByRole('button', { name: say('stop') }));
        const dialog = within(screen.getByRole('alertdialog'));
        await user.click(
            dialog.getByRole('radio', { name: say('reason.patient_asked') }),
        );
        expect(dialog.getByRole('status')).toHaveTextContent(
            say('gives_nothing'),
        );
        await user.click(
            dialog.getByRole('radio', { name: say('reason.partner_failed') }),
        );
        expect(dialog.getByRole('status')).toHaveTextContent(say('gives_back'));
        await user.click(dialog.getByRole('button', { name: say('stop') }));

        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            `${AT}/stop`,
            { reason: 'partner_failed' },
        ]);
    });

    it('sends nothing before a reason is chosen', async () => {
        const user = userEvent.setup();
        show();
        await user.click(screen.getByRole('button', { name: say('withdraw') }));
        const dialog = within(screen.getByRole('alertdialog'));
        await user.click(dialog.getByRole('button', { name: say('withdraw') }));
        expect(post).not.toHaveBeenCalled();

        await user.click(
            dialog.getByRole('radio', { name: say('withdraw.wrong_person') }),
        );
        await user.click(dialog.getByRole('button', { name: say('withdraw') }));
        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            `${AT}/report/r1/withdraw`,
            { reason: 'wrong_person' },
        ]);
    });

    it('asks for the phone only with a press', async () => {
        const user = userEvent.setup();
        const fetched = vi.fn(async () =>
            Response.json({ data: { name: 'Rahima', number: '01711000111' } }),
        );
        vi.stubGlobal('fetch', fetched);
        show();
        expect(fetched).not.toHaveBeenCalled();
        await user.click(screen.getByRole('button', { name: say('phone') }));

        expect(
            await screen.findByRole('link', { name: /1711/ }),
        ).toHaveAttribute('href', 'tel:01711000111');
    });

    it('asks for a call when the prescription changed on the way, and says that it is made', async () => {
        const user = userEvent.setup();
        show({
            order: { ...order, isCallDue: true },
            details: { ...page.details!, handledUrl: `${AT}/handled` },
        });
        expect(screen.getByText(say('call_text'))).toBeVisible();
        await user.click(
            screen.getByRole('button', { name: say('call_done') }),
        );

        expect(post.mock.lastCall?.slice(0, 2)).toEqual([`${AT}/handled`, {}]);
    });

    it('is the money and nothing else for finance', () => {
        show({
            order: { ...order, kind: null },
            details: null,
            stop: null,
            partner: { ...page.partner, url: null },
        });

        expect(screen.getByText(say('money.partner'))).toBeVisible();
        for (const name of ['stop', 'phone', 'withdraw']) {
            expect(
                screen.queryByRole('button', { name: say(name) }),
            ).toBeNull();
        }
        expect(screen.queryByText('Blood sugar')).toBeNull();
    });
});
