// AD-15, "who did not come" (plan-WP-12 decision 42): what the rule found, who put it right, and the
// window where the share is typed. The sum in taka stands there before anything is sent.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { missed, onePage } from './samples';
import OfficeBooking from './show';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const REASON = 'The doctor told us that the patient was there';

type Options = {
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
    onNetworkError?: () => unknown;
};
const sent = () => {
    const [url, data, options] = post.mock.lastCall ?? [];

    return { url, data, options: options as unknown as Options };
};

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/bookings/b-2');
});

const open = async () => {
    await userEvent.click(
        screen.getByRole('button', { name: 'Put this right' }),
    );

    return within(screen.getByRole('alertdialog'));
};
const share = (dialog: ReturnType<typeof within>) =>
    dialog.getByRole('textbox', { name: /in percent/ });
const reason = (dialog: ReturnType<typeof within>) =>
    dialog.getByRole('textbox', { name: /Why/ });
const save = (dialog: ReturnType<typeof within>) =>
    dialog.getByRole('button', { name: /Save the new amount/ });

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the no-show on AD-15, %s',
    (_name, { locale, theme }) => {
        it('shows the block and its window, axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<OfficeBooking {...missed} />, {
                locale,
            });
            await expectNoAxeViolations(container);
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(locale, 'booking_office.no_show.open'),
                }),
            );
            await expectNoAxeViolations(screen.getByRole('alertdialog'));
        });
    },
);

describe('what the block says', () => {
    it('is not there for a booking without a no-show', () => {
        renderKit(<OfficeBooking {...onePage} />);
        expect(
            screen.queryByRole('heading', { name: 'Who did not come' }),
        ).toBeNull();
    });

    it('says that the money is settled and leads to the refund, in both ways', () => {
        const settled = {
            ...missed,
            noShow: { ...missed.noShow!, overrideUrl: null, isSettled: true },
        };
        const { rerender } = renderKit(
            <OfficeBooking {...settled} askRefundUrl="/ask" />,
        );
        expect(screen.getByText(/The money is settled/)).toBeInTheDocument();
        expect(
            screen.getAllByRole('button', {
                name: w('en', 'money_office.ask.open'),
            }),
        ).toHaveLength(1);
        expect(
            screen.queryByRole('link', { name: 'Open the payment' }),
        ).toBeNull();

        rerender(
            <OfficeBooking
                {...settled}
                noShow={{
                    ...settled.noShow,
                    refundUrl: '/admin/money/payments/p-1',
                }}
            />,
        );
        expect(
            screen.getByRole('link', { name: 'Open the payment' }),
        ).toHaveAttribute('href', '/admin/money/payments/p-1');
    });

    it('names who put it right and why, and has no button when the money is settled', () => {
        renderKit(
            <OfficeBooking
                {...missed}
                noShow={{
                    ...missed.noShow!,
                    overriddenAt: '2027-01-17T04:00:00Z',
                    overriddenBy: 'Rafiq Hasan',
                    overrideReason: REASON,
                    overrideUrl: null,
                }}
            />,
        );
        expect(
            screen.getByText(/Put right by Rafiq Hasan/),
        ).toBeInTheDocument();
        expect(screen.getByText(REASON)).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Put this right' }),
        ).toBeNull();
    });
});

describe('the window', () => {
    it('says the sum in taka before it is sent, and sends the share, the party and the reason once', async () => {
        renderKit(<OfficeBooking {...missed} />);
        const dialog = await open();
        expect(dialog.queryByText(/The patient gets back/)).toBeNull();

        await userEvent.type(share(dialog), '75');
        expect(dialog.getByText(/The patient gets back/)).toHaveTextContent(
            /375.*500/,
        );
        await userEvent.type(reason(dialog), REASON);
        await userEvent.click(save(dialog));
        await userEvent.click(save(dialog));

        expect(post).toHaveBeenCalledTimes(1);
        expect(sent().url).toBe('/admin/bookings/b-2/no-show');
        expect(sent().data).toEqual({
            party: 'patient',
            refund_bp: 7500,
            reason: REASON,
        });
    });

    it('reads Bangla digits, and rounds half a taka up as the server does', async () => {
        renderKit(
            <OfficeBooking
                {...missed}
                booking={{ ...missed.booking, feeTaka: 333 }}
            />,
        );
        const dialog = await open();
        await userEvent.type(share(dialog), '৫০');
        expect(dialog.getByText(/The patient gets back/)).toHaveTextContent(
            /167.*333/,
        );
    });

    it.each(['', '101', '12.5', 'half', '-1'])(
        'sends nothing for "%s", and says what is read',
        async (typed) => {
            renderKit(<OfficeBooking {...missed} />);
            const dialog = await open();
            if (typed !== '') {
                await userEvent.type(share(dialog), typed);
            }
            await userEvent.type(reason(dialog), REASON);
            await userEvent.click(save(dialog));

            expect(post).not.toHaveBeenCalled();
            expect(share(dialog)).toBeInvalid();
            expect(
                dialog.getByText('Type a whole number from 0 to 100.'),
            ).toBeInTheDocument();
        },
    );

    it('asks for no share when the consult cost nothing', async () => {
        renderKit(
            <OfficeBooking
                {...missed}
                booking={{ ...missed.booking, feeTaka: 0 }}
            />,
        );
        const dialog = await open();
        expect(
            dialog.queryByRole('textbox', { name: /in percent/ }),
        ).toBeNull();
        await userEvent.type(reason(dialog), REASON);
        await userEvent.click(save(dialog));
        expect(sent().data).toMatchObject({ refund_bp: 0 });
    });

    it('stays open with everything typed when it is refused or the line dies', async () => {
        const { rerender } = renderKit(<OfficeBooking {...missed} />);
        const dialog = await open();
        await userEvent.type(share(dialog), '75');
        await userEvent.type(reason(dialog), REASON);
        await userEvent.click(save(dialog));
        act(() => {
            sent().options.onNetworkError?.();
            sent().options.onFinish?.();
        });
        expect(dialog.getByRole('status')).toHaveTextContent(
            w('en', 'booking_office.line_dead'),
        );

        await userEvent.click(save(dialog));
        setAdminPage('/admin/bookings/b-2', {
            errors: { form: 'This is your own side.' },
        });
        act(() => {
            sent().options.onError?.({ form: 'own_money' });
            sent().options.onFinish?.();
        });
        rerender(<OfficeBooking {...missed} />);
        expect(dialog.getByText('This is your own side.')).toBeInTheDocument();
        expect(share(dialog)).toHaveValue('75');
        expect(reason(dialog)).toHaveValue(REASON);
    });

    it('begins empty the next time', async () => {
        renderKit(<OfficeBooking {...missed} />);
        const dialog = await open();
        await userEvent.type(share(dialog), '75');
        await userEvent.click(
            dialog.getByRole('button', { name: 'Leave it as it is' }),
        );
        expect(share(await open())).toHaveValue('');
    });
});
