// The finance pages about the money of doctors (plan-WP-13 decisions 38 to 40): what stands there and what a
// press sends.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { requestJson } from '@/kit/admin/request-json';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import Batch from './batch';
import Batches from './batches';
import MoneyHome from './index';
import {
    agreed,
    agreedToo,
    batch,
    batches,
    draft,
    gone,
    goneToo,
    stopped,
    toPay,
    wanted,
    wasPaid,
    withdrawals,
} from './payout-samples';
import { asked, home } from './samples';
import Withdrawals from './withdrawals';

vi.mock('@/kit/admin/request-json', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/kit/admin/request-json')>()),
    requestJson: vi.fn(),
}));

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const NOTE = 'Spoke to the doctor today.';
const sent = () => post.mock.lastCall?.slice(0, 2);
const press = (
    name: string,
    inside: Pick<typeof screen, 'getByRole'> = screen,
) => userEvent.click(inside.getByRole('button', { name }));
const dialog = () => within(screen.getByRole('alertdialog'));
const say = (key: string, name = wanted.doctorName) =>
    w('en', `money_office.${key}`, { name });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/money/withdrawals', {
        permissions: [
            'payments.ledger.read',
            'payments.withdrawals.decide',
            'payments.payout_runs.create',
        ],
    });
});

const nobody = { rows: [], hasMore: false };
const pages: Record<string, ReactElement> = {
    'the requests': <Withdrawals {...withdrawals} />,
    'no requests': (
        <Withdrawals
            {...withdrawals}
            requests={{ ...withdrawals.requests, data: [] }}
            approved={nobody}
            holds={nobody}
            left={nobody}
        />
    ),
    'the batches': <Batches {...batches} />,
    'a draft': <Batch {...draft} />,
    'an approved batch': <Batch {...batch} />,
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'payouts, %s',
    (_name, { locale, theme }) => {
        it.each(Object.keys(pages))(
            '%s has words for everything and is axe clean',
            async (name) => {
                applyTheme(theme);
                const { container } = renderKit(pages[name], { locale });

                expect(container.textContent).not.toMatch(
                    /money_office\.[a-z]/,
                );
                await expectNoAxeViolations(container);
            },
        );
    },
);

describe('a request', () => {
    it('is agreed to after one more look at the name and the account', async () => {
        renderKit(<Withdrawals {...withdrawals} />);
        await press(say('withdrawals.agree_to'));
        expect(dialog().getByText('Shirin Akter')).toBeInTheDocument();
        await press(say('step.agree.button'), dialog());

        expect(sent()).toEqual([wanted.decideUrl, { agrees: true }]);
    });

    it('is sent back with the words for the doctor', async () => {
        renderKit(<Withdrawals {...withdrawals} approved={nobody} />);
        await press(say('withdrawals.refuse_to'));
        await userEvent.type(dialog().getByRole('textbox'), NOTE);
        await press(say('step.refuse.button'), dialog());

        expect(sent()).toEqual([
            wanted.decideUrl,
            { agrees: false, note: NOTE },
        ]);
    });
});

describe('the next batch', () => {
    it('takes what may be paid, without those that were unticked', async () => {
        renderKit(<Withdrawals {...withdrawals} />);
        const boxes = screen.getAllByRole('checkbox');
        // The third one has a new account.
        expect(boxes).toHaveLength(2);
        await press(w('en', 'money_office.withdrawals.make_batch'));
        await press(w('en', 'money_office.withdrawals.make_batch'), dialog());
        expect(sent()).toEqual([
            withdrawals.batchUrl,
            {
                request_ids: [agreed.id, agreedToo.id],
                scheduled_for: '2027-01-15',
            },
        ]);
    });

    it('is not made of nothing', async () => {
        renderKit(<Withdrawals {...withdrawals} />);
        for (const box of screen.getAllByRole('checkbox')) {
            await userEvent.click(box);
        }

        expect(
            screen.getByRole('button', {
                name: w('en', 'money_office.withdrawals.make_batch'),
            }),
        ).toBeDisabled();
        expect(screen.getByText(say('withdrawals.choose_one'))).toBeVisible();
    });

    it('says what is wrong with a day that is over, and with no day', async () => {
        renderKit(<Withdrawals {...withdrawals} />);
        const day = screen.getByRole('textbox', {
            name: new RegExp(`^${say('withdrawals.day')}`),
        });
        expect(day).not.toHaveAccessibleDescription();
        await userEvent.clear(day);
        expect(day).toHaveAccessibleDescription(/\S/);
        await userEvent.type(day, '14/01/2027');

        expect(day).toHaveAccessibleDescription(
            /Choose 15\/01\/2027 or a later date\./,
        );
        expect(
            screen.getByRole('button', { name: say('withdrawals.make_batch') }),
        ).toBeDisabled();
    });

    it('is not offered to whoever may not make one', () => {
        renderKit(<Withdrawals {...withdrawals} batchUrl={null} />);

        expect(screen.queryByRole('checkbox')).toBeNull();
    });
});

