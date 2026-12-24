// A refused write in the CMS editor is heard as well as seen (review R4 of WP-10): the words come in the
// error summary of the kit, which is an alert and takes the focus.
import { screen, within } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { cmsLegalEdit } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import CmsEdit from './edit';

const at = '/admin/cms/entries/e8';
const open = (errors: Record<string, string> = {}) =>
    setAdminPage(at, { permissions: ['admin.web_pages.edit'], errors });

beforeEach(() => {
    vi.clearAllMocks();
    open();
});

it('a refused publish or save is an alert with every reason, and has the focus', () => {
    const { rerender } = renderKit(<CmsEdit {...cmsLegalEdit()} />);
    expect(screen.queryByRole('alert')).toBeNull();

    open({
        title: 'Type a title.',
        scheduledFor: 'Choose a time in the future.',
    });
    rerender(<CmsEdit {...cmsLegalEdit()} />);

    const alert = screen.getByRole('alert');
    expect(alert).toHaveFocus();
    expect(alert).toHaveAccessibleName('There are 2 problems on this page');
    expect(
        within(alert)
            .getAllByRole('listitem')
            .map((item) => item.textContent),
    ).toEqual(['Type a title.', 'Choose a time in the future.']);
    // The fields have ids of their own making: a link to nowhere would be worse than none.
    expect(within(alert).queryByRole('link')).toBeNull();
});

it('the same refusal a second time takes the focus again', () => {
    const { rerender } = renderKit(<CmsEdit {...cmsLegalEdit()} />);
    open({ title: 'Type a title.' });
    rerender(<CmsEdit {...cmsLegalEdit()} />);
    screen.getByRole('button', { name: 'Save draft' }).focus();

    open({ title: 'Type a title.' });
    rerender(<CmsEdit {...cmsLegalEdit()} />);

    expect(screen.getByRole('alert')).toHaveFocus();
});

it('a stale save stays one alert of its own, not a line of the summary', () => {
    const { rerender } = renderKit(<CmsEdit {...cmsLegalEdit()} />);
    open({ stale_write: 'Someone else changed this.' });
    rerender(<CmsEdit {...cmsLegalEdit()} />);

    expect(screen.getAllByRole('alert')).toHaveLength(1);
    expect(screen.queryByText(/problem on this page/)).toBeNull();
});
