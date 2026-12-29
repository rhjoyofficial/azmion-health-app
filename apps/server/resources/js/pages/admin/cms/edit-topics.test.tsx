// The topics card of the blog editor (plan-WP-10 decision 22a): picked in order, up to the setting,
// saved on their own on the row version the picks came from. The article being written is never
// touched by it: neither its text nor the version it was based on.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { cmsEdit, cmsLegalEdit } from '@/kit/test/admin-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { CmsEditPageProps, CmsEntryTopics } from '@/types/admin-pages';
import CmsEdit from './edit';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const all: CmsEntryTopics = {
    chosen: ['heart'],
    options: [
        { id: 'child', nameBn: 'শিশু', nameEn: 'Child', isActive: true },
        { id: 'heart', nameBn: 'হার্ট', nameEn: 'Heart', isActive: true },
        { id: 'sleep', nameBn: 'ঘুম', nameEn: 'Sleep', isActive: false },
        { id: 'water', nameBn: 'পানি', nameEn: 'Water', isActive: true },
    ],
    max: 3,
    saveUrl: '/admin/cms/entries/p3/topics',
    listUrl: '/admin/cms/topics',
};

function withTopics(
    topics: Partial<CmsEntryTopics> = {},
    version = 'W/"p3-1"',
): CmsEditPageProps {
    const props = cmsEdit();

    return {
        ...props,
        entry: { ...props.entry, version },
        topics: { ...all, ...topics },
    };
}

function chips(locale: 'en' | 'bn' = 'en') {
    return within(
        screen.getByRole('group', { name: w(locale, 'admin_cms.topics.card') }),
    );
}

const save = () => screen.getByRole('button', { name: 'Save topics' });
const chip = (name: string) => chips().getByRole('button', { name });