it('asks to let stopped payouts go on, with how it was made sure', async () => {
    renderKit(<Withdrawals {...withdrawals} />);
    await press(say('holds.lift_of', stopped.doctorName));
    await userEvent.type(dialog().getByRole('textbox'), NOTE);
    await press(say('step.lift.button'), dialog());

    expect(sent()).toEqual([stopped.liftUrl, { note: NOTE }]);
});

it('asks for the last payout of a doctor who has left', async () => {
    renderKit(<Withdrawals {...withdrawals} />);
    expect(
        screen.queryByRole('button', {
            name: say('left.pay_of', goneToo.doctorName),
        }),
    ).toBeNull();
    await press(say('left.pay_of', gone.doctorName));
    await userEvent.type(dialog().getByRole('textbox'), NOTE);
    await press(say('left.pay'), dialog());

    expect(sent()).toEqual([gone.askUrl, { note: NOTE }]);
});

describe('another account for a doctor who has left', () => {
    const type = (label: string, words: string) =>
        userEvent.type(
            dialog().getByRole('textbox', { name: new RegExp(`^${label}`) }),
            words,
        );
    const word = (key: string) => w('en', `money_office.left_account.${key}`);

    it('sends the bank account and how it was made sure', async () => {
        renderKit(<Withdrawals {...withdrawals} />);
        expect(
            screen.queryByRole('button', {
                name: say('left_account.change_of', goneToo.doctorName),
            }),
        ).toBeNull();
        await press(say('left_account.change_of', gone.doctorName));
        await type(word('holder'), 'Dr Anwara Begum');
        await type(word('bank_name'), 'Other Bank');
        await type(word('branch'), 'Mirpur');
        await type(word('number'), '9999988888777');
        await type(word('note'), NOTE);
        await press(word('ask'), dialog());

        expect(sent()).toEqual([
            gone.changeAccountUrl,
            {
                method: 'bank',
                holder: 'Dr Anwara Begum',
                provider: 'Other Bank',
                branch: 'Mirpur',
                number: '9999988888777',
                note: NOTE,
            },
        ]);
    });

    it('says why another account cannot be typed now', () => {
        renderKit(
            <Withdrawals
                {...withdrawals}
                left={{
                    rows: [
                        {
                            ...gone,
                            changeAccountUrl: null,
                            accountProblem: 'left_account_phone_new',
                        },
                    ],
                    hasMore: false,
                }}
            />,
        );
        expect(
            screen.getByText(
                w('en', 'money_office.account_problem.left_account_phone_new'),
            ),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', {
                name: say('left_account.change_of', gone.doctorName),
            }),
        ).toBeNull();
    });

    it('sends a bKash number without a branch', async () => {
        renderKit(<Withdrawals {...withdrawals} />);
        await press(say('left_account.change_of', gone.doctorName));
        await userEvent.click(
            dialog().getByRole('radio', { name: word('mfs') }),
        );
        await userEvent.click(
            dialog().getByRole('radio', {
                name: w('en', 'money_office.account.bkash'),
            }),
        );
        await type(word('holder'), 'Dr Anwara Begum');
        await type(word('mobile'), '01711000000');
        await type(word('note'), NOTE);
        await press(word('ask'), dialog());

        expect(sent()?.[1]).toEqual({
            method: 'mfs',
            holder: 'Dr Anwara Begum',
            provider: 'bkash',
            number: '01711000000',
            note: NOTE,
        });
    });
});

describe('the first page of finance', () => {
    it('shows the whole number of a changed account only when the second person asks for it', async () => {
        vi.mocked(requestJson).mockResolvedValueOnce({
            ok: true,
            status: 200,
            data: { ...agreed.account, number: '9999988888777' },
        });
        const row = {
            ...asked,
            id: 'a-9',
            asks: 'left_account' as const,
            amountTaka: null,
            whose: gone.doctorName,
            account: agreed.account,
            accountUrl: '/admin/money/approvals/a-9/account',
        };
        renderKit(
            <MoneyHome {...home} waiting={{ rows: [row], hasMore: false }} />,
        );
        expect(screen.queryByText('9999988888777')).toBeNull();
        await press(say('batch.show_number_of', gone.doctorName));

        expect(await screen.findByText('9999988888777')).toBeInTheDocument();
        expect(vi.mocked(requestJson).mock.lastCall).toEqual([row.accountUrl]);
    });
});

