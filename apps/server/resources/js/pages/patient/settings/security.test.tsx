// Patient security page (plan-WP-07, CR-05, R4): the work-area frame, two-step, PIN, phone and the
// device list, both languages.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SecurityPageProps } from '@/types/auth-pages';
import PatientSecurity from './security';

const props: SecurityPageProps = {
    surface: 'patient_web',
    phoneMasked: '*******678',
    twoStep: {
        enabled: true,
        method: 'pin',
        mayDisable: true,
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
        disableTwoStep: '/patient/settings/two-step/disable',
        enableTwoStep: '/patient/settings/two-step/enable',
        enableTwoStepCode: '/patient/settings/two-step/enable/code',
        changePin: '/patient/settings/pin',
        revokeDevice: { d2: '/patient/settings/devices/d2' },
        signOutOthers: '/patient/settings/devices/sign-out-others',
        startPhoneChange: '/patient/settings/phone',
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
        '/patient/settings/security',
    );
});

describe.each(['en', 'bn'] as const)('patient security page, %s', (locale) => {
    it('has the work-area frame and no axe violation', async () => {
        const { container } = renderKit(<PatientSecurity {...props} />, {
            locale,
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'Security' : 'নিরাপত্তা',
        );
        expect(
            screen.getByRole('region', {
                name: locale === 'en' ? 'My health' : 'আমার স্বাস্থ্য',
            }),
        ).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});

describe('patient security page', () => {
    it('may turn two-step off: the switch is shown', () => {
        renderKit(<PatientSecurity {...props} />);

        expect(
            screen.getByRole('switch', { name: /Two-step sign-in/ }),
        ).toBeChecked();
        expect(screen.queryByText('Required by your role')).toBeNull();
    });

    it('R4: lists every device with its signed in or signed out state', () => {
        renderKit(<PatientSecurity {...props} />);

        expect(screen.getByText('Chrome on Windows')).toBeInTheDocument();
        expect(screen.getByText('Firefox on Android')).toBeInTheDocument();
        expect(screen.getByText('Signed out')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Sign out this device' }),
        ).toBeInTheDocument();
    });
});
