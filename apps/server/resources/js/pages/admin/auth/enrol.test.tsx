// The staff enrol gate (plan-WP-07 decisions 13, 15, R7, R20): the PIN is the default, the app
// shows its QR as an <img>, one code confirms it.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { EnrolPageProps } from '@/types/auth-pages';
import AdminEnrol from './enrol';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: EnrolPageProps = {
    surface: 'admin',
    totp: null,
    problem: null,
    actions: {
        submit: '/admin/sign-in/gates/enrol',
        cancel: '/admin/sign-in/cancel',
    },
};

const totp: EnrolPageProps['totp'] = {
    qrDataUri: 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=',
    secretText: 'ABCD EFGH IJKL MNOP',
    issuer: 'Dorodi',
    accountLabel: '*******678',
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('admin enrol, %s', (locale) => {
    it.each([
        ['PIN chosen', props],
        ['app open', { ...props, totp }],
    ] as const)('%s: no axe violation', async (_name, page) => {
        const { container } = renderKit(<AdminEnrol {...page} />, { locale });

        expect(screen.getByRole('heading', { level: 1 })).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});

describe('admin enrol', () => {
    it('the PIN is the default and posts { method: pin }', async () => {
        const user = userEvent.setup();
        renderKit(<AdminEnrol {...props} />);

        expect(
            screen.getByRole('radio', { name: /My staff PIN/ }),
        ).toBeChecked();
        await user.click(screen.getByRole('button', { name: 'Use my PIN' }));

        expect(post).toHaveBeenCalledWith(
            '/admin/sign-in/gates/enrol',
            { method: 'pin' },
            expect.any(Object),
        );
    });

    it('choosing the app without an open enrolment asks the server to start one', async () => {
        const user = userEvent.setup();
        renderKit(<AdminEnrol {...props} />);

        await user.click(
            screen.getByRole('radio', { name: /authenticator app/ }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Set up an authenticator app' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/sign-in/gates/enrol',
            { method: 'totp' },
            expect.any(Object),
        );
    });

    it('an open enrolment shows the QR image and confirms with the code', async () => {
        const user = userEvent.setup();
        renderKit(<AdminEnrol {...props} totp={totp} />);

        expect(screen.getByRole('img', { name: /QR code/ })).toHaveAttribute(
            'src',
            totp?.qrDataUri,
        );
        await user.type(
            screen.getByRole('textbox', { name: /Authenticator app code/ }),
            '246810',
        );
        await user.click(
            screen.getByRole('button', { name: 'Confirm the app' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/admin/sign-in/gates/enrol',
            { method: 'totp', code: '246810' },
            expect.any(Object),
        );
    });
});
