// WB-06, questions and answers (plan-WP-10 decision 21, lead decision G7): search and topics look through
// the page alone, and nothing typed leaves it.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { describeSitePage, main, showSitePage } from '@/kit/test/site-page';
import Faq from './faq';

describeSitePage(Faq, 'faq');

const topicHeadings = () =>
    main()
        .queryAllByRole('heading', { level: 2 })
        .map((heading) => heading.textContent);
const search = () =>
    screen.getByRole('searchbox', { name: 'Search the questions' });
const chip = (name: string) => screen.getByRole('button', { name });

describe('the questions', () => {
    it('stand under their topics, the first one open', () => {
        showSitePage(Faq, 'faq');

        expect(topicHeadings()).toEqual([
            'Seeing a doctor',
            'Prescriptions',
            'Your information',
        ]);
        expect(chip('What if my network is weak?')).toHaveAttribute(
            'aria-expanded',
            'true',
        );
        expect(chip('Can I book for my parents?')).toHaveAttribute(
            'aria-expanded',
            'false',
        );
    });

    it('a topic leaves its own questions; "All" brings the others back', async () => {
        const user = userEvent.setup();
        showSitePage(Faq, 'faq');

        await user.click(chip('Your information'));
        expect(topicHeadings()).toEqual(['Your information']);
        expect(chip('Your information')).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        expect(main().getByRole('status')).toHaveTextContent(
            '2 questions found',
        );

        await user.click(chip('All'));
        expect(topicHeadings()).toHaveLength(3);
        expect(main().getByRole('status')).toBeEmptyDOMElement();
    });

    it('the search finds words of a question and of an answer, however typed', async () => {
        const get = vi.spyOn(router, 'get');
        const before = window.location.href;
        const user = userEvent.setup();
        showSitePage(Faq, 'faq');

        await user.type(search(), '  HOSPITAL   999 ');
        expect(topicHeadings()).toEqual(['Seeing a doctor']);
        expect(main().getByRole('status')).toHaveTextContent(
            '1 question found',
        );
        expect(chip('What do I do in an emergency?')).toBeVisible();

        // Nothing went to the server, and the address is the same.
        expect(get).not.toHaveBeenCalled();
        expect(window.location.href).toBe(before);
    });

    it('Bangla is found in either form of its letters', async () => {
        const user = userEvent.setup();
        showSitePage(Faq, 'faq', { locale: 'bn' });
        const box = screen.getByRole('searchbox');

        // The same word with the letter in one piece, and as a letter with a dot.
        const start = '\u0985\u09AC\u09B8\u09CD\u09A5\u09BE';
        for (const word of [`${start}\u09DF`, `${start}\u09AF\u09BC`]) {
            await user.clear(box);
            await user.type(box, word);
            expect(topicHeadings()).toHaveLength(1);
        }
    });

    it('nothing found: words that say so, and one press back to all', async () => {
        const user = userEvent.setup();
        showSitePage(Faq, 'faq');

        await user.type(search(), 'zzz');
        expect(
            screen.getByText('No question matches these words'),
        ).toBeVisible();
        expect(topicHeadings()).toEqual([]);

        await user.click(chip('See all questions'));
        expect(topicHeadings()).toHaveLength(3);
        expect(search()).toHaveValue('');
    });
});

it('no question at all: the empty state, without a search', () => {
    showSitePage(Faq, 'faq', { props: { topics: [] } });

    expect(
        screen.getByText('Questions and answers are being prepared'),
    ).toBeVisible();
    expect(screen.queryByRole('searchbox')).toBeNull();
});

it('the place of the number stands in the page before there is a number, so a screen reader hears the first one', async () => {
    const user = userEvent.setup();
    showSitePage(Faq, 'faq');
    const place = main().getByRole('status');

    // Not taken out of the page while it is empty: a region that comes together with its words is not read.
    expect(place).toBeEmptyDOMElement();
    expect(place.className).not.toMatch(/hidden/);

    await user.type(search(), 'network');
    expect(main().getByRole('status')).toBe(place);
    expect(place).toHaveTextContent('question found');

    await user.type(search(), 'zzz');
    expect(main().getByRole('status')).toBe(place);
    expect(place).toHaveTextContent('No question matches these words');
});
