// WB-07 and WB-08, the health blog (plan-WP-10 decision 22, lead decisions G1 and G6).
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { siteContentProps } from '@/kit/test/site-fixtures-content';
import { describeSitePage, main, showSitePage } from '@/kit/test/site-page';
import Blog from './blog';
import Post from './post';

describeSitePage(Blog, 'blog');
describeSitePage(Post, 'post');

const props = siteContentProps('en').blog;
const cards = () =>
    main()
        .getAllByRole('listitem')
        .filter((item) => item.querySelector('article') !== null);

describe('the list', () => {
    it('the newest is large on the first page, nine follow in the grid', () => {
        showSitePage(Blog, 'blog');

        expect(main().getAllByRole('article')).toHaveLength(10);
        expect(cards()).toHaveLength(9);
        expect(
            main().getByRole('link', { name: props.posts[0]!.title }),
        ).toHaveAttribute('href', '/en/blog/child-fever');
        // DD/MM/YYYY, the Dhaka day as it came.
        expect(main().getByText('20/12/2026')).toHaveAttribute(
            'datetime',
            '2026-12-20',
        );
        // Decoration: the title says it (contract, SitePostCard).
        expect(main().queryAllByRole('img')).toEqual([]);
        expect(document.querySelectorAll('main article img')).toHaveLength(7);
    });

    it.each([
        ['a topic', { currentTopic: 'child' }],
        ['a later page', { newestHref: '/en/blog' }],
    ])('%s has no large post: ten equal cards', (_name, more) => {
        showSitePage(Blog, 'blog', { props: more });

        expect(cards()).toHaveLength(10);
    });

    it('the topics are links, and the one chosen says so', () => {
        showSitePage(Blog, 'blog', { props: { currentTopic: 'diabetes' } });
        const nav = within(screen.getByRole('navigation', { name: 'Topics' }));

        expect(nav.getByRole('link', { name: 'All' })).toHaveAttribute(
            'href',
            '/en/blog',
        );
        expect(nav.getByRole('link', { name: 'All' })).not.toHaveAttribute(
            'aria-current',
        );
        expect(nav.getByRole('link', { name: 'Diabetes' })).toHaveAttribute(
            'aria-current',
            'page',
        );
        expect(nav.getByRole('link', { name: 'Diabetes' })).toHaveAttribute(
            'href',
            '/en/blog?topic=diabetes',
        );
    });

    it('older and newest are links, each only when there is such a page', () => {
        const { unmount } = showSitePage(Blog, 'blog');
        expect(
            screen.getByRole('link', { name: 'Older posts' }),
        ).toHaveAttribute('href', '/en/blog?cursor=sleep-well');
        expect(screen.queryByRole('link', { name: 'Newest posts' })).toBeNull();
        unmount();

        showSitePage(Blog, 'blog', {
            props: { olderHref: null, newestHref: '/en/blog' },
        });
        expect(screen.queryByRole('link', { name: 'Older posts' })).toBeNull();
        expect(
            screen.getByRole('link', { name: 'Newest posts' }),
        ).toHaveAttribute('href', '/en/blog');
    });

    it('no post yet: the empty state, with no topics and no pages', () => {
        showSitePage(Blog, 'blog', {
            props: { posts: [], topics: [], olderHref: null },
        });

        expect(screen.getByText('There are no posts yet')).toBeVisible();
        expect(main().queryByRole('navigation')).toBeNull();
    });
});

describe('a post', () => {
    const post = siteContentProps('en').post;

    afterEach(() => {
        Reflect.deleteProperty(navigator, 'clipboard');
        Reflect.deleteProperty(navigator, 'share');
    });

    const give = (name: 'clipboard' | 'share', value: unknown) =>
        Object.defineProperty(navigator, name, { configurable: true, value });

    it('its topic above the title, the day, the brand as publisher and no person', () => {
        showSitePage(Post, 'post');
        const topic = screen.getByRole('link', { name: 'Children' });
        const title = screen.getByRole('heading', { level: 1 });

        expect(topic).toHaveAttribute('href', '/en/blog?topic=child');
        expect(
            topic.compareDocumentPosition(title) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(screen.getByText('Published on 20/12/2026')).toBeVisible();
        expect(screen.getByText('Published by Dorodi')).toBeVisible();
    });

    it('the health note and the call to 999 stand under the text', () => {
        showSitePage(Post, 'post');
        const note = screen.getByRole('complementary', {
            name: 'About this text',
        });

        expect(note).toHaveTextContent(post.healthNote);
        expect(
            within(note).getByRole('link', { name: 'Emergency? Call 999' }),
        ).toHaveAttribute('href', 'tel:999');
    });

    it('copies the address that counts, and says so', async () => {
        const writeText = vi.fn(() => Promise.resolve());
        give('clipboard', { writeText });
        showSitePage(Post, 'post');

        fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));
        await waitFor(() =>
            expect(screen.getByText('Link copied')).toBeVisible(),
        );
        expect(writeText).toHaveBeenCalledWith(post.seo.canonical);
        expect(screen.queryByRole('button', { name: 'Share' })).toBeNull();
    });

    it('a browser that cannot copy: the address itself is shown', async () => {
        give('clipboard', undefined);
        showSitePage(Post, 'post');

        fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));
        await waitFor(() =>
            expect(screen.getByText(post.seo.canonical!)).toBeVisible(),
        );
    });

    it('a phone with a share sheet gets a button for it', () => {
        const share = vi.fn(() => Promise.reject(new Error('closed')));
        give('share', share);
        showSitePage(Post, 'post');

        fireEvent.click(screen.getByRole('button', { name: 'Share' }));
        expect(share).toHaveBeenCalledWith({
            title: post.title,
            url: post.seo.canonical,
        });
    });
});
