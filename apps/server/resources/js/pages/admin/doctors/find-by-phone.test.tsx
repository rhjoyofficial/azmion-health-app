// AD-12, the look-up by the exact sign-in number (plan-WP-11 decision 4, R9 (a)): for an applicant who forgot the PIN and
// stands on no list. One number, a reason, and what the server answers on its field.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { DoctorsIndexPageProps } from '@/types/doctors-pages';
import DoctorsIndex from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const word = (key: string) => w('en', `doctors_admin.find.${key}`);

const list = (
    findByPhone: DoctorsIndexPageProps['findByPhone'],
): DoctorsIndexPageProps => ({
    doctors: pageOf([]) as DoctorsIndexPageProps['doctors'],
    filters: { status: null, speciality: null, bookable: null, expiring: null },
    specialities: [],
    findByPhone,
});
const FIND = { url: '/admin/doctors/find', stepUp: false };

const dialog = () => within(screen.getByRole('alertdialog'));
const phone = () =>
    dialog().getByRole('textbox', { name: new RegExp(`^${word('phone')}`) });
const send = () =>
    userEvent.click(dialog().getByRole('button', { name: word('send') }));

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctors', {
        permissions: ['foundation.second_step.reset'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'find a doctor login, %s',
    (_name, look) => {
        it('asks for the number and a reason with no axe violation', async () => {
            applyTheme(look.theme);
            renderKit(<DoctorsIndex {...list(FIND)} />, {
                locale: look.locale,
            });
            await userEvent.click(
                screen.getByRole('button', {
                    name: w(look.locale, 'doctors_admin.find.open'),
                }),
            );

            expect(screen.getByRole('alertdialog')).toHaveTextContent(
                w(look.locale, 'doctors_admin.find.body'),
            );
            await expectNoAxeViolations();
        });
    },
);

it('sends the number and the reason, and shows on the field that nothing was found', async () => {
    renderKit(<DoctorsIndex {...list(FIND)} />);
    await userEvent.click(screen.getByRole('button', { name: word('open') }));
    await userEvent.type(phone(), '01744444444');
    await userEvent.type(
        dialog().getByRole('textbox', { name: /reason/i }),
        'Forgot the PIN',
    );
    await send();

    expect(post).toHaveBeenCalledWith(
        '/admin/doctors/find',
        { phone: '+8801744444444', reason: 'Forgot the PIN' },
        expect.any(Object),
    );
    act(() => {
        const options = post.mock.calls.at(-1)?.[2] as unknown as {
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
        };
        options.onError({ phone: 'No doctor login has this number.' });
        options.onFinish();
    });
    expect(phone()).toHaveAccessibleDescription(
        /No doctor login has this number/,
    );
});

it('stops a number that is none before anything is sent, and forgets it when the dialog closes', async () => {
    renderKit(<DoctorsIndex {...list(FIND)} />);
    await userEvent.click(screen.getByRole('button', { name: word('open') }));
    await userEvent.type(phone(), '123');
    await userEvent.type(
        dialog().getByRole('textbox', { name: /reason/i }),
        'Forgot the PIN',
    );
    await send();
    expect(
        dialog().getByText(w('en', 'admin_staff.error.phone_invalid')),
    ).toBeInTheDocument();
    expect(post).not.toHaveBeenCalled();

    await userEvent.click(dialog().getByRole('button', { name: /cancel/i }));
    await userEvent.click(screen.getByRole('button', { name: word('open') }));
    expect(phone()).toHaveValue('');
});

it('is not there without the key', () => {
    renderKit(<DoctorsIndex {...list(null)} />);
    expect(screen.queryByRole('button', { name: word('open') })).toBeNull();
});
