// "The patient wants money back" on the page of one booking (plan-WP-13 decision 26): what the clerk
// writes goes out once, and the words say that no illness belongs there.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { AskRefund } from './ask-refund';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const URL = '/admin/money/checkouts/c-1/refund-request';
const SAID = 'The line broke, and nobody called back.';
const dialog = () => within(screen.getByRole('alertdialog'));
const open = (locale: 'bn' | 'en' = 'en') =>
    userEvent.click(
        screen.getByRole('button', {
            name: w(locale, 'money_office.ask.open'),
        }),
    );

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/bookings/b-2', {
        permissions: ['payments.refunds.request'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'a request written down for a patient, %s',
    (_name, { locale, theme }) => {
        it('is axe clean, closed and open', async () => {
            applyTheme(theme);
            const { container } = renderKit(<AskRefund url={URL} />, {
                locale,
            });
            await expectNoAxeViolations(container);
            await open(locale);
            await expectNoAxeViolations(screen.getByRole('alertdialog'));
        });
    },
);

it('says that no illness belongs there, and sends the words once', async () => {
    renderKit(<AskRefund url={URL} />);
    await open();
    expect(
        dialog().getByText(
            'No medicine: write only what is about the money. No names, no illness.',
        ),
    ).toBeInTheDocument();
    const send = dialog().getByRole('button', {
        name: w('en', 'money_office.ask.send'),
    });
    expect(send).toBeDisabled();
    await userEvent.type(dialog().getByRole('textbox'), SAID);
    await userEvent.click(send);
    await userEvent.click(send);

    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.lastCall?.slice(0, 2)).toEqual([URL, { reason: SAID }]);
});

it('keeps the words when the line is dead, and says so', async () => {
    renderKit(<AskRefund url={URL} />);
    await open();
    await userEvent.type(dialog().getByRole('textbox'), SAID);
    await userEvent.click(
        dialog().getByRole('button', {
            name: w('en', 'money_office.ask.send'),
        }),
    );
    const options = post.mock.lastCall?.[2] as unknown as {
        onNetworkError?: () => unknown;
        onFinish?: () => void;
    };
    act(() => {
        options.onNetworkError?.();
        options.onFinish?.();
    });

    expect(
        dialog().getByText(w('en', 'money_office.line_dead')),
    ).toBeInTheDocument();
    expect(dialog().getByRole('textbox')).toHaveValue(SAID);
});
