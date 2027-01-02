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
import {
    listOf as list,
    OFFICE as AT,
    officeOrder as order,
    officeOrderPage as page,
    officeOrders as orders,
    officeOwed as owed,
} from '@/kit/test/service-samples';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { OfficeOrderPage } from '@/types/service-pages';
import ServiceOrders from './index';
import Owed from './owed';
import ServiceOrder from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const say = (key: string) => w('en', `office_orders.${key}`);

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

    it('tells the history from the side of the office, not of the partner', () => {
        show();

        expect(screen.getByText(say('event.sent'))).toBeVisible();
        expect(
            screen.queryByText(w('en', 'partner_desk.event.sent')),
        ).toBeNull();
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

    it('has words for the first step of an order', () => {
        show({
            details: {
                ...page.details!,
                history: [
                    {
                        at: '2027-01-15T06:00:00Z',
                        status: 'requested',
                        step: null,
                        note: 'placed',
                    },
                ],
            },
        });

        expect(screen.getByText('Ordered by the patient')).toBeVisible();
    });
});
