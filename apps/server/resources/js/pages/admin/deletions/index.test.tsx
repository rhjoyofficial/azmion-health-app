// The page of deletions (plan-WP-25, AD-58): each rule with its time and its last night, the log without a name, and one button that
// lets a stopped run go on, with a reason. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import Deletions from './index';
import { deletionsPage, stoppedRule } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const RELEASE = 'Let it go on: Who looked at a recording';

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/deletions', {
        permissions: ['foundation.backups.read_status'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'deletions, %s',
    (_name, look) => {
        it('has no axe violation and no word without a translation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <Deletions {...deletionsPage()} />,
                { locale: look.locale },
            );

            expect(container.textContent).not.toContain('admin_deletions.');
            await expectNoAxeViolations(container);
        }, 30_000);
    },
);

it('says of each rule how long it keeps, what comes next and why it stopped', () => {
    renderKit(<Deletions {...deletionsPage()} />);
    const line = screen
        .getByText('Who looked at a recording')
        .closest('li') as HTMLElement;

    expect(within(line).getByText('Kept for 5 years')).toBeVisible();
    expect(
        within(line).getByText(
            /^Next night: 5,400 go\. 2 stay under a legal hold\.$/,
        ),
    ).toBeVisible();
    expect(within(line).getByText('Stopped')).toBeVisible();
    expect(
        within(line).getByText('Too many rows at once. Nothing was deleted.'),
    ).toBeVisible();
    expect(screen.getAllByText('Has not run yet')).toHaveLength(5);
    expect(
        screen.getAllByRole('button', { name: /^Let it go on/ }),
    ).toHaveLength(1);
});

it('lets the stopped run go on only with a reason of ten letters', async () => {
    const user = userEvent.setup();
    renderKit(<Deletions {...deletionsPage()} />);
    await user.click(screen.getByRole('button', { name: RELEASE }));
    const dialog = within(screen.getByRole('alertdialog'));

    expect(
        dialog.getByText(/5,400 rows will be deleted for good/),
    ).toBeVisible();
    await user.type(dialog.getByRole('textbox'), 'too short');
    await user.click(dialog.getByRole('button', { name: 'Delete them' }));
    expect(post).not.toHaveBeenCalled();

    await user.type(dialog.getByRole('textbox'), ', now long enough');
    await user.click(dialog.getByRole('button', { name: 'Delete them' }));
    expect(post).toHaveBeenCalledWith(
        '/admin/deletions/runs/r-2/release',
        { reason: 'too short, now long enough' },
        expect.anything(),
    );
});

it('says who released a run and why, and has no button for it any more', () => {
    renderKit(
        <Deletions
            {...deletionsPage({
                rules: [
                    stoppedRule({
                        releaseUrl: null,
                        releasedAt: '2027-06-01T09:00:00+06:00',
                        releasedByName: 'Admin One',
                        releaseReason: 'Old rows',
                    }),
                ],
            })}
        />,
    );

    expect(
        screen.getByText(/^Released by Admin One, .*: Old rows$/),
    ).toBeVisible();
    expect(screen.queryByRole('button', { name: RELEASE })).toBeNull();
});
