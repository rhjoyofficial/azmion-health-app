// Admin security page (plan-WP-07, CR-05, R4): the work-area frame, two-step, PIN, phone and the
// device list, both languages.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SecurityPageProps } from '@/types/auth-pages';
import AdminSecurity from './security';

const props: SecurityPageProps = {
    surface: 'admin',
    phoneMasked: '*******678',
    twoStep: {
        enabled: true,
        method: 'pin',
        mayDisable: false,
        totpAvailable: false,
        totpRecommended: false,
        recoveryCodesLeft: null,
    },
    devices: [
        {
            id: 'd1',
            name: 'Chrome on Windows',
            app: 'web',
            platform: 'web',
            isThisDevice: true,
            state: 'signed_in',
            lastSeenAt: '2026-12-15T04:00:00Z',
            signedInAt: '2026-12-15T03:55:00Z',
            ipMasked: null,
        },
        {
            id: 'd2',
            name: 'Firefox on Android',
            app: 'web',
            platform: 'android',
            isThisDevice: false,
            state: 'signed_out',
            lastSeenAt: '2026-12-10T10:00:00Z',
            signedInAt: '2026-12-01T10:00:00Z',
            ipMasked: '103.12.45.x',
        },
    ],
    stepUpMinutes: 10,
    recoveryCodes: null,
    totpEnrolment: null,
    problem: null,
    actions: {
        disableTwoStep: '/admin/settings/two-step/disable',
        enableTwoStep: '/admin/settings/two-step/enable',
        enableTwoStepCode: '/admin/settings/two-step/enable/code',
        changePin: '/admin/settings/pin',
        revokeDevice: { d2: '/admin/settings/devices/d2' },
        signOutOthers: '/admin/settings/devices/sign-out-others',
        startPhoneChange: '/admin/settings/phone',
        totpStart: null,
        totpConfirm: null,
        recoveryCodes: null,
        stepUp: '/step-up',
    },
};

beforeEach(() => {
    setPageProps(
        {
            auth: { user: { id: 'u1', name: '*******678' }, permissions: [] },
            sidebar: 'expanded',
            sampleMode: false,
        },
        '/admin/settings/security',
    );
});

describe.each(['en', 'bn'] as const)('admin security page, %s', (locale) => {
    it('has the work-area frame and no axe violation', async () => {
        const { container } = renderKit(<AdminSecurity {...props} />, {
            locale,
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'Security' : 'নিরাপত্তা',
        );
        expect(
            screen.getByRole('region', {
                name: locale === 'en' ? 'Admin panel' : 'অ্যাডমিন প্যানেল',
            }),
        ).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});

describe('admin security page', () => {
    it('CR-05: staff read "Required by your role" and get no off switch', () => {
        renderKit(<AdminSecurity {...props} />);

        expect(screen.getByText('Required by your role')).toBeInTheDocument();
        expect(screen.queryByRole('switch')).toBeNull();
    });

    it('R4: lists every device with its signed in or signed out state', () => {
        renderKit(<AdminSecurity {...props} />);

        expect(screen.getByText('Chrome on Windows')).toBeInTheDocument();
        expect(screen.getByText('Firefox on Android')).toBeInTheDocument();
        expect(screen.getByText('Signed out')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Sign out this device' }),
        ).toBeInTheDocument();
    });
});
