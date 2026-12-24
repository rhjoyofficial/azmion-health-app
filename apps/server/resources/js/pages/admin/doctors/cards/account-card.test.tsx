// AD-12, the card "account" (plan-WP-11 decision 50): the sign-in number and the PIN of a doctor who lost one of them. Two
// dialogs, each with the version of the moment it opened; what the server refuses is always readable, on a field or not.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { DoctorShowPageProps } from '@/types/doctors-pages';
import DoctorShow from '../show';

type Account = NonNullable<DoctorShowPageProps['account']>;

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const word = (key: string, values = {}) =>
    w('en', `doctors_admin.account.${key}`, values);
const NAME = 'Karim Uddin (Sample)';

function page(over: Partial<Account> = {}): DoctorShowPageProps {
    return {
        version: 'W/"1"',
        doctor: {
            name: NAME,
            title: 'Dr.',
            bmdcNumber: 'SAMPLE-1042',
            status: 'approved',
            isHidden: false,
            isBookable: true,
            credentialsValidUntil: '2031-01-09',
            approvedAt: '2026-12-10T06:00:00Z',
            approvedBy: 'Sample Reviewer',
            isSample: true,
        },
        tabs: [],
        tab: null,
        profile: null,
        credentials: null,
        schedule: null,
        fees: null,
        duty: null,
        history: null,
        status: null,
        account: {
            signInPhoneMasked: '*******111',
            contactPhone: '+8801755555555',
            recovery: {
                phoneChangedAt: '2027-01-15T06:00:00Z',
                phoneChangedBy: 'Admin One',
                secondStepResetAt: null,
                secondStepResetBy: null,
            },
            lock: null,
            phoneVersion: 'W/"p1"',
            secondStepVersion: 'W/"s1"',
            changePhone: { url: '/admin/doctors/d-1/phone', stepUp: true },
            resetSecondStep: {
                url: '/admin/doctors/d-1/second-step/reset',
                stepUp: true,
            },
            ...over,
        },
        actions: { back: '/admin/doctors' },
    };
}

const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));
const dialog = () => within(screen.getByRole('alertdialog'));
const box = (key: string) =>
    dialog().getByRole('textbox', { name: new RegExp(`^${word(key)} *\\(`) });
const fill = async (first: string, second: string, reason = 'Lost SIM') => {
    await press(word('phone.change'));
    await userEvent.type(box('phone.new'), first);
    await userEvent.type(box('phone.new_again'), second);
    await userEvent.type(
        dialog().getByRole('textbox', { name: /reason/i }),
        reason,
    );
    await userEvent.click(
        dialog().getByRole('button', { name: word('phone.change') }),
    );
};
/** The server's answer to the last form that was sent. */
const refuse = (errors: Record<string, string>) =>
    act(() => {
        const options = post.mock.calls.at(-1)?.[2] as unknown as {
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
        };
        options.onError(errors);
        options.onFinish();
    });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctors/d-1', {
        permissions: ['foundation.roles.manage'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'AD-12, the card "account", %s',
    (_name, look) => {
        it('shows the masked number, the contact phone and who did what when', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<DoctorShow {...page()} />, {
                locale: look.locale,
            });
            const say = (key: string, values = {}) =>
                w(look.locale, `doctors_admin.account.${key}`, values);

            expect(screen.getByText('*******111')).toBeInTheDocument();
            expect(screen.getByText('+8801755555555')).toBeInTheDocument();
            expect(screen.getByText(/15\/01\/2027.*Admin One/)).toBeVisible();
            expect(screen.getByText(say('never'))).toBeInTheDocument();
            await expectNoAxeViolations(container);

            await press(say('phone.change'));
            expect(screen.getByRole('alertdialog')).toHaveTextContent(NAME);
            await expectNoAxeViolations();
        });
    },
);

