// AD-12, the tab "fees" (plan-WP-11 decisions 29, 30): what a patient pays, the talk about the fee and
// only the buttons the server gave an address for.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import {
    GENERAL,
    doctorPage,
    feeRow,
    feesTab,
    offerStep,
    talk,
} from '@/kit/test/fee-fixtures';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import FeesTab from './fees';

// A vi.fn() of the test setup: no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router).post;
const button = (key: string, values = {}) =>
    screen.getByRole('button', { name: w('en', key, values) });

/** The doctor asked for 900 and staff have to answer. */
const asked = {
    ...feesTab,
    threads: [
        {
            ...talk,
            steps: [
                offerStep({
                    madeBy: 'doctor',
                    feeTaka: 900,
                    appliesFrom: null,
                    note: 'My evening price',
                }),
            ],
        },
    ],
    actions: {
        ...feesTab.actions,
        answerOffer: {
            url: '/admin/doctors/d-1/fee-offers/o-1/answer',
            stepUp: true,
        },
        withdrawOffer: null,
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctors/d-1');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the tab, %s',
    (_name, look) => {
        it('has words for everything and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <FeesTab data={asked} page={doctorPage()} />,
                { locale: look.locale },
            );

            expect(container.textContent).not.toMatch(/fees\.[a-z]/);
            await expectNoAxeViolations(container);
        });
    },
);

it('shows the own fee, and where there is none the one of the speciality, named as such', () => {
    renderKit(<FeesTab data={feesTab} page={doctorPage()} />);
    const table = within(screen.getByRole('table'));

    expect(table.getByText('2,500৳')).toBeVisible();
    expect(table.queryByText('1,500৳')).toBeNull();
    expect(table.getByText('1,100৳')).toBeVisible();
    expect(
        table.getAllByText(w('en', 'fees.table.of_speciality')),
    ).toHaveLength(1);
});

it('sets a fee in the speciality it was asked for', async () => {
    renderKit(<FeesTab data={feesTab} page={doctorPage()} />);
    await userEvent.click(button('fees.set_of', { name: 'Heart' }));
    await userEvent.type(
        screen.getByLabelText(like('en', 'fees.field.amount')),
        '700',
    );
    await userEvent.type(
        screen.getByLabelText(like('en', 'admin_common.reason.label')),
        'Agreed',
    );
    await userEvent.click(button('fees.save'));

    expect(post.mock.calls[0].slice(0, 2)).toEqual([
        '/admin/doctors/d-1/fees',
        {
            speciality_id: 's-heart',
            booking_kind: 'scheduled',
            mode: 'video',
            fee_taka: 700,
            reason: 'Agreed',
        },
    ]);
});

it('shows a waiting fee of a speciality the doctor no longer has: said in words, to withdraw, never to set', async () => {
    const url = '/admin/doctors/d-1/fees/f-lost';
    renderKit(
        <FeesTab
            data={{
                ...feesTab,
                specialities: [
                    ...feesTab.specialities,
                    {
                        id: 's-gp',
                        name: GENERAL,
                        isPrimary: false,
                        isCurrent: false,
                        ownFees: [
                            feeRow({
                                id: 'f-lost',
                                feeTaka: 900,
                                validFrom: '2027-01-31T18:00:00Z',
                                isFuture: true,
                                withdraw: { url, stepUp: true },
                            }),
                        ],
                        specialityFees: [],
                    },
                ],
            }}
            page={doctorPage()}
        />,
    );

    expect(screen.getAllByText(w('en', 'fees.doctor.not_theirs'))).toHaveLength(
        1,
    );
    expect(
        screen.queryByRole('button', {
            name: w('en', 'fees.set_of', { name: 'General practice' }),
        }),
    ).toBeNull();
    expect(button('fees.set_of', { name: 'Heart' })).toBeVisible();

    await userEvent.click(
        screen.getByRole('button', { name: /^Withdraw the waiting fee/ }),
    );
    const dialog = within(screen.getByRole('alertdialog'));
    await userEvent.type(dialog.getByRole('textbox'), 'Not theirs any more');
    await userEvent.click(
        dialog.getByRole('button', { name: w('en', 'fees.withdraw') }),
    );
    expect(vi.mocked(router).visit.mock.calls[0]).toEqual([
        url,
        expect.objectContaining({
            method: 'delete',
            data: { reason: 'Not theirs any more' },
        }),
    ]);
});

