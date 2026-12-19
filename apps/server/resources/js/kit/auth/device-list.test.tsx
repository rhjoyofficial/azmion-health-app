// The device list (FR-ACC-13, plan-WP-07 decisions 21, 22, R4): this device first and never
// offered for sign-out, signed in or signed out state, Dhaka times (BR-12), sign-out of one other
// device (DELETE to the row's own URL from the props) and of all others, empty state, both languages.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { DeviceRow } from '@/types/auth-pages';
import { DeviceList } from './device-list';

const devices: DeviceRow[] = [
    {
        id: 'd2',
        name: 'Dorodi app on Android',
        app: 'patient_app',
        platform: 'android',
        isThisDevice: false,
        state: 'signed_out',
        lastSeenAt: '2026-12-14T15:30:00Z',
        signedInAt: '2026-12-01T03:00:00Z',
        ipMasked: '103.12.45.x',
    },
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
];

const revokeUrls = {
    d1: '/app/settings/devices/d1',
    d2: '/app/settings/devices/d2',
};

const run = vi.fn();

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(['en', 'bn'] as const)('DeviceList, %s', (locale) => {
    it('lists the devices with no axe violation', async () => {
        const { container } = renderKit(
            <DeviceList
                devices={devices}
                revokeUrls={revokeUrls}
                signOutOthersUrl="/app/settings/devices/sign-out-others"
                run={run}
            />,
            { locale },
        );

        expect(screen.getAllByRole('listitem')).toHaveLength(2);
        await expectNoAxeViolations(container);
    });
});

describe('DeviceList', () => {
    function show(rows: DeviceRow[] = devices) {
        return renderKit(
            <DeviceList
                devices={rows}
                revokeUrls={revokeUrls}
                signOutOthersUrl="/app/settings/devices/sign-out-others"
                run={run}
            />,
        );
    }

    it('puts this device first, marked, with no sign-out button', () => {
        show();
        const [first, second] = screen.getAllByRole('listitem');

        expect(first).toHaveTextContent('Chrome on Windows');
        expect(within(first!).getByText('This device')).toBeInTheDocument();
        expect(within(first!).queryByRole('button')).toBeNull();
        expect(
            within(second!).getByRole('button', {
                name: 'Sign out this device',
            }),
        ).toHaveAccessibleDescription('Dorodi app on Android');
    });

    it('R4: shows signed in and signed out, and the Dhaka time', () => {
        show();
        const [first, second] = screen.getAllByRole('listitem');

        expect(first).toHaveTextContent('Signed in');
        expect(first).toHaveTextContent('Last active 15/12/2026 10:00 am');
        expect(second).toHaveTextContent('Signed out');
        expect(second).toHaveTextContent('Last active 14/12/2026 9:30 pm');
        expect(second).toHaveTextContent('Patient app · Android');
        expect(second).toHaveTextContent('Network 103.12.45.x');
    });

    it('signs out one device after a confirm, with DELETE to its own URL', async () => {
        const user = userEvent.setup();
        show();

        await user.click(
            screen.getByRole('button', { name: 'Sign out this device' }),
        );
        const dialog = screen.getByRole('alertdialog');
        expect(dialog).toHaveTextContent('Sign out Dorodi app on Android?');
        await user.click(
            within(dialog).getByRole('button', {
                name: 'Sign out this device',
            }),
        );

        expect(run).toHaveBeenCalledWith(
            { method: 'delete', url: '/app/settings/devices/d2' },
            expect.any(Object),
        );
    });

    it('signs out all other devices after a confirm', async () => {
        const user = userEvent.setup();
        show();

        await user.click(
            screen.getByRole('button', { name: 'Sign out all other devices' }),
        );
        const dialog = screen.getByRole('alertdialog');
        expect(dialog).toHaveTextContent('1 other device must sign in again');
        await user.click(
            within(dialog).getByRole('button', {
                name: 'Sign out all other devices',
            }),
        );

        expect(run).toHaveBeenCalledWith(
            { method: 'post', url: '/app/settings/devices/sign-out-others' },
            expect.any(Object),
        );
    });

    it('offers no "sign out others" when this is the only device', () => {
        show([devices[1]!]);

        expect(
            screen.queryByRole('button', {
                name: 'Sign out all other devices',
            }),
        ).toBeNull();
    });

    it('shows the empty state without devices', () => {
        show([]);

        expect(screen.getByText('No devices yet')).toBeInTheDocument();
    });
});
