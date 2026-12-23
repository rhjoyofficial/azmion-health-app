// The preferences part of DC-30 on the admin security page (plan-WP-08 decision 10): the display
// choices of the signed-in staff member, saved at this surface's own address.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { SecurityPageProps } from '@/types/auth-pages';
import AdminSecurity from './security';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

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
    devices: [],
    stepUpMinutes: 10,
    recoveryCodes: null,
    totpEnrolment: null,
    problem: null,
    actions: {
        disableTwoStep: '/admin/settings/two-step/disable',
        enableTwoStep: '/admin/settings/two-step/enable',
        enableTwoStepCode: '/admin/settings/two-step/enable/code',
        changePin: '/admin/settings/pin',
        revokeDevice: {},
        signOutOthers: '/admin/settings/devices/sign-out-others',
        startPhoneChange: '/admin/settings/phone',
        totpStart: null,
        totpConfirm: null,
        recoveryCodes: null,
        stepUp: '/step-up',
    },
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps(
        {
            auth: { user: { id: 'u1', name: '*******678' }, permissions: [] },
            sidebar: 'expanded',
            sampleMode: false,
        },
        '/admin/settings/security',
    );
});

describe.each(['en', 'bn'] as const)('admin display choices, %s', (locale) => {
    it('stand on the security page, with no axe violation', async () => {
        const { container } = renderKit(<AdminSecurity {...props} />, {
            locale,
        });

        expect(
            screen.getByRole('region', {
                name: locale === 'en' ? 'Display choices' : 'দেখানোর পছন্দ',
            }),
        ).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});

describe('admin display choices', () => {
    it('are saved at the address of this surface', async () => {
        const user = userEvent.setup();
        renderKit(<AdminSecurity {...props} />);
        const card = within(
            screen.getByRole('region', { name: 'Display choices' }),
        );

        await user.click(card.getByRole('checkbox', { name: 'Large text' }));
        await user.click(
            card.getByRole('button', { name: 'Save display choices' }),
        );

        expect(visit).toHaveBeenCalledWith(
            '/admin/account/preferences',
            expect.objectContaining({
                method: 'put',
                data: expect.objectContaining({ large_text: true }),
            }),
        );
    });
});