it('has no button the server gave no address for', () => {
    renderKit(
        <FeesTab
            data={{
                ...feesTab,
                actions: {
                    setFee: null,
                    makeOffer: null,
                    answerOffer: null,
                    withdrawOffer: null,
                },
            }}
            page={doctorPage('applied')}
        />,
    );

    expect(screen.queryAllByRole('button')).toEqual([]);
});

it('takes the own offer back with a reason', async () => {
    renderKit(<FeesTab data={feesTab} page={doctorPage()} />);
    expect(
        screen.queryByRole('button', { name: w('en', 'fees.offers.decline') }),
    ).toBeNull();
    await userEvent.click(button('fees.offers.withdraw'));
    const dialog = within(screen.getByRole('alertdialog'));
    await userEvent.type(dialog.getByRole('textbox'), 'Wrong amount');
    await userEvent.click(
        dialog.getByRole('button', { name: w('en', 'fees.offers.withdraw') }),
    );

    expect(vi.mocked(router).visit.mock.calls[0]).toEqual([
        '/admin/doctors/d-1/fee-offers/o-1',
        expect.objectContaining({
            method: 'delete',
            data: { reason: 'Wrong amount' },
        }),
    ]);
});

it('makes an offer: the note is for the doctor, the reason for the audit log, the day is needed', async () => {
    renderKit(
        <FeesTab
            data={{
                ...feesTab,
                threads: [],
                actions: {
                    ...feesTab.actions,
                    makeOffer: {
                        url: '/admin/doctors/d-1/fee-offers',
                        stepUp: true,
                    },
                    withdrawOffer: null,
                },
            }}
            page={doctorPage()}
        />,
    );
    await userEvent.click(button('fees.offers.make'));
    await userEvent.type(
        screen.getByLabelText(like('en', 'fees.field.amount')),
        '650',
    );
    await userEvent.type(
        screen.getByLabelText(like('en', 'fees.field.note_doctor')),
        'For evenings',
    );
    await userEvent.type(
        screen.getByLabelText(like('en', 'admin_common.reason.label')),
        'Asked by phone',
    );
    const send = button('fees.offers.send');
    expect(send).toBeDisabled();
    await userEvent.type(
        screen.getByLabelText(like('en', 'fees.field.day')),
        '01/02/2027',
    );
    await userEvent.click(send);

    expect(post.mock.calls[0][1]).toEqual({
        mode: 'video',
        fee_taka: 650,
        applies_from: '2027-02-01',
        note: 'For evenings',
        reason: 'Asked by phone',
    });
});

describe('the answer to the doctor', () => {
    it('is a yes with a reason, and says that the doctor reads the reason of a no', async () => {
        renderKit(<FeesTab data={asked} page={doctorPage()} />);
        await userEvent.click(button('fees.offers.accept', { amount: '900৳' }));
        let dialog = within(screen.getByRole('alertdialog'));
        await userEvent.type(
            dialog.getByLabelText(like('en', 'feedback.confirm.reason_label')),
            'Fair',
        );
        await userEvent.click(
            dialog.getByRole('button', {
                name: w('en', 'fees.offers.accept_now'),
            }),
        );
        expect(post.mock.calls[0].slice(0, 2)).toEqual([
            '/admin/doctors/d-1/fee-offers/o-1/answer',
            { answer: 'accept', reason: 'Fair' },
        ]);
        const options = post.mock.calls[0][2];
        options?.onError?.({ form: 'Look at the page again.' });
        options?.onFinish?.({} as never);
        expect(
            await dialog.findByText('Look at the page again.'),
        ).toBeVisible();
        await userEvent.click(dialog.getByRole('button', { name: 'Cancel' }));

        await userEvent.click(button('fees.offers.decline'));
        dialog = within(screen.getByRole('alertdialog'));
        expect(dialog.queryByText('Look at the page again.')).toBeNull();
        expect(
            dialog.getByLabelText(like('en', 'fees.field.reason_doctor')),
        ).toHaveValue('');
    });

    it('can be no yes while the doctor is not approved', () => {
        renderKit(<FeesTab data={asked} page={doctorPage('applied')} />);

        expect(button('fees.offers.accept', { amount: '900৳' })).toBeDisabled();
        expect(
            screen.getByText(w('en', 'fees.offers.after_approval.admin')),
        ).toBeVisible();
        expect(button('fees.offers.counter')).toBeEnabled();
    });
});
