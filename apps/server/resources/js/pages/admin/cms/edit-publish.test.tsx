// What "Publish" and "Mark as final text" may promise (review R4 of WP-10): only the text on the screen
// goes online, so with unsaved typing the publish buttons are off and the page says why; and no
// legal text is called final while another version waits for its time.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { cmsLegalEdit } from '@/kit/test/admin-fixtures';
import { renderKit } from '@/kit/test/render';
import type { CmsEditPageProps } from '@/types/admin-pages';
import CmsEdit from './edit';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const SAVE_FIRST =
    'You have changes that are not saved. Save the draft first, then publish.';
const WAITING =
    'Another version is waiting to go live, so this text cannot be marked as final now. Read that version and publish it as final, or wait until it is live.';
const PUBLISH = ['Publish now', 'Publish at a time', 'Publish as final'];

const legal: CmsEditPageProps = {
    ...cmsLegalEdit(),
    canPublishAsFinal: true,
    canClearLegalDraft: true,
};
const waiting: CmsEditPageProps = {
    ...legal,
    entry: {
        ...legal.entry,
        isLegalDraft: true,
        scheduledVersionNo: 3,
        scheduledFor: '2026-12-22T08:00:00+06:00',
    },
};

const button = (name: string) => screen.getByRole('button', { name });
const title = () => screen.getByRole('textbox', { name: /^Title/ });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/cms/entries/e8', {
        permissions: ['admin.web_pages.edit', 'settings.edit'],
    });
});

describe('publish with unsaved typing', () => {
    it('is off with the reason in words, and on again without it', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...legal} />);
        expect(screen.queryByText(SAVE_FIRST)).toBeNull();
        expect(button('Publish now')).toBeEnabled();

        const typed = (title() as HTMLInputElement).value;
        await user.type(title(), ' x');
        await user.type(
            screen.getByLabelText(/^Publish on/),
            '2027-01-20T10:00',
        );

        expect(screen.getByText(SAVE_FIRST)).toBeInTheDocument();
        for (const name of PUBLISH) {
            expect(button(name)).toBeDisabled();
            expect(button(name)).toHaveAccessibleDescription(SAVE_FIRST);
        }
        await user.click(button('Publish now'));
        expect(post).not.toHaveBeenCalled();

        await user.clear(title());
        await user.type(title(), typed);
        expect(screen.queryByText(SAVE_FIRST)).toBeNull();
        for (const name of PUBLISH) {
            expect(button(name)).toBeEnabled();
        }
    });

    it('taking the page offline does not wait for a save', async () => {
        const user = userEvent.setup();
        renderKit(
            <CmsEdit
                {...legal}
                entry={{ ...legal.entry, status: 'published' }}
            />,
        );
        await user.type(title(), ' x');

        expect(button('Unpublish')).toBeEnabled();
    });
});

describe('"Mark as final text"', () => {
    it('is not offered while a version waits: the page says why and what to do', () => {
        renderKit(<CmsEdit {...waiting} />);

        expect(
            screen.queryByRole('button', { name: 'Mark as final text' }),
        ).toBeNull();
        expect(screen.getByText(WAITING)).toBeInTheDocument();
    });

    it('says nothing of it to who may not call a text final', () => {
        renderKit(
            <CmsEdit
                {...waiting}
                canPublishAsFinal={false}
                canClearLegalDraft={false}
            />,
        );

        expect(screen.queryByText(WAITING)).toBeNull();
    });

    it('closes its dialog when it is refused, so the reason on the page is seen and no second press goes through', async () => {
        const user = userEvent.setup();
        renderKit(
            <CmsEdit
                {...legal}
                entry={{ ...legal.entry, isLegalDraft: true }}
            />,
        );
        await user.click(button('Mark as final text'));
        const dialog = within(screen.getByRole('alertdialog'));
        await user.type(dialog.getByRole('textbox'), 'Checked');
        await user.click(
            dialog.getByRole('button', { name: 'Mark as final text' }),
        );

        expect(post.mock.calls[0]?.[1]).toEqual({
            set: false,
            reason: 'Checked',
            version: legal.entry.version,
        });
        const options = post.mock.calls[0]?.[2] as unknown as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() =>
            options.onError({ stale_write: 'Someone else changed this.' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});
