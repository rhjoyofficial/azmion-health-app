// One order of the patient: until when the partner answers, and what happens if it does not.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import type { OrderShowPage } from '@/types/service-pages';
import Order from './show';

const page: OrderShowPage = {
    barName: null,
    order: {
        id: 'o1',
        number: 'SO-20270115-0001',
        kind: 'medicine',
        partner: 'Green Pharmacy',
        status: 'requested',
        step: null,
        totalTaka: null,
        orderedAt: '2027-01-15T06:00:00Z',
        visitFrom: null,
        visitTo: null,
        payBy: null,
        answerBy: '2027-01-16T06:00:00Z',
        moneyBack: null,
    },
    refunds: [],
    lines: [],
    history: [],
    address: null,
    visitor: null,
    checkedUntil: null,
    reports: [],
    payPageUrl: null,
    cancelUrl: '/app/orders/o1/cancel',
    listUrl: '/app/orders',
};

beforeEach(() => setPageProps({}));

describe('an order that waits for its partner', () => {
    it('speaks of no money before anything was paid', () => {
        renderKit(<Order {...page} />);

        expect(
            screen.getByText(
                'The partner answers until 16/01/2027 12:00 pm. If not, the order ends. You have not paid anything.',
            ),
        ).toBeVisible();
        expect(screen.queryByText(/what you paid comes back/)).toBeNull();
    });

    it('says that the money comes back when it was paid', () => {
        renderKit(
            <Order
                {...page}
                order={{
                    ...page.order,
                    kind: 'lab_home_collection',
                    totalTaka: 1000,
                }}
            />,
        );

        expect(screen.getByText(/what you paid comes back/)).toBeVisible();
    });
});