describe('a batch', () => {
    it('shows the whole number only when somebody asks for it, one at a time', async () => {
        vi.mocked(requestJson).mockResolvedValueOnce({
            ok: true,
            status: 200,
            data: { ...toPay.account, number: '1234567890123' },
        });
        renderKit(<Batch {...batch} />);
        expect(screen.queryByText('1234567890123')).toBeNull();
        await press(say('batch.show_number_of', toPay.doctorName));

        expect(await screen.findByText('1234567890123')).toBeInTheDocument();
        expect(vi.mocked(requestJson).mock.lastCall).toEqual([
            toPay.accountUrl,
        ]);
    });

    it('says what happened to the doctor before the number can be asked for', () => {
        renderKit(<Batch {...batch} />);
        const button = screen.getByRole('button', {
            name: say('batch.show_number_of', toPay.doctorName),
        });
        for (const notice of toPay.notices) {
            const words = screen.getByText(
                w('en', `money_office.item_notice.${notice}`),
            );
            expect(
                words.compareDocumentPosition(button) &
                    Node.DOCUMENT_POSITION_FOLLOWING,
            ).toBeTruthy();
        }
    });

    it('saves the list for the bank as a file, and says so', async () => {
        const saved: Blob[] = [];
        vi.stubGlobal(
            'URL',
            Object.assign(URL, {
                createObjectURL: (file: Blob) => {
                    saved.push(file);

                    return 'blob:list';
                },
                revokeObjectURL: () => undefined,
            }),
        );
        const click = vi
            .spyOn(HTMLAnchorElement.prototype, 'click')
            .mockImplementation(() => undefined);
        vi.mocked(requestJson).mockResolvedValueOnce({
            ok: true,
            status: 200,
            data: {
                name: 'bank-list.csv',
                mime: 'text/csv',
                content: btoa('1,Dr Test'),
            },
        });
        renderKit(<Batch {...batch} />);
        await press(w('en', 'money_office.bank_list.csv'));

        expect(
            await screen.findByText(w('en', 'money_office.bank_list.done')),
        ).toBeInTheDocument();
        expect(vi.mocked(requestJson).mock.lastCall).toEqual([
            `${batch.bankListUrl}/csv`,
        ]);
        expect(await saved[0]?.text()).toBe('1,Dr Test');
        expect(click).toHaveBeenCalledTimes(1);
        click.mockRestore();
    });

    it('offers no list for the bank to whoever may not have it', () => {
        renderKit(<Batch {...draft} />);

        expect(
            screen.queryByText(w('en', 'money_office.bank_list.title')),
        ).toBeNull();
    });

    it('says when the number could not be loaded', async () => {
        vi.mocked(requestJson).mockResolvedValueOnce({
            ok: false,
            status: 500,
            errors: {},
            code: null,
            message: null,
        });
        renderKit(<Batch {...batch} />);
        await press(say('batch.show_number_of', toPay.doctorName));

        expect(
            await screen.findByText(
                w('en', 'money_office.account.number_failed'),
            ),
        ).toBeInTheDocument();
    });

    it('is approved and dropped after one more question', async () => {
        renderKit(<Batch {...draft} />);
        await press(say('batch.approve'));
        await press(say('batch.approve'), dialog());

        expect(sent()).toEqual([draft.approveUrl, {}]);
    });

    it('marks a line as sent with its number, never without', async () => {
        renderKit(<Batch {...batch} />);
        await press(say('way.paid.button_of', toPay.doctorName));
        await press(say('way.paid.button'), dialog());
        expect(post).not.toHaveBeenCalled();
        await userEvent.type(dialog().getByRole('textbox'), ' BANK-9 ');
        await press(say('way.paid.button'), dialog());

        expect(sent()).toEqual([toPay.paidUrl, { reference: 'BANK-9' }]);
    });

    it('says that money came back, with what the bank says', async () => {
        renderKit(<Batch {...batch} />);
        await press(say('way.returned.button_of', wasPaid.doctorName));
        await userEvent.type(dialog().getByRole('textbox'), NOTE);
        await press(say('way.returned.button'), dialog());

        expect(sent()).toEqual([wasPaid.returnedUrl, { note: NOTE }]);
    });

    it('says at the line that a second person is asked, and has no button for it then', () => {
        renderKit(
            <Batch
                {...batch}
                items={[
                    {
                        ...wasPaid,
                        returnedUrl: null,
                        waitsSince: '2027-01-17T06:00:00Z',
                    },
                ]}
            />,
        );

        expect(
            screen.getByText(/^Waits for a second person since 17\/01\/2027/),
        ).toBeVisible();
        expect(
            screen.queryByRole('button', {
                name: say('way.returned.button_of', wasPaid.doctorName),
            }),
        ).toBeNull();
    });
});
