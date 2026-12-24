// AD-12, the card "account" while the login is locked (plan-WP-11 decision 50): the page says so and since when, and whoever
// holds the key opens it again with a reason. What the server refuses is readable.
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

type Lock = NonNullable<DoctorShowPageProps['account']>['lock'];

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const word = (key: string, values = {}) =>
    w('en', `doctors_admin.account.${key}`, values);
const NAME = 'Karim Uddin (Sample)';
const LOCKED: Lock = {
    since: '2027-01-15T06:00:00Z',
    version: 'W/"l1"',
    unlock: { url: '/admin/doctors/d-1/unlock', stepUp: true },
};

function page(lock: Lock): DoctorShowPageProps {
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
            signInPhoneMasked: '*******222',
            contactPhone: '+8801755555555',
            recovery: {
                phoneChangedAt: '2027-01-15T05:00:00Z',
                phoneChangedBy: 'Admin One',
                secondStepResetAt: null,
                secondStepResetBy: null,
            },
            lock,
            phoneVersion: 'W/"p1"',
            secondStepVersion: 'W/"s1"',
            changePhone: { url: '/admin/doctors/d-1/phone', stepUp: true },
            resetSecondStep: null,
        },
        actions: { back: '/admin/doctors' },
    };
}

const dialog = () => within(screen.getByRole('alertdialog'));

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/doctors/d-1', {
        permissions: ['foundation.roles.manage'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'a locked login, %s',
    (_name, look) => {
        it('is said on the card and in the dialog, with no axe violation', async () => {
            applyTheme(look.theme);
            const say = (key: string, values = {}) =>
                w(look.locale, `doctors_admin.account.${key}`, values);
            const { container } = renderKit(<DoctorShow {...page(LOCKED)} />, {
                locale: look.locale,
            });

            expect(screen.getByText(say('locked'))).toBeVisible();
            expect(screen.getByText(say('locked.hint'))).toBeVisible();
            await expectNoAxeViolations(container);

            await userEvent.click(
                screen.getByRole('button', { name: say('unlock') }),
            );
            expect(screen.getByRole('alertdialog')).toHaveTextContent(NAME);
            await expectNoAxeViolations();
        });
    },
);

it('says since when, or only that it is locked when the time is not kept', () => {
    const { unmount } = renderKit(<DoctorShow {...page(LOCKED)} />);
    expect(screen.getByText(/Locked since 15\/01\/2027/)).toBeVisible();
    unmount();

    renderKit(<DoctorShow {...page({ ...LOCKED, since: null })} />);
    expect(screen.getByText(word('locked.no_time'))).toBeVisible();
});

it('sends the reason with the version of the moment the dialog opened, and shows why not', async () => {
    const { rerender } = renderKit(<DoctorShow {...page(LOCKED)} />);
    await userEvent.click(screen.getByRole('button', { name: word('unlock') }));
    rerender(<DoctorShow {...page({ ...LOCKED, version: 'W/"l2"' })} />);
    await userEvent.type(dialog().getByRole('textbox'), 'Called back');
    await userEvent.click(
        dialog().getByRole('button', { name: word('unlock') }),
    );

    expect(post).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledWith(
        '/admin/doctors/d-1/unlock',
        { reason: 'Called back', version: 'W/"l1"' },
        expect.any(Object),
    );
    act(() => {
        const options = post.mock.calls.at(-1)?.[2] as unknown as {
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
        };
        options.onError({ form: 'Another admin must unlock this login.' });
        options.onFinish();
    });
    expect(
        screen.getByText('Another admin must unlock this login.'),
    ).toBeVisible();
});

it('offers no unlock without the key, and says nothing of a lock that is not there', () => {
    const { unmount } = renderKit(
        <DoctorShow {...page({ ...LOCKED, unlock: null })} />,
    );
    expect(screen.getByText(word('locked'))).toBeVisible();
    expect(screen.queryByRole('button', { name: word('unlock') })).toBeNull();
    unmount();

    renderKit(<DoctorShow {...page(null)} />);
    expect(screen.queryByText(word('locked'))).toBeNull();
    expect(screen.queryByRole('button', { name: word('unlock') })).toBeNull();
});