it('sends both numbers, the reason and the version of the moment the dialog opened', async () => {
    const { rerender } = renderKit(<DoctorShow {...page()} />);
    await press(word('phone.change'));
    rerender(<DoctorShow {...page({ phoneVersion: 'W/"p2"' })} />);
    await userEvent.type(box('phone.new'), '01922222222');
    await userEvent.type(box('phone.new_again'), '1922-222222');
    await userEvent.type(
        dialog().getByRole('textbox', { name: /reason/i }),
        'Lost SIM',
    );
    await userEvent.click(
        dialog().getByRole('button', { name: word('phone.change') }),
    );

    expect(post).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledWith(
        '/admin/doctors/d-1/phone',
        {
            phone: '+8801922222222',
            phone_confirmation: '+8801922222222',
            reason: 'Lost SIM',
            version: 'W/"p1"',
        },
        expect.any(Object),
    );
});

it('stops two different numbers and a number that is none, before anything is sent', async () => {
    renderKit(<DoctorShow {...page()} />);
    await fill('01922222222', '01922222223');
    expect(
        dialog().getByText(w('en', 'admin_staff.error.phone_mismatch')),
    ).toBeInTheDocument();

    await userEvent.clear(box('phone.new'));
    await userEvent.type(box('phone.new'), '123');
    await userEvent.click(
        dialog().getByRole('button', { name: word('phone.change') }),
    );
    expect(
        dialog().getByText(w('en', 'admin_staff.error.phone_invalid')),
    ).toBeInTheDocument();
    expect(post).not.toHaveBeenCalled();
});

it('shows a refusal on its field, and one without a field as well', async () => {
    renderKit(<DoctorShow {...page()} />);
    await fill('01922222222', '01922222222');
    refuse({ phone: 'Another doctor has this number.' });
    expect(box('phone.new')).toHaveAccessibleDescription(
        /Another doctor has this number/,
    );

    await userEvent.click(
        dialog().getByRole('button', { name: word('phone.change') }),
    );
    refuse({ form: 'Another admin must do this.', version: 'Send it again.' });
    expect(screen.getByText('Another admin must do this.')).toBeVisible();
    expect(screen.getByText('Send it again.')).toBeVisible();
    expect(screen.queryByText('Another doctor has this number.')).toBeNull();
});

it('forgets what was typed when the dialog closes', async () => {
    renderKit(<DoctorShow {...page()} />);
    await press(word('phone.change'));
    await userEvent.type(box('phone.new'), '01922222222');
    await userEvent.click(dialog().getByRole('button', { name: /cancel/i }));
    await press(word('phone.change'));

    expect(box('phone.new')).toHaveValue('');
});

it('resets the PIN with a reason and its own version, and shows why not', async () => {
    renderKit(<DoctorShow {...page()} />);
    await press(word('reset'));
    expect(screen.getByRole('alertdialog')).toHaveTextContent(NAME);
    await userEvent.type(dialog().getByRole('textbox'), 'Forgot the PIN');
    await userEvent.click(
        dialog().getByRole('button', { name: word('reset') }),
    );

    expect(post).toHaveBeenCalledWith(
        '/admin/doctors/d-1/second-step/reset',
        { reason: 'Forgot the PIN', version: 'W/"s1"' },
        expect.any(Object),
    );
    refuse({ form: 'Another admin must do this.' });
    expect(screen.getByText('Another admin must do this.')).toBeVisible();
});

it('offers what the server allows and no other', () => {
    const { unmount } = renderKit(
        <DoctorShow {...page({ changePhone: null, contactPhone: null })} />,
    );
    expect(
        screen.queryByRole('button', { name: word('phone.change') }),
    ).toBeNull();
    expect(screen.queryByText(word('contact'))).toBeNull();
    expect(screen.getByRole('button', { name: word('reset') })).toBeEnabled();
    unmount();

    renderKit(
        <DoctorShow {...page({ resetSecondStep: null, contactPhone: null })} />,
    );
    expect(screen.queryByRole('button', { name: word('reset') })).toBeNull();
    expect(screen.getByText(word('contact.none'))).toBeInTheDocument();
});
