// AD-15, one booking (plan-WP-12 decisions 28 to 31 and 46, group D): what stands there, and the cancel
// for a patient: what it sends, that two presses are one, and that a refusal loses no word.
import { router } from '@inertiajs/react';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { toast } from '@/kit/feedback/toast';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import OfficeBooking from './show';
import { onePage } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const on = vi.mocked(router.on);
const REASON = 'The patient asked on the phone';

type Options = {
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
    onHttpException?: (response: { status: number }) => unknown;
    onNetworkError?: () => unknown;
    headers?: Record<string, string>;
};
const sent = () => {
    const [url, data, options] = post.mock.lastCall ?? [];

    return { url, data, options: options as unknown as Options };
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/bookings/b-2');
});

const openCancel = async () => {
    await userEvent.click(
        screen.getByRole('button', { name: 'Cancel for the patient' }),
    );

    return within(screen.getByRole('alertdialog'));
};

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'AD-15 one booking, %s',
    (_name, { locale, theme }) => {
        it('shows the booking and the dialog, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<OfficeBooking {...onePage} />, {
                locale,
            });
            await expectNoAxeViolations(container);
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, 'booking_office.cancel.open'),
                }),
            );
            await expectNoAxeViolations(screen.getByRole('alertdialog'));
        });
    },
);

describe('AD-15, what stands on the page', () => {
    it('names who did a step, the time before, and goes back to the day', () => {
        renderKit(<OfficeBooking {...onePage} />);

        expect(screen.getByText(/, Rafiq Hasan$/)).toBeInTheDocument();
        expect(
            screen.getByText(/The doctor could not come\./),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'All bookings' }),
        ).toHaveAttribute('href', onePage.listUrl);
    });

    it.each([
        ['not_yet', null, 'How much goes back is not worked out yet'],
        ['second_person', null, 'Waits for a second person'],
        ['on_its_way', 250, 'On its way'],
        ['given_back', 250, 'Given back'],
        ['nothing', 0, 'Nothing goes back'],
    ] as const)(
        'says where the money is, and a sum only when it is sure (%s)',
        (state, taka, line) => {
            renderKit(
                <OfficeBooking
                    {...onePage}
                    cancel={null}
                    refund={{
                        state,
                        taka,
                        walletTaka: 0,
                        nettedTaka: 0,
                        reason: 'office_cancel',
                        decidedAt: '2027-01-16T06:00:00Z',
                    }}
                />,
            );

            const said = screen.getByText(line);
            expect(said).toBeInTheDocument();
            const card = said.parentElement!;
            expect(card.textContent?.includes('৳')).toBe(taka !== null);
        },
    );

    it('shows what is owed and why, and no button when it is over', () => {
        renderKit(
            <OfficeBooking
                {...onePage}
                cancel={null}
                cancelReason={REASON}
                refund={{
                    state: 'on_its_way',
                    taka: 500,
                    walletTaka: 200,
                    nettedTaka: 40,
                    reason: 'office_cancel',
                    decidedAt: '2027-01-16T06:00:00Z',
                }}
            />,
        );

        const said = screen.getByText('On its way').parentElement;
        expect(said).toHaveTextContent('500');
        expect(screen.getByText(/200.*into the wallet/)).toBeInTheDocument();
        expect(screen.getByText(/40.*open amount/)).toBeInTheDocument();
        expect(screen.getByText(REASON)).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Cancel for the patient' }),
        ).toBeNull();
    });
});

