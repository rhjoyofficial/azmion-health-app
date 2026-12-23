// Deleting a draft (plan-WP-11 decision 4): offered only when the server says so, asked once more in a
// dialog that says what goes, with the PIN; the words of a refusal stand in the dialog.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { formProps } from '@/kit/test/doctor-own-fixtures';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import ApplicationForm from './form';

type Options = {
    onStart?: () => void;
    onSuccess?: (page: { props: Record<string, unknown> }) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

const URL = '/console/application/withdraw';
const post = vi.fn();

beforeEach(() => {
    vi.clearAllMocks();
    Object.assign(router, { post });
    setPageProps({});
});

const show = (withdraw: string | null, locale: 'en' | 'bn' = 'en') =>
    renderKit(
        <ApplicationForm
            {...formProps}
            actions={{ ...formProps.actions, withdraw }}
        />,
        { locale },
    );

const open = async (user: ReturnType<typeof userEvent.setup>) => {
    show(URL);
    await user.click(
        screen.getByRole('button', { name: 'Delete this application' }),
    );

    return screen.getByRole('alertdialog', {
        name: 'Delete your application?',
    });
};

const answer = (how: (options: Options) => void) =>
    act(() => {
        const options = post.mock.lastCall?.at(-1) as Options;
        options.onStart?.();
        how(options);
        options.onFinish?.();
    });

describe('deleting a draft', () => {
    it('is not offered without its address', () => {
        show(null);

        expect(
            screen.queryByRole('button', { name: 'Delete this application' }),
        ).not.toBeInTheDocument();
    });

    it('says what goes and sends the PIN once', async () => {
        const user = userEvent.setup();
        const dialog = await open(user);
        expect(dialog).toHaveTextContent(/your documents and your account/);
        expect(post).not.toHaveBeenCalled();

        await user.type(within(dialog).getByLabelText(/PIN/), '482916');
        await user.click(
            within(dialog).getByRole('button', { name: 'Delete for good' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            URL,
            { pin: '482916' },
            expect.anything(),
        );
    });

    it('sends nothing without six digits', async () => {
        const user = userEvent.setup();
        const dialog = await open(user);
        await user.type(within(dialog).getByLabelText(/PIN/), '48');
        await user.click(
            within(dialog).getByRole('button', { name: 'Delete for good' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(within(dialog).getByLabelText(/PIN/)).toHaveAttribute(
            'aria-invalid',
            'true',
        );
    });

    it('shows a refusal in the dialog and forgets the PIN', async () => {
        const user = userEvent.setup();
        const dialog = await open(user);
        const pin = within(dialog).getByLabelText(/PIN/);
        const send = within(dialog).getByRole('button', {
            name: 'Delete for good',
        });
        await user.type(pin, '482916');
        await user.click(send);
        answer((options) =>
            options.onSuccess?.({
                props: { problem: { code: 'pin_invalid', minutes: null } },
            }),
        );
        expect(pin).toHaveValue('');
        expect(pin).toHaveAttribute('aria-invalid', 'true');

        await user.type(pin, '482916');
        await user.click(send);
        answer((options) =>
            options.onError?.({ form: 'It cannot be erased yet.' }),
        );
        expect(dialog).toHaveTextContent('It cannot be erased yet.');
    });

    it.each(['en', 'bn'] as const)(
        'has no axe violation, %s',
        async (locale) => {
            const user = userEvent.setup();
            show(URL, locale);
            await user.click(
                screen.getByRole('button', {
                    name:
                        locale === 'en'
                            ? 'Delete this application'
                            : 'এই আবেদন মুছে ফেলুন',
                }),
            );
            const dialog = screen.getByRole('alertdialog');

            await expectNoAxeViolations(dialog);
            expect(dialog.textContent).not.toMatch(/doctors\.[a-z]/);
        },
    );
});
