// One shared paper (plan-WP-18 decisions 14 and 42): the pictures, their short-lived links, and what
// the page does when the server says that the share is over. The server decides; this page asks it
// again one minute before the links end, and takes the paper off the screen at a no.
import { router } from '@inertiajs/react';
import { act, fireEvent, screen, within } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { vaultPageStates } from '@/kit/test/vault-pages';
import SharedItem from './item';

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const states = vaultPageStates['console/shared-records/item'];
const { props } = states.full;
const MINUTE = 60_000;

type Options = {
    only: string[];
    headers: Record<string, string>;
    onStart: () => void;
    onFinish: () => void;
    onSuccess: (page: { component: string }) => void;
    onHttpException: (response: { status: number }) => false;
    onNetworkError: () => false;
};

const asked = () => reload.mock.lastCall?.[0] as unknown as Options;

/** The server's answer to the last question. */
function answer(how: 'yes' | 'offline' | number) {
    act(() => {
        if (how === 'yes') {
            // This page again: another one would open at its top.
            asked().onSuccess({ component: 'test' });
        } else if (how === 'offline') {
            asked().onNetworkError();
        } else {
            asked().onHttpException({ status: how });
        }
        asked().onFinish();
    });
}

function later(ms: number) {
    act(() => {
        vi.advanceTimersByTime(ms);
    });
}

/** The same three pages with new links, as a reload brings them. */
const freshPages = () =>
    props.pages.map((picture) => ({ ...picture, url: `${picture.url}-new` }));

const pictures = () => screen.getAllByRole<HTMLImageElement>('img');

let hidden = false;

function showTab(shown: boolean) {
    hidden = !shown;
    act(() => {
        document.dispatchEvent(new Event('visibilitychange'));
    });
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    hidden = false;
    vi.spyOn(document, 'hidden', 'get').mockImplementation(() => hidden);
    signedIn({}, '/console/shared-records/p1/items/i1');
});

afterEach(() => {
    vi.useRealTimers();
});

describe.each(looks)('a shared paper, %s, %s', (locale, theme) => {
    it.each(['full', 'empty'] as const)(
        'has no axe violation: %s',
        async (name) => {
            wear(theme);
            const { container } = renderKit(
                <SharedItem {...states[name].props} />,
                { locale },
            );

            await expectNoAxeViolations(container);
        },
    );
});

describe('a shared paper', () => {
    it('shows what it is, whose it is, and every page in order', () => {
        renderKit(<SharedItem {...props} />);

        expect(
            screen.getByRole('heading', { level: 1, name: 'Blood test' }),
        ).toBeInTheDocument();
        const about = screen.getByRole('region', { name: 'About this paper' });
        expect(about).toHaveTextContent('PatientRahima Begum');
        expect(about).toHaveTextContent('KindReport');
        expect(about).toHaveTextContent('Date on the paper01/12/2026');
        expect(
            screen.getByRole('link', { name: "Back to the patient's papers" }),
        ).toHaveAttribute('href', '/console/shared-records/p1');

        expect(pictures().map((picture) => picture.alt)).toEqual([
            'Blood test, page 1 of 3',
            'Blood test, page 2 of 3',
            'Blood test, page 3 of 3',
        ]);
        expect(pictures()[1]).toHaveAttribute('src', props.pages[1].url);
        // A page far below is asked for when the doctor comes near it.
        expect(pictures()[1]).toHaveAttribute('loading', 'lazy');
        expect(pictures()[1]).toHaveAttribute('width', '1414');
    });

    it('offers no download and no link to a file', () => {
        const { container } = renderKit(<SharedItem {...props} />);

        expect(screen.queryByText(/download|pdf/i)).not.toBeInTheDocument();
        expect(container.querySelector('a[href*="/files/"]')).toBeNull();
        expect(container.querySelector('a[download]')).toBeNull();
    });

    it('says when a paper has no picture', () => {
        renderKit(<SharedItem {...states.empty.props} />);

        expect(
            screen.getByText('This paper has no picture'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(
            screen.queryByRole('group', { name: 'Size of the pages' }),
        ).not.toBeInTheDocument();
    });

    it('goes to a page with the keyboard focus on it', () => {
        const into = vi.fn();
        Element.prototype.scrollIntoView = into;
        renderKit(<SharedItem {...props} />);
        fireEvent.click(screen.getByRole('button', { name: 'Go to page 3' }));

        expect(into).toHaveBeenCalled();
        expect(document.activeElement).toBe(pictures()[2].closest('figure'));
    });

    it('makes the pages bigger and smaller', () => {
        renderKit(<SharedItem {...props} />);
        const size = within(
            screen.getByRole('group', { name: 'Size of the pages' }),
        );

        expect(size.getByRole('status')).toHaveTextContent('100%');
        expect(size.getByRole('button', { name: 'Smaller' })).toBeDisabled();
        fireEvent.click(size.getByRole('button', { name: 'Bigger' }));
        expect(size.getByRole('status')).toHaveTextContent('150%');
        fireEvent.click(size.getByRole('button', { name: 'Smaller' }));
        expect(size.getByRole('status')).toHaveTextContent('100%');
    });
});

describe('the known end of the share', () => {
    const nearly = { ...props, secondsLeft: 90 };

    it('asks the server at that moment, and takes the paper away at a no', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...nearly} />);
        later(89_000);
        expect(reload).not.toHaveBeenCalled();
        later(1_000);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(asked().headers).toEqual({ 'X-Dorodi-Poll': '1' });
        answer(404);

        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'You can no longer open this',
        );
    });

    it.each(['offline', 500] as const)(
        'takes the paper away also when no answer comes: %s',
        (how) => {
            vi.useFakeTimers();
            renderKit(<SharedItem {...nearly} />);
            later(90_000);
            answer(how);

            expect(screen.queryByRole('img')).not.toBeInTheDocument();
            expect(screen.getByRole('alert')).toHaveTextContent(
                'You can no longer open this',
            );
        },
    );

    it('stays open when the patient has given a later end', () => {
        vi.useFakeTimers();
        const { rerender } = renderKit(<SharedItem {...nearly} />);
        later(90_000);
        answer('yes');
        rerender(
            <SharedItem {...nearly} secondsLeft={3600} pages={freshPages()} />,
        );
        later(60_000);

        expect(pictures()).toHaveLength(3);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('asks in a tab nobody looks at too', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...nearly} />);
        showTab(false);
        later(90_000);

        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('waits for an end that is further away than a timer can count', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...props} secondsLeft={30 * 24 * 3600} />);
        showTab(false);
        later(60 * MINUTE);

        expect(reload).not.toHaveBeenCalled();
        expect(pictures()).toHaveLength(3);
    });
});

