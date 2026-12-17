// R16 (verifier round 1, MEDIUM 1): keyboard walks in a real browser. Every key goes through
// Chromium (Playwright), so Tab order, Enter, Space and Escape are the browser's own behaviour,
// not a simulation: the sidebar's three levels, the dialog's focus trap and return, the DataTable
// sort headers and the ErrorSummary links that take the user to the field.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import { Building2, House } from 'lucide-react';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { userEvent } from 'vite-plus/test/browser/context';
import { SidebarProvider } from '@/components/ui/sidebar';
import { Button } from '@/kit/actions/button';
import { DataTable } from '@/kit/data/data-table';
import type { Column } from '@/kit/data/data-table';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import type { NavNode } from '@/kit/navigation/nav-tree';
import { NavSidebar } from '@/kit/navigation/sidebar';
import { renderKitPage } from '@/kit/test/browser-pages';

// The router methods are vi.fn() mocks (browser-setup.ts): no `this` to lose.
// oxlint-disable-next-line typescript/unbound-method
const get = vi.mocked(router).get;

function focused(): string {
    const element = document.activeElement as HTMLElement | null;

    return (
        element?.getAttribute('aria-label') ??
        element?.textContent?.trim() ??
        ''
    );
}

/** Presses Tab until focus reaches `name` (at most `limit` presses); returns the stops. */
async function tabTo(name: string | RegExp, limit = 15): Promise<string[]> {
    const stops: string[] = [];

    for (let press = 0; press < limit; press++) {
        await userEvent.keyboard('{Tab}');
        stops.push(focused());

        if (
            typeof name === 'string' ? focused() === name : name.test(focused())
        ) {
            return stops;
        }
    }

    throw new Error(
        `Tab never reached ${String(name)}; stops: ${stops.join(' | ')}`,
    );
}

const tree: NavNode[] = [
    { key: 'home', labelKey: 'admin_nav.home', icon: House, href: '/admin' },
    {
        key: 'operations',
        labelKey: 'admin_nav.operations',
        icon: Building2,
        children: [
            {
                key: 'doctors',
                labelKey: 'admin_nav.doctors',
                children: [
                    {
                        key: 'applications',
                        labelKey: 'admin_nav.applications',
                        href: '/admin/doctors/applications',
                    },
                ],
            },
        ],
    },
];

describe('keyboard: sidebar, three levels', () => {
    it('Tab reaches each level in order; Enter and Space open the groups', async () => {
        await renderKitPage(
            <SidebarProvider defaultOpen>
                <NavSidebar nodes={tree} areaLabel="Admin panel" />
                <main id="main">Page</main>
            </SidebarProvider>,
            { url: '/admin' },
        );

        const stops = await tabTo('Operations');
        expect(stops.indexOf('Home')).toBeGreaterThan(-1);
        expect(stops.indexOf('Home')).toBeLessThan(stops.indexOf('Operations'));

        const operations = screen.getByRole('button', { name: 'Operations' });
        expect(operations).toHaveAttribute('aria-expanded', 'false');

        await userEvent.keyboard('{Enter}');
        expect(operations).toHaveAttribute('aria-expanded', 'true');

        await userEvent.keyboard('{Tab}');
        const doctors = screen.getByRole('button', { name: 'Doctors' });
        expect(doctors).toHaveFocus();

        await userEvent.keyboard(' ');
        expect(doctors).toHaveAttribute('aria-expanded', 'true');

        await userEvent.keyboard('{Tab}');
        expect(
            screen.getByRole('link', { name: 'Applications' }),
        ).toHaveFocus();

        // Space again on level 2 folds it; focus stays on the group button.
        await userEvent.keyboard('{Shift>}{Tab}{/Shift}');
        await userEvent.keyboard(' ');
        expect(doctors).toHaveAttribute('aria-expanded', 'false');
        expect(doctors).toHaveFocus();
    });
});

function ConfirmHarness() {
    const [open, setOpen] = useState(false);

    return (
        <main id="main">
            <Button onClick={() => setOpen(true)}>Open</Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title="Cancel this consult?"
                description="300৳ goes back to your bKash."
                confirmLabel="Cancel consult"
                cancelLabel="Keep it"
                onConfirm={vi.fn()}
            />
        </main>
    );
}

