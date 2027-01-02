// What the tests of the open number move share: the security page of a patient, and one request. Test files only.
import type { SecurityPageProps } from '@/types/auth-pages';

export const securityProps: SecurityPageProps = {
    surface: 'patient_web',
    phoneMasked: '*******000',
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
            name: 'Chrome on Android',
            app: 'web',
            platform: 'web',
            isThisDevice: true,
            state: 'signed_in',
            lastSeenAt: '2027-01-02T04:00:00Z',
            signedInAt: '2027-01-02T03:55:00Z',
            ipMasked: null,
        },
    ],
    stepUpMinutes: 10,
    recoveryCodes: null,
    totpEnrolment: null,
    problem: null,
    actions: {
        disableTwoStep: '/app/settings/two-step/disable',
        enableTwoStep: '/app/settings/two-step/enable',
        enableTwoStepCode: '/app/settings/two-step/code',
        changePin: '/app/settings/pin',
        revokeDevice: {},
        signOutOthers: '/app/settings/devices/sign-out-others',
        startPhoneChange: '/app/settings/phone',
        totpStart: null,
        totpConfirm: null,
        recoveryCodes: null,
        stepUp: '/app/step-up',
    },
};

export const openMove = {
    newPhoneLast3: '678',
    askedAt: '2027-01-02T04:30:00Z',
    objectUrl: '/app/phone-moves/m1/object',
};
