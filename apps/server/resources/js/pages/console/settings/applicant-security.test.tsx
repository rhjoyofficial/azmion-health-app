// The security page of an applicant (browser walk N13): own devices and own PIN. What the routes refuse is not offered.
import { screen } from '@testing-library/react';
import { beforeEach, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SecurityPageProps } from '@/types/auth-pages';
import ConsoleSecurity from './security';

const props: SecurityPageProps = {
    surface: 'console',
    phoneMasked: '*******678',
    twoStep: {
        enabled: true,
        method: 'pin',
        mayDisable: true,
        totpAvailable: true,
        totpRecommended: false,
        recoveryCodesLeft: null,
    },
    devices: [
        {
            id: 'd2',
            name: 'Firefox on Android',
            app: 'web',
            platform: 'android',
            isThisDevice: false,
            state: 'signed_in',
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
        disableTwoStep: null,
        enableTwoStep: null,
        enableTwoStepCode: null,
        changePin: '/console/settings/pin',
        revokeDevice: { d2: '/console/settings/devices/d2' },
        signOutOthers: '/console/settings/devices/sign-out-others',
        startPhoneChange: null,
        totpStart: null,
        totpConfirm: null,
        recoveryCodes: null,
        switchToPin: null,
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
        '/console/settings/security',
    );
});

it.each(['en', 'bn'] as const)(
    'has the PIN and the devices only, %s',
    async (locale) => {
        const { container } = renderKit(<ConsoleSecurity {...props} />, {
            locale,
        });
        const button = (key: string) =>
            screen.queryByRole('button', { name: w(locale, key) });

        expect(button('auth.pin.change')).toBeInTheDocument();
        expect(screen.getByText('Firefox on Android')).toBeInTheDocument();
        expect(screen.queryByRole('switch')).toBeNull();
        expect(button('auth.change_phone')).toBeNull();
        expect(screen.queryByRole('checkbox')).toBeNull();
        await expectNoAxeViolations(container);
    },
);