function page(errors: Record<string, string> = {}) {
    setAdminPage('/admin/cms/entries/p3', {
        permissions: ['admin.web_pages.edit'],
        errors,
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    page();
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the topics of a post, %s',
    (_name, look) => {
        it('stand in the editor with their words, axe clean', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <CmsEdit {...withTopics({ chosen: ['sleep', 'heart'] })} />,
                { locale: look.locale },
            );
            const [heart, sleep] =
                look.locale === 'bn'
                    ? ['হার্ট', 'ঘুম (বন্ধ)']
                    : ['Heart', 'Sleep (off)'];

            expect(
                chips(look.locale).getByRole('button', { name: heart }),
            ).toHaveAttribute('aria-pressed', 'true');
            expect(
                chips(look.locale).getByRole('button', { name: sleep }),
            ).toHaveAttribute('aria-pressed', 'true');
            expect(
                screen.getByText(
                    new RegExp(`: ${sleep.replace(/[()]/g, '.')}, ${heart}$`),
                ),
            ).toBeInTheDocument();
            expect(
                screen.getByText(w(look.locale, 'admin_cms.topics.at_once')),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('the topics of a post', () => {
    it('are on a blog post only', () => {
        renderKit(<CmsEdit {...cmsLegalEdit()} />);

        expect(screen.queryByRole('group', { name: 'Topics' })).toBeNull();
    });

    it('are saved in the order they were picked, a switched-off one too', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...withTopics()} />);
        expect(save()).toBeDisabled();

        await user.click(chip('Sleep (off)'));
        await user.click(chip('Child'));
        await user.click(chip('Heart'));
        await user.click(chip('Heart'));
        await user.click(save());

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit).toHaveBeenCalledWith(
            '/admin/cms/entries/p3/topics',
            expect.objectContaining({
                method: 'put',
                data: {
                    topics: ['sleep', 'child', 'heart'],
                    version: 'W/"p3-1"',
                },
                // Only these come back: the draft on the page keeps the version it was based on.
                only: ['topics', 'entry'],
                preserveState: true,
                preserveScroll: true,
            }),
        );
    });

    it('stop at the number of the setting, and can all be taken off', async () => {
        const user = userEvent.setup();
        renderKit(<CmsEdit {...withTopics({ max: 2 })} />);

        await user.click(chip('Child'));
        expect(chip('Water')).toBeDisabled();
        expect(chip('Heart')).toBeEnabled();

        await user.click(chip('Child'));
        await user.click(chip('Heart'));
        await user.click(save());
        expect(visit.mock.calls[0]?.[1]?.data).toEqual({
            topics: [],
            version: 'W/"p3-1"',
        });
    });

    it('say that some must go when the setting was lowered under what the post has', async () => {
        const user = userEvent.setup();
        renderKit(
            <CmsEdit
                {...withTopics({ chosen: ['heart', 'child', 'water'], max: 2 })}
            />,
        );
        const words = 'At most 2 on one article. Take some off, then save.';
        expect(screen.getByText(words)).toBeInTheDocument();
        expect(save()).toBeDisabled();

        await user.click(chip('Child'));
        expect(screen.queryByText(words)).toBeNull();
        expect(save()).toBeEnabled();
    });

    it('never send picks with a version they did not start from', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...withTopics()} />);
        await user.click(chip('Child'));

        // Another person changed the topics; this page got the newer row with another action.
        rerender(
            <CmsEdit {...withTopics({ chosen: ['water'] }, 'W/"p3-2"')} />,
        );
        await user.click(save());

        expect(visit.mock.calls[0]?.[1]?.data).toEqual({
            topics: ['heart', 'child'],
            version: 'W/"p3-1"',
        });
    });

    it('show what is saved now once such a save was refused as stale', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...withTopics()} />);
        await user.click(chip('Child'));

        page({ stale_write: w('en', 'common.errors.stale_write') });
        rerender(
            <CmsEdit {...withTopics({ chosen: ['water'] }, 'W/"p3-2"')} />,
        );

        expect(chip('Water')).toHaveAttribute('aria-pressed', 'true');
        expect(chip('Child')).toHaveAttribute('aria-pressed', 'false');
        await user.click(chip('Child'));
        await user.click(save());
        expect(visit.mock.calls[0]?.[1]?.data).toEqual({
            topics: ['water', 'child'],
            version: 'W/"p3-2"',
        });
    });

    it('follow the page when nothing was picked, and after their own save', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...withTopics()} />);

        rerender(
            <CmsEdit {...withTopics({ chosen: ['water'] }, 'W/"p3-2"')} />,
        );
        expect(chip('Water')).toHaveAttribute('aria-pressed', 'true');
        expect(chip('Heart')).toHaveAttribute('aria-pressed', 'false');

        await user.click(chip('Child'));
        rerender(
            <CmsEdit
                {...withTopics({ chosen: ['water', 'child'] }, 'W/"p3-3"')}
            />,
        );
        expect(save()).toBeDisabled();
        await user.click(chip('Child'));
        await user.click(save());
        expect(visit.mock.calls[0]?.[1]?.data).toEqual({
            topics: ['water'],
            version: 'W/"p3-3"',
        });
    });

    it('keep the picks when only something else of the post changed', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...withTopics()} />);
        await user.click(chip('Child'));

        // The post was published: a newer row, the same topics.
        rerender(<CmsEdit {...withTopics({}, 'W/"p3-2"')} />);
        await user.click(save());

        expect(visit.mock.calls[0]?.[1]?.data).toEqual({
            topics: ['heart', 'child'],
            version: 'W/"p3-2"',
        });
    });

    it('say that a topic is gone, and do not send it again', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<CmsEdit {...withTopics()} />);
        await user.click(chip('Child'));

        const gone = w('en', 'admin_cms.error.topic_gone');
        page({ topics: gone });
        rerender(
            <CmsEdit
                {...withTopics({
                    options: all.options.filter(({ id }) => id !== 'child'),
                })}
            />,
        );

        expect(screen.getAllByText(gone).length).toBeGreaterThan(0);
        expect(
            screen.getByRole('group', { name: 'Topics' }),
        ).toHaveAccessibleDescription(expect.stringContaining(gone));
        await user.click(chip('Water'));
        await user.click(save());
        expect(visit.mock.calls[0]?.[1]?.data).toEqual({
            topics: ['heart', 'water'],
            version: 'W/"p3-1"',
        });
    });

    it('point to the topics page when there are none yet', () => {
        renderKit(<CmsEdit {...withTopics({ options: [], chosen: [] })} />);

        expect(
            screen.getByText('There are no topics yet.'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Blog topics page' }),
        ).toHaveAttribute('href', '/admin/cms/topics');
    });
});
