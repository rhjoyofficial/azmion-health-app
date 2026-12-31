// An order of medicines on the page of a pharmacy (AD-63, plan-WP-22 decisions 3, 4 and 11).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { PartnerOrderPage } from '@/types/service-pages';
import PartnerOrder from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const say = (key: string) => w('en', `partner_desk.${key}`);

const AT = '/admin/partner/orders/o1';
const line = {
    id: 'l1',
    name: 'NAPA 500 mg',
    contents: 'PARACETAMOL 500 mg',
    dose: '1 tablet, morning and night, 5 days',
    most: 10,
    isAvailable: null,
    pieces: null,
    taka: null,
} as const;
const page: PartnerOrderPage = {
    order: {
        id: 'o1',
        number: 'SO-2027-000001',
        kind: 'medicine',
        status: 'requested',
        step: null,
        sentAt: '2027-01-15T06:00:00Z',
        visitFrom: null,
        visitTo: null,
        answerBy: '2027-01-16T06:00:00Z',
    },
    patient: { name: 'Rahima Begum', age: 36, sex: 'female' },
    contact: {
        phone: '+8801711000111',
        address: 'House 7',
        area: 'Savar, Dhaka',
    },
    medicine: {
        doctor: 'Dr. Karim',
        bmdc: 'A-12345',
        date: '2027-01-15',
        isValid: true,
        deliveredOn: null,
        totalTaka: null,
        payBy: null,
        lines: [
            line,
            { ...line, id: 'l2', name: 'COUGH SYRUP', most: null },
            { ...line, id: 'l3', name: 'MOXACIL 250 mg' },
        ],
    },
    lines: [],
    shareTaka: null,
    history: [
        {
            at: '2027-01-15T06:00:00Z',
            status: 'requested',
            step: null,
            note: 'sent_to_pharmacy',
        },
    ],
    visitor: null,
    reasons: ['no_time'],
    reports: [],
    withdrawReasons: [],
    actions: {
        accept: null,
        decline: `${AT}/decline`,
        visitor: null,
        sample: null,
        report: null,
        offer: `${AT}/offer`,
        packed: null,
        onTheWay: null,
        complete: null,
    },
    listUrl: '/admin/partner/orders',
};

beforeEach(() => {
    setPageProps({});
    post.mockClear();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the page in %s',
    (_name, look) => {
        it('has nothing against a screen reader', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<PartnerOrder {...page} />, {
                locale: look.locale,
            });

            await expectNoAxeViolations(container);
        });
    },
);

it('sends one answer for each medicine, and only when all are answered', async () => {
    const user = userEvent.setup();
    renderKit(<PartnerOrder {...page} />);
    const send = () => screen.getByRole('button', { name: say('offer') });
    const about = (name: string) =>
        within(
            screen
                .getByText(name, { selector: 'p' })
                .closest('li') as HTMLElement,
        );
    const has = (name: string, word: 'yes' | 'no') =>
        user.click(
            about(name).getByRole('radio', { name: say(`has.${word}`) }),
        );
    const price = (name: string, taka: string) =>
        user.type(about(name).getByLabelText(new RegExp(say('price'))), taka);

    await has('NAPA 500 mg', 'yes');
    await price('NAPA 500 mg', '120');
    await has('COUGH SYRUP', 'yes');
    expect(
        about('COUGH SYRUP').queryByLabelText(new RegExp(say('pieces'))),
    ).toBeNull();
    await price('COUGH SYRUP', '50');
    expect(send()).toBeDisabled();
    await has('MOXACIL 250 mg', 'no');
    await user.click(send());

    expect(post.mock.lastCall?.slice(0, 2)).toEqual([
        `${AT}/offer`,
        {
            lines: [
                { id: 'l1', has: true, pieces: 10, taka: 120 },
                { id: 'l2', has: true, pieces: null, taka: 50 },
                { id: 'l3', has: false, pieces: null, taka: null },
            ],
        },
    ]);
});

it('lets nobody send more than the doctor wrote', async () => {
    const user = userEvent.setup();
    renderKit(
        <PartnerOrder
            {...page}
            medicine={{ ...page.medicine!, lines: [line] }}
        />,
    );
    await user.click(screen.getByRole('radio', { name: say('has.yes') }));
    await user.type(screen.getByLabelText(new RegExp(say('price'))), '120');
    const pieces = screen.getByLabelText(new RegExp(say('pieces')));
    await user.clear(pieces);
    await user.type(pieces, '11');

    expect(screen.getByRole('button', { name: say('offer') })).toBeDisabled();
});

it('says that nothing may be sent when the prescription has ended', () => {
    renderKit(
        <PartnerOrder
            {...page}
            medicine={{ ...page.medicine!, isValid: false }}
        />,
    );

    expect(screen.getByText(say('medicine_stopped'))).toBeVisible();
    expect(screen.queryByRole('button', { name: say('offer') })).toBeNull();
});

it('shows neither the patient nor the medicines after the end', () => {
    renderKit(
        <PartnerOrder
            {...page}
            order={{ ...page.order, status: 'completed', answerBy: null }}
            patient={null}
            contact={null}
            medicine={null}
            actions={{ ...page.actions, offer: null, decline: null }}
        />,
    );

    expect(screen.getByText(say('medicine_gone'))).toBeVisible();
    expect(screen.queryByText('Rahima Begum')).toBeNull();
    expect(screen.queryByText('NAPA 500 mg')).toBeNull();
});