describe('AD-15, the cancel', () => {
    it('sends the share that was shown, the reason and the version, once', async () => {
        renderKit(<OfficeBooking {...onePage} />);
        const dialog = await openCancel();

        expect(
            dialog.getByRole('radio', { name: /By the rule: .*250/ }),
        ).toBeChecked();
        await userEvent.type(dialog.getByRole('textbox'), REASON);
        const confirm = dialog.getByRole('button', {
            name: /Cancel the booking/,
        });
        await userEvent.click(confirm);
        await userEvent.click(confirm);

        expect(post).toHaveBeenCalledTimes(1);
        expect(sent().url).toBe('/admin/bookings/b-2/cancel');
        expect(sent().data).toEqual({
            gives: 'rule',
            share_bp: 5000,
            reason: REASON,
            version: '"v1"',
        });
    });

    it('gives everything back when the office chooses it', async () => {
        renderKit(<OfficeBooking {...onePage} />);
        const dialog = await openCancel();
        await userEvent.click(
            dialog.getByRole('radio', { name: /Everything: .*500/ }),
        );
        await userEvent.type(dialog.getByRole('textbox'), REASON);
        await userEvent.click(
            dialog.getByRole('button', { name: /Cancel the booking/ }),
        );

        expect(sent().data).toMatchObject({ gives: 'all', share_bp: 5000 });
    });

    it('sends nothing without a reason', async () => {
        renderKit(<OfficeBooking {...onePage} />);
        const dialog = await openCancel();
        await userEvent.type(dialog.getByRole('textbox'), 'short');
        await userEvent.click(
            dialog.getByRole('button', { name: /Cancel the booking/ }),
        );

        expect(post).not.toHaveBeenCalled();
    });

    it('stays open with the words when it is refused, and says why inside', async () => {
        const { rerender } = renderKit(<OfficeBooking {...onePage} />);
        const dialog = await openCancel();
        await userEvent.type(dialog.getByRole('textbox'), REASON);
        await userEvent.click(
            dialog.getByRole('button', { name: /Cancel the booking/ }),
        );
        setAdminPage('/admin/bookings/b-2', {
            errors: { form: 'What the patient gets back has changed.' },
        });
        act(() => {
            sent().options.onError?.({ form: 'changed' });
            sent().options.onFinish?.();
        });
        rerender(<OfficeBooking {...onePage} />);

        expect(
            dialog.getByText('What the patient gets back has changed.'),
        ).toBeInTheDocument();
        expect(dialog.getByRole('textbox')).toHaveValue(REASON);
    });

    // WALK-W12A-2, finding A: the reason that was typed stays. WALK-W12A-3, 8: and the window goes on saying why nothing happened; a
    // message beside it goes away by itself.
    it.each([
        ['the server fails', 'server_failed'],
        ['the line dies', 'line_dead'],
    ])(
        'stays open with the words when %s, and says so in the window',
        async (_how, words) => {
            const error = vi.spyOn(toast, 'error').mockReturnValue('id');
            const says = w('en', `booking_office.${words}`);
            const press = () =>
                userEvent.click(
                    dialog.getByRole('button', { name: /Cancel the booking/ }),
                );
            renderKit(<OfficeBooking {...onePage} />);
            const dialog = await openCancel();
            await userEvent.type(dialog.getByRole('textbox'), REASON);
            await press();
            const { options } = sent();
            act(() => {
                expect(
                    words === 'line_dead'
                        ? options.onNetworkError?.()
                        : options.onHttpException?.({ status: 500 }),
                ).toBe(false);
                options.onFinish?.();
            });

            expect(dialog.getByRole('status')).toHaveTextContent(says);
            expect(dialog.getByRole('textbox')).toHaveValue(REASON);
            expect(error).not.toHaveBeenCalled();
            await expectNoAxeViolations();

            // A new try is not failed yet.
            await press();
            expect(dialog.queryByText(says)).toBeNull();
            // A used-up limit has its own words for the whole app.
            expect(
                sent().options.onHttpException?.({ status: 429 }),
            ).toBeUndefined();
        },
    );

    it('opens again without the failure of an earlier time', async () => {
        renderKit(<OfficeBooking {...onePage} />);
        const dialog = await openCancel();
        await userEvent.type(dialog.getByRole('textbox'), REASON);
        await userEvent.click(
            dialog.getByRole('button', { name: /Cancel the booking/ }),
        );
        act(() => {
            sent().options.onHttpException?.({ status: 500 });
            sent().options.onFinish?.();
        });
        await userEvent.keyboard('{Escape}');

        expect((await openCancel()).queryByRole('alert')).toBeNull();
    });

    it.each([
        [null, null, /If nobody has paid yet/],
        [10000, 500, /all of it back: .*500/],
    ] as const)(
        'asks for no choice when there is none (%s)',
        async (ruleBp, ruleTaka, line) => {
            renderKit(
                <OfficeBooking
                    {...onePage}
                    cancel={{ url: '/x', ruleBp, ruleTaka }}
                />,
            );
            const dialog = await openCancel();

            expect(dialog.queryByRole('radio')).toBeNull();
            expect(dialog.getByText(line)).toBeInTheDocument();
        },
    );
});

