// Blog topics (plan-WP-10 decision 22a): the list with both names, the new topic, the change on the row
// version its values came from, the delete that only an unused topic has, and what a refusal says.
// Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CmsTopicRow, CmsTopicsPageProps } from '@/types/admin-pages';
import CmsTopics from './topics';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const heart: CmsTopicRow = {
    id: 't1',
    slug: 'heart-health',
    nameBn: 'হার্টের যত্ন',
    nameEn: 'Heart health',
    sort: 10,
    isActive: true,
    posts: 4,
    version: 'W/"t1-1"',
    updateUrl: '/admin/cms/topics/t1',
    deleteUrl: '/admin/cms/topics/t1',
};

const sleep: CmsTopicRow = {
    id: 't2',
    slug: 'sleep',
    nameBn: 'ঘুম',
    nameEn: 'Sleep',
    sort: 20,
    isActive: false,
    posts: 0,
    version: 'W/"t2-1"',
    updateUrl: '/admin/cms/topics/t2',
    deleteUrl: '/admin/cms/topics/t2',
};

function page(rows: CmsTopicRow[] = [heart, sleep]): CmsTopicsPageProps {
    return {
        topics: {
            data: rows,
            meta: { limit: 100, has_more: false, next_cursor: null },
            links: { next: null },
        },
        actions: { create: '/admin/cms/topics' },
    };
}

