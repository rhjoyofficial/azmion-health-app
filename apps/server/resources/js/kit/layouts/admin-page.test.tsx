// The AdminPage frame of every WP-09 page (plan-WP-09 decision 47): the work-area layout with the
// admin menu, the h1 in the top bar, the page line and buttons, a Back link, both languages,
// Light and Night, axe clean; and useAdminRun, which repeats a write after a step-up.
import { router } from '@inertiajs/react';
import type { Page } from '@inertiajs/core';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { Button } from '@/kit/actions/button';
import { AdminCard, AdminPage, useAdminRun } from '@/kit/layouts/admin-page';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/settings');
});

function Sample() {
    return (
        <AdminPage
            title="Settings"
            description="Grouped by area."
            actions={<Button>Save</Button>}
            back={{ href: '/admin', label: 'Back' }}
        >
            <AdminCard title="Money" description="Fees and shares.">
                <p>Body</p>
            </AdminCard>
        </AdminPage>
    );
}

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'admin page frame, %s',
    (_name, look) => {
        it('has the h1, the line, the buttons and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<Sample />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', { level: 1, name: 'Settings' }),
            ).toBeInTheDocument();
            expect(screen.getByText('Grouped by area.')).toBeInTheDocument();
            expect(
                screen.getByRole('heading', { level: 2, name: 'Money' }),
            ).toBeInTheDocument();
            expect(screen.getByRole('link', { name: 'Back' })).toHaveAttribute(
                'href',
                '/admin',
            );
            expect(screen.getByRole('main')).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

function Runner() {
    const { run, dialog } = useAdminRun();

    return (
        <AdminPage title="Run">
            <Button
                onClick={() =>
                    run({ method: 'post', url: '/admin/x', data: { a: 1 } })
                }
            >
                Go
            </Button>
            {dialog}
        </AdminPage>
    );
}

describe('useAdminRun', () => {
    it('sends the write once when no step-up is shared', async () => {
        const user = userEvent.setup();
        renderKit(<Runner />);

        await user.click(screen.getByRole('button', { name: 'Go' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/admin/x',
            { a: 1 },
            expect.any(Object),
        );
    });

    it('opens the step-up dialog when the server asks, with the shared step-up', async () => {
        setAdminPage('/admin/x', {
            stepUp: { url: '/step-up', method: 'pin', minutes: 10 },
        });
        post.mockImplementationOnce((_url, _data, options) => {
            options?.onSuccess?.({
                props: { problem: { code: 'step_up_required' } },
            } as unknown as Page);
        });
        const user = userEvent.setup();
        renderKit(<Runner />);

        await user.click(screen.getByRole('button', { name: 'Go' }));

        expect(
            await screen.findByRole('alertdialog', { name: 'Confirm it is you' }),
        ).toBeInTheDocument();
    });
});