// The frame says it, once and where the write was sent from (kit/feedback/failed-writes.ts).
describe('support writes down that the patient wants money back', () => {
    const URL = '/admin/money/checkouts/c-1/refund-request';
    const NO = 'A request for this payment is open already.';
    const opened = <OfficeBooking {...onePage} askRefundUrl={URL} />;
    /** Another tab, the patient in the app, or this press: the page comes back without the button. */
    const closed = <OfficeBooking {...onePage} askRefundUrl={null} />;
    const button = () =>
        screen.queryByRole('button', {
            name: w('en', 'money_office.ask.open'),
        });
    const press = async () => {
        await userEvent.click(button()!);
        const dialog = within(screen.getByRole('alertdialog'));
        await userEvent.type(dialog.getByRole('textbox'), REASON);
        await userEvent.click(
            dialog.getByRole('button', {
                name: w('en', 'money_office.ask.send'),
            }),
        );
        expect(sent().url).toBe(URL);
    };

    it('says on the page why nothing was written when somebody was quicker', async () => {
        const { rerender } = renderKit(opened);
        await press();
        setAdminPage('/admin/bookings/b-2', { errors: { ask: NO } });
        act(() => {
            sent().options.onError?.({ ask: NO });
            sent().options.onFinish?.();
        });
        rerender(closed);

        expect(button()).toBeNull();
        expect(screen.queryByRole('alertdialog')).toBeNull();
        // Once: the line at the top of the page is for the cancel.
        const words = await screen.findByText(NO);
        expect(words).toBeInTheDocument();
        await waitFor(() => {
            expect(document.activeElement).not.toBe(document.body);
            expect(document.activeElement).toContainElement(words);
        });
        // It is no word of the cancel.
        const cancel = await openCancel();
        expect(cancel.queryByText(NO)).toBeNull();
    });

    it('goes on saying that it was sent, where the button stood', async () => {
        const { rerender } = renderKit(opened);
        await press();
        act(() => {
            sent().options.onSuccess?.({ props: {} });
            sent().options.onFinish?.();
        });
        rerender(closed);

        expect(button()).toBeNull();
        expect(
            await screen.findByText(w('en', 'money_office.ask.sent')),
        ).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('does not open the window again by itself when the button comes back', async () => {
        const { rerender } = renderKit(opened);
        await userEvent.click(button()!);
        rerender(closed);
        rerender(opened);

        expect(button()).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});

it('leaves a dead line to the frame of the page: no second message', () => {
    const error = vi.spyOn(toast, 'error').mockReturnValue('id');
    renderKit(<OfficeBooking {...onePage} />);
    const heard = on.mock.calls.filter(
        ([name]) => String(name) === 'networkError',
    );
    const preventDefault = vi.fn();
    heard.forEach(([, listener]) =>
        (listener as unknown as (event: unknown) => void)({
            preventDefault,
            detail: { error: new Error('offline') },
        }),
    );

    expect(preventDefault).toHaveBeenCalledTimes(1);
    expect(error).not.toHaveBeenCalled();
});

it('makes no empty box when the page was open too long, also in the open window', async () => {
    setAdminPage('/admin/bookings/b-2', { errors: { expired: '' } });
    renderKit(<OfficeBooking {...onePage} />);
    expect(screen.queryByRole('alert')).toBeNull();

    const dialog = await openCancel();
    expect(dialog.queryByRole('alert')).toBeNull();
});
