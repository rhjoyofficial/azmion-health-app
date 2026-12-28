// The R15 error page renders each status in both languages with no axe violation.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import ErrorScreen from './error';

describe.each(['en', 'bn'] as const)('error page, %s', (locale) => {
    it.each([403, 404, 422, 500, 503] as const)('status %s', async (status) => {
        const { container } = renderKit(<ErrorScreen status={status} />, {
            locale,
        });

        expect(screen.getByRole('main')).toHaveAttribute('id', 'main');
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            locale === 'en' ? String(status) : /./,
        );
        await expectNoAxeViolations(container);
    });
});

// The address of a write answers no GET: "Reload" there ended in a bare 405 (WALK-W12A-2, finding A).
it('opens the last page after a write, not the address of the write', async () => {
    renderKit(<ErrorScreen status={500} lastPage="/settings?tab=two" />);

    await userEvent.click(
        screen.getByRole('button', { name: 'Reload the page' }),
    );

    // oxlint-disable-next-line typescript/unbound-method
    expect(router.visit).toHaveBeenCalledWith('/settings?tab=two', {
        replace: true,
    });
});

// EnsureSurface.php: a signed-in person opened an address of another area. The server sends the words, so no visitor loads them.
describe('an address of another area', () => {
    const wrongArea = {
        title: 'This page belongs to another area',
        message: 'You are signed in to the patient area.',
        homeUrl: '/app',
    };

    it('says so in its own words, and leads to the own start page', async () => {
        const { container } = renderKit(
            <ErrorScreen status={403} wrongArea={wrongArea} />,
        );

        expect(screen.getByText(wrongArea.title)).toBeVisible();
        expect(screen.getByText(wrongArea.message)).toBeVisible();
        expect(
            screen.queryByText(w('en', 'feedback.error_page.403.title')),
        ).toBeNull();
        expect(
            screen.getByRole('link', {
                name: w('en', 'feedback.error_page.home'),
            }),
        ).toHaveAttribute('href', '/app');
        await expectNoAxeViolations(container);
    });
});