// Second walk of 26 Dec, N1: the clock of the device was set back and the paper stayed open for good. The timers of the browser
// here count on whatever the clock shows, as they do in a browser.
describe('a clock that is not right', () => {
    const nearly = { ...props, secondsLeft: 90 };
    const HOUR = 60 * MINUTE;
    const moveClock = (ms: number) => vi.setSystemTime(Date.now() + ms);

    it('set back: the paper goes at the known end all the same', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...nearly} />);
        later(10_000);
        moveClock(-HOUR);
        later(79_000);
        expect(reload).not.toHaveBeenCalled();
        later(1_000);
        expect(reload).toHaveBeenCalledTimes(1);
        answer(404);

        expect(screen.queryByRole('img')).not.toBeInTheDocument();
    });

    it('set back: the question before the links end is asked all the same, so an early stop is noticed', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...props} />);
        moveClock(-HOUR);
        later(4.5 * MINUTE);

        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('set forward: it asks too early, and a yes keeps the paper', () => {
        vi.useFakeTimers();
        const { rerender } = renderKit(
            <SharedItem {...props} secondsLeft={1800} />,
        );
        moveClock(HOUR);
        later(15_000);
        expect(reload).toHaveBeenCalledTimes(1);
        answer('yes');
        rerender(
            <SharedItem {...props} secondsLeft={1785} pages={freshPages()} />,
        );
        later(MINUTE);

        expect(pictures()).toHaveLength(3);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('set back, and the device slept later: the paper goes soon after it wakes', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...props} secondsLeft={2 * 3600} />);
        showTab(false);
        moveClock(-5 * HOUR);
        later(MINUTE);
        moveClock(3 * HOUR);
        later(15_000);

        expect(reload).toHaveBeenCalledTimes(1);
    });

    // The timers and performance.now() can stand still while a device sleeps: only the clock has moved.
    it('a device that slept over the end: the paper goes soon after it wakes', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...props} secondsLeft={2 * 3600} />);
        showTab(false);
        later(MINUTE);
        moveClock(3 * HOUR);
        later(15_000);

        expect(reload).toHaveBeenCalledTimes(1);
    });
});