function rowOf(name: string): HTMLElement {
    const row = screen.getByText(name).closest('tr');

    if (row === null) {
        throw new Error(`No row for ${name}`);
    }

    return row;
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/cms/topics', {
        permissions: ['foundation.menus.read_own', 'admin.web_pages.edit'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'blog topics, %s',
    (_name, look) => {
        it('lists both names, the address, the order, the articles and the switch, axe clean', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<CmsTopics {...page()} />, {
                locale: look.locale,
            });
            const row = within(rowOf('Heart health'));

            expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
                w(look.locale, 'admin_cms.topics.title'),
            );
            expect(row.getByText('হার্টের যত্ন')).toBeInTheDocument();
            expect(row.getByText('/heart-health')).toBeInTheDocument();
            expect(row.getByText('10')).toBeInTheDocument();
            expect(row.getByText('4')).toBeInTheDocument();
            expect(
                row.getByText(w(look.locale, 'admin_cms.topics.on')),
            ).toBeInTheDocument();
            expect(
                within(rowOf('Sleep')).getByText(
                    w(look.locale, 'admin_cms.topics.off'),
                ),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('blog topics', () => {
    it('has its own item in the menu', () => {
        renderKit(<CmsTopics {...page()} />);

        expect(
            screen.getByRole('link', { name: 'Blog topics' }),
        ).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('link', { name: 'Blog' })).not.toHaveAttribute(
            'aria-current',
        );
    });

    it('says what to do when there is none, and shows no pager with a full list', () => {
        const { rerender } = renderKit(<CmsTopics {...page([])} />);
        expect(screen.getByText('No topics yet')).toBeInTheDocument();

        rerender(<CmsTopics {...page()} />);
        expect(
            screen.queryByRole('button', { name: /load more|next/i }),
        ).toBeNull();
        expect(screen.queryByRole('combobox')).toBeNull();
    });

    it('makes a topic from an address, two names and an order', async () => {
        const user = userEvent.setup();
        renderKit(<CmsTopics {...page()} />);

        await user.click(screen.getByRole('button', { name: 'New topic' }));
        const sheet = within(screen.getByRole('dialog'));
        await user.type(sheet.getByLabelText(/^Web address/), 'child-health');
        await user.type(sheet.getByLabelText(/^Name in Bangla/), 'শিশু');
        await user.type(sheet.getByLabelText(/^Name in English/), ' Child ');
        await user.clear(sheet.getByLabelText(/^Order/));
        await user.type(sheet.getByLabelText(/^Order/), '30');
        await user.click(sheet.getByRole('button', { name: 'Create topic' }));

        expect(post).toHaveBeenCalledWith(
            '/admin/cms/topics',
            {
                slug: 'child-health',
                nameBn: 'শিশু',
                nameEn: 'Child',
                sort: 30,
            },
            expect.any(Object),
        );
    });

    it('sends nothing until the address, the names and the order can be saved', async () => {
        const user = userEvent.setup();
        renderKit(<CmsTopics {...page()} />);

        await user.click(screen.getByRole('button', { name: 'New topic' }));
        const sheet = within(screen.getByRole('dialog'));
        await user.type(sheet.getByLabelText(/^Web address/), 'Child Health');
        await user.clear(sheet.getByLabelText(/^Order/));
        await user.click(sheet.getByRole('button', { name: 'Create topic' }));

        expect(post).not.toHaveBeenCalled();
        expect(
            sheet.getByText(/^Use small letters, digits/),
        ).toBeInTheDocument();
        expect(
            sheet.getAllByText('Type a name of up to 60 characters.'),
        ).toHaveLength(2);
        expect(
            sheet.getByText('Type a whole number from 0 to 9999.'),
        ).toBeInTheDocument();
    });

    it('shows what the server refused, on its field or over the form', async () => {
        const user = userEvent.setup();
        renderKit(<CmsTopics {...page()} />);

        await user.click(screen.getByRole('button', { name: 'New topic' }));
        const sheet = within(screen.getByRole('dialog'));
        await user.type(sheet.getByLabelText(/^Web address/), 'sleep');
        await user.type(sheet.getByLabelText(/^Name in Bangla/), 'ঘুম');
        await user.type(sheet.getByLabelText(/^Name in English/), 'Sleep');
        await user.click(sheet.getByRole('button', { name: 'Create topic' }));
        const options = post.mock.calls[0]?.[2] as VisitOptions;

        act(() => {
            options.onError?.({ slug: 'This web address is taken.' });
        });
        expect(
            sheet.getByLabelText(/^Web address/),
        ).toHaveAccessibleDescription(
            expect.stringContaining('This web address is taken.'),
        );

        act(() => {
            options.onError?.({ topic: 'There can be up to 100 topics.' });
        });
        expect(sheet.getByRole('alert')).toHaveTextContent(
            'There can be up to 100 topics.',
        );
    });

    it('changes a topic on the row version its values came from, never on a newer one', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsTopics {...page()} />);

        await user.click(
            screen.getByRole('button', { name: 'Change Heart health' }),
        );
        const sheet = within(screen.getByRole('dialog'));
        expect(sheet.getByText(/\/heart-health/)).toBeInTheDocument();
        expect(sheet.queryByLabelText(/^Web address/)).toBeNull();

        // Another person saved this topic while the sheet was open, and the list came back newer.
        rerender(
            <CmsTopics
                {...page([
                    { ...heart, nameEn: 'Heart care', version: 'W/"t1-2"' },
                    sleep,
                ])}
            />,
        );
        await user.click(
            sheet.getByRole('checkbox', { name: 'Show on the website' }),
        );
        await user.click(sheet.getByRole('button', { name: 'Save topic' }));

        expect(visit).toHaveBeenCalledWith(
            '/admin/cms/topics/t1',
            expect.objectContaining({
                method: 'patch',
                data: {
                    nameBn: 'হার্টের যত্ন',
                    nameEn: 'Heart health',
                    sort: 10,
                    isActive: false,
                    version: 'W/"t1-1"',
                },
            }),
        );
    });

    it('starts again from the fresh list after a stale save, and says so', async () => {
        const user = userEvent.setup();
        const { unmount } = renderKit(<CmsTopics {...page()} />);
        await user.click(screen.getByRole('button', { name: 'Change Sleep' }));
        await user.click(
            within(screen.getByRole('dialog')).getByRole('button', {
                name: 'Save topic',
            }),
        );
        const keep = visit.mock.calls[0]?.[1]?.preserveState as (
            page: unknown,
        ) => boolean;
        expect(keep({ props: { errors: { stale_write: 'Old.' } } })).toBe(
            false,
        );
        expect(keep({ props: { errors: {} } })).toBe(true);
        unmount();

        const stale = w('en', 'common.errors.stale_write');
        setAdminPage('/admin/cms/topics', {
            permissions: ['admin.web_pages.edit'],
            errors: { stale_write: stale },
        });
        renderKit(<CmsTopics {...page()} />);
        expect(screen.getByRole('alert')).toHaveTextContent(stale);
    });

    it('deletes an unused topic after a yes, on its row version, and keeps a refusal in the dialog', async () => {
        const user = userEvent.setup();
        renderKit(<CmsTopics {...page()} />);

        // An article uses Heart health: it can only be switched off.
        expect(
            screen.queryByRole('button', { name: 'Delete Heart health' }),
        ).toBeNull();
        expect(
            screen.getByText(
                'A topic that an article uses cannot be deleted. Switch it off instead.',
            ),
        ).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Delete Sleep' }));
        const dialog = within(screen.getByRole('alertdialog'));
        expect(visit).not.toHaveBeenCalled();
        await user.click(dialog.getByRole('button', { name: 'Delete topic' }));

        expect(visit).toHaveBeenCalledWith(
            '/admin/cms/topics/t2',
            expect.objectContaining({
                method: 'delete',
                data: { version: 'W/"t2-1"' },
            }),
        );

        act(() => {
            visit.mock.calls[0]?.[1]?.onError?.({
                topic: 'An article uses this topic.',
            });
        });
        expect(dialog.getByRole('alert')).toHaveTextContent(
            'An article uses this topic.',
        );
    });
});
