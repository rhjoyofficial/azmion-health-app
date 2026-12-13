// Patient home placeholder (plan-WP-07): the signed-in frame and the "comes later" state block.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import PatientHome from './home';

beforeEach(() => {
    setPageProps(
        {
            auth: {
                user: { id: 'u1', name: 'Morium Khatun' },
                permissions: [],
            },
            sidebar: 'expanded',
            sampleMode: false,
        },
        '/app',
    );
});

describe.each(['en', 'bn'] as const)('patient home, %s', (locale) => {
    it('says the person is signed in and what comes later, with no axe violation', async () => {
        const { container } = renderKit(
            <PatientHome comingIn="Bookings come in the next release." />,
            { locale },
        );

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? 'Home' : 'হোম',
        );
        expect(
            screen.getByText('Bookings come in the next release.'),
        ).toBeInTheDocument();
        expect(screen.getAllByText('Morium Khatun').length).toBeGreaterThan(0);
        await expectNoAxeViolations(container);
    });
});

describe('patient home', () => {
    it('marks Home as the current menu item', () => {
        renderKit(<PatientHome comingIn="Later." />);

        expect(screen.getByRole('link', { current: 'page' })).toHaveAttribute(
            'href',
            '/app',
        );
    });
});