describe('the links of a shared paper', () => {
    it('asks for new ones a minute before they end, and that is no activity', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...props} />);

        later(3.5 * MINUTE);
        expect(reload).not.toHaveBeenCalled();

        later(MINUTE);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(asked().only).toEqual(['pages']);
        // IdleTimeout: an open paper alone never keeps a doctor signed in.
        expect(asked().headers).toEqual({ 'X-Dorodi-Poll': '1' });
    });

    it('keeps a page that is on the screen and gives the rest the new links', () => {
        const { rerender } = renderKit(<SharedItem {...props} />);
        fireEvent.load(pictures()[0]);
        const pages = freshPages();
        rerender(<SharedItem {...props} pages={pages} />);

        expect(
            pictures().map((picture) => picture.getAttribute('src')),
        ).toEqual([props.pages[0].url, pages[1].url, pages[2].url]);
    });

    it('counts again from the moment the new links arrive', () => {
        vi.useFakeTimers();
        const { rerender } = renderKit(<SharedItem {...props} />);
        later(4.5 * MINUTE);
        answer('yes');
        rerender(<SharedItem {...props} pages={freshPages()} />);

        later(3.5 * MINUTE);
        expect(reload).toHaveBeenCalledTimes(1);
        later(MINUTE);
        expect(reload).toHaveBeenCalledTimes(2);
    });

    it('asks nothing in a tab nobody looks at, and at once when the doctor comes back', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...props} />);
        showTab(false);
        later(60 * MINUTE);
        expect(reload).not.toHaveBeenCalled();

        showTab(true);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('takes the paper away when the server says 404, and names no reason', async () => {
        vi.useFakeTimers();
        const { container } = renderKit(<SharedItem {...props} />);
        fireEvent.load(pictures()[0]);
        later(4.5 * MINUTE);
        answer(404);

        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(container).not.toHaveTextContent('Blood test');
        // The signed-in doctor's own name stays in the frame; the patient is not named in the page.
        expect(container.querySelector('main')).not.toHaveTextContent(
            'Rahima Begum',
        );
        // A 404 has many causes (the end of the share, the patient's own stop, a doctor who is not
        // approved now), so the whole block is these words and the way to the list.
        expect(screen.getByRole('alert').textContent).toBe(
            [
                'You can no longer open this',
                'Go back to the list to see what is shared with you now.',
                'Back to Shared with me',
            ].join(''),
        );
        expect(
            screen.getByRole('link', { name: 'Back to Shared with me' }),
        ).toHaveAttribute('href', '/console/shared-records');

        later(30 * MINUTE);
        expect(reload).toHaveBeenCalledTimes(1);
        vi.useRealTimers();
        await expectNoAxeViolations(container);
    });

    it('takes the paper away when the doctor may not read records any more', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...props} />);
        later(4.5 * MINUTE);
        answer(403);

        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'You do not have permission',
        );
    });

    it('says that it could not ask, keeps the pages, and asks again by itself', () => {
        vi.useFakeTimers();
        renderKit(<SharedItem {...props} />);
        fireEvent.load(pictures()[0]);
        later(4.5 * MINUTE);
        answer('offline');

        expect(
            screen.getByText(
                'We could not check whether this paper is still shared with you',
            ),
        ).toBeInTheDocument();
        expect(pictures()).toHaveLength(3);

        later(MINUTE);
        expect(reload).toHaveBeenCalledTimes(2);
        answer('yes');
        expect(
            screen.queryByText(/We could not check/),
        ).not.toBeInTheDocument();
    });

    it('asks at once for a picture that does not open, and then says which page', () => {
        const { rerender } = renderKit(<SharedItem {...props} />);
        fireEvent.error(pictures()[1]);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(screen.queryByText('This page did not open')).toBeNull();

        answer('yes');
        rerender(<SharedItem {...props} pages={freshPages()} />);
        expect(pictures()).toHaveLength(3);
        fireEvent.error(pictures()[1]);

        // No circle of questions: from here the doctor decides.
        expect(reload).toHaveBeenCalledTimes(1);
        const page = screen.getByRole('figure', { name: 'Page 2 of 3' });
        expect(page).toHaveTextContent('This page did not open');
        fireEvent.click(
            within(page).getByRole('button', { name: 'Try again' }),
        );
        expect(reload).toHaveBeenCalledTimes(2);
        answer('yes');
        rerender(<SharedItem {...props} pages={freshPages()} />);
        expect(pictures()).toHaveLength(3);
    });

    it('says that a picture did not open when the question fails too', () => {
        renderKit(<SharedItem {...props} />);
        fireEvent.error(pictures()[1]);
        answer('offline');

        expect(
            screen.getByRole('figure', { name: 'Page 2 of 3' }),
        ).toHaveTextContent('This page did not open');
    });
});