describe('keyboard: dialog', () => {
    it('opens with Enter, traps Tab and Shift+Tab, closes on Escape, focus returns', async () => {
        await renderKitPage(<ConfirmHarness />);

        await tabTo('Open');
        await userEvent.keyboard('{Enter}');

        const dialog = await screen.findByRole('alertdialog');
        expect(screen.getByRole('button', { name: 'Keep it' })).toHaveFocus();

        for (let press = 0; press < 5; press++) {
            await userEvent.keyboard('{Tab}');
            expect(dialog).toContainElement(
                document.activeElement as HTMLElement,
            );
        }
        for (let press = 0; press < 5; press++) {
            await userEvent.keyboard('{Shift>}{Tab}{/Shift}');
            expect(dialog).toContainElement(
                document.activeElement as HTMLElement,
            );
        }

        await userEvent.keyboard('{Escape}');
        await expect.poll(() => screen.queryByRole('alertdialog')).toBeNull();
        await expect.poll(focused).toBe('Open');
    });
});

type Row = { id: string; name: string; fee: number };

const columns: Column<Row>[] = [
    {
        key: 'name',
        header: 'Patient',
        cell: (row) => row.name,
        sortKey: 'name',
        priority: 1,
    },
    {
        key: 'fee',
        header: 'Fee',
        cell: (row) => String(row.fee),
        sortKey: 'fee',
        priority: 2,
    },
];

describe('keyboard: DataTable sort headers', () => {
    it('Tab reaches the sort buttons; Enter and Space ask the server for the order', async () => {
        await renderKitPage(
            <main id="main">
                <DataTable
                    prop="items"
                    data={{
                        data: [
                            { id: 'r1', name: 'Farid Ahmed', fee: 300 },
                            { id: 'r2', name: 'Rahima Begum', fee: 1250 },
                        ],
                        meta: { page: 1, limit: 20, total: 2, last_page: 1 },
                        links: {},
                    }}
                    columns={columns}
                    caption="Consults"
                    getRowId={(row) => row.id}
                />
            </main>,
            { url: '/admin/items' },
        );

        await tabTo(/^Patient/);
        await userEvent.keyboard('{Enter}');
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: 'name' },
            expect.objectContaining({ only: ['items'] }),
        );

        await userEvent.keyboard('{Tab}');
        expect(focused()).toMatch(/^Fee/);
        await userEvent.keyboard(' ');
        expect(get).toHaveBeenLastCalledWith(
            '/admin/items',
            { sort: 'fee' },
            expect.objectContaining({ only: ['items'] }),
        );
    });
});

function FormHarness() {
    const [errors, setErrors] = useState<Record<string, string>>({});

    return (
        <main id="main">
            <ErrorSummary errors={errors} fieldIds={{ phone: 'phone-input' }} />
            <FormField id="name" label="Full name" error={errors.name}>
                {(control) => <TextInput {...control} />}
            </FormField>
            <FormField id="phone-input" label="Phone" error={errors.phone}>
                {(control) => <TextInput {...control} />}
            </FormField>
            <Button
                onClick={() =>
                    setErrors({
                        name: 'Enter your name',
                        phone: 'Enter a phone number',
                    })
                }
            >
                Send
            </Button>
        </main>
    );
}

describe('keyboard: ErrorSummary links', () => {
    it('a failed submit moves focus to the summary; each link takes focus to its field', async () => {
        await renderKitPage(<FormHarness />);

        await tabTo('Send');
        await userEvent.keyboard('{Enter}');

        const summary = await screen.findByRole('alert');
        expect(summary).toHaveFocus();

        await userEvent.keyboard('{Tab}');
        expect(
            screen.getByRole('link', { name: 'Enter your name' }),
        ).toHaveFocus();
        await userEvent.keyboard('{Enter}');
        expect(document.getElementById('name')).toHaveFocus();

        summary.focus();
        await tabTo('Enter a phone number', 3);
        await userEvent.keyboard('{Enter}');
        expect(document.getElementById('phone-input')).toHaveFocus();
    });
});
