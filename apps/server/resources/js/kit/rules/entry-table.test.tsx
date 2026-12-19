// EntryTable (plan-WP-09 decisions 12, 19): the open version's entries, columns from the kind's
// handler in the page's language, search, edit and remove per row while the draft is editable,
// move up and down only where the kind keeps an order.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { EntryTable } from './entry-table';
import { BASE, columns, entryRows } from './test-fixtures';

beforeEach(() => {
    setAdminPage(`${BASE}/set-3`);
});

function table(
    {
        editable = true,
        reorderable = true,
    }: { editable?: boolean; reorderable?: boolean } = {},
    handlers: Partial<{
        onEdit: () => void;
        onDelete: () => void;
        onMove: () => void;
    }> = {},
) {
    return (
        <EntryTable
            columns={columns}
            entries={pageOf(entryRows(editable))}
            reorderable={reorderable}
            onEdit={handlers.onEdit ?? vi.fn()}
            onDelete={handlers.onDelete ?? vi.fn()}
            onMove={handlers.onMove ?? vi.fn()}
        />
    );
}

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'entry table, %s',
    (_name, look) => {
        it('names the columns in the language, no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(table(), { locale: look.locale });

            expect(
                screen.getByRole('columnheader', {
                    name:
                        look.locale === 'en'
                            ? 'Label (English)'
                            : 'নাম (ইংরেজি)',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getAllByText(look.locale === 'en' ? 'Yes' : 'হ্যাঁ'),
            ).toHaveLength(3);
            await expectNoAxeViolations(container);
        });
    },
);

describe('entry table', () => {
    it('shows every entry with a search field', () => {
        renderKit(table());

        expect(screen.getByText('Cannot breathe properly')).toBeInTheDocument();
        expect(
            screen.getByRole('searchbox', { name: 'Search entries' }),
        ).toBeInTheDocument();
    });

    it('edit and remove name the entry and call back', async () => {
        const user = userEvent.setup();
        const onEdit = vi.fn();
        const onDelete = vi.fn();
        renderKit(table({}, { onEdit, onDelete }));

        await user.click(
            screen.getByRole('button', { name: 'Edit no_breath' }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Remove bleeding' }),
        );

        expect(onEdit).toHaveBeenCalledWith(entryRows()[1]);
        expect(onDelete).toHaveBeenCalledWith(entryRows()[2]);
    });

    it('moves an entry up or down', async () => {
        const user = userEvent.setup();
        const onMove = vi.fn();
        renderKit(table({}, { onMove }));

        await user.click(
            screen.getByRole('button', { name: 'Move no_breath up' }),
        );

        expect(onMove).toHaveBeenCalledWith(entryRows()[1], 'up');
        expect(
            screen.getByRole('button', { name: 'Move chest_pain up' }),
        ).toBeDisabled();
        expect(
            screen.getByRole('button', { name: 'Move bleeding down' }),
        ).toBeDisabled();
    });

    it('a version that is not an editable draft has no row buttons', () => {
        renderKit(table({ editable: false, reorderable: false }));

        expect(screen.queryByRole('button', { name: /^Edit / })).toBeNull();
        expect(screen.queryByRole('button', { name: /^Remove / })).toBeNull();
        expect(screen.queryByRole('button', { name: /^Move / })).toBeNull();
    });
});
