// The player of the health videos (plan-WP-10 decision 24a). jsdom plays nothing, so the element's own part (load, play,
// its events) is played by the test; the real thing is the video journey and the try on a phone.
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { siteProps } from '@/kit/test/site-props';
import type { Locale } from '@/types/ui-kit';
import { PlayRefused, VideoPlayer } from './index';

const calls: string[] = [];
const wide = { width: 1440, height: 900 };

function onScreen({ width, height }: { width: number; height: number }) {
    vi.spyOn(window.screen, 'width', 'get').mockReturnValue(width);
    vi.spyOn(window.screen, 'height', 'get').mockReturnValue(height);
}

beforeEach(() => {
    calls.length = 0;
    onScreen(wide);
    vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => {
        calls.push('load');
    });
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(
        async () => {
            calls.push('play');
        },
    );
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

/** New addresses at every ask: /standard?n=1, then n=2. */
function addresses() {
    let n = 0;

    return vi.fn(async () => {
        n += 1;
        calls.push('ask');

        return { standard: `/standard?n=${n}`, lowData: `/low?n=${n}` };
    });
}

function show(
    props: Partial<Parameters<typeof VideoPlayer>[0]> = {},
    {
        lowData = false,
        locale = 'en',
    }: { lowData?: boolean; locale?: Locale } = {},
) {
    const shared = siteProps(locale);
    setPageProps({ ...shared, prefs: { ...shared.prefs, low_data: lowData } });
    const onAsk = addresses();

    return {
        onAsk: props.onAsk ?? onAsk,
        ...renderKit(
            <VideoPlayer
                title="Sample: what diabetes is"
                seconds={245}
                poster="/cover/960"
                bytes={{ standard: 56_250_000, lowData: 6_750_000 }}
                onAsk={onAsk}
                allHref="/en/videos"
                {...props}
            />,
            { locale },
        ),
    };
}

const film = () => document.querySelector('video')!;
const playButton = () => screen.getByRole('button', { name: 'Play' });
const quality = (name: RegExp) => screen.getByRole('button', { name });
const src = () => film().getAttribute('src');

async function press() {
    fireEvent.click(playButton());
    await waitFor(() => expect(src()).not.toBeNull());
}

/** The element knows the film and stands at this second. */
function runTo(second: number) {
    fireEvent.loadedMetadata(film());
    fireEvent.playing(film());
    film().currentTime = second;
    fireEvent.timeUpdate(film());
}

/** The answers of the server to the player's own question after a refusal, in order. */
function serverSays(...answers: [status: number, retryAfter?: string][]) {
    const asked = vi.fn(async (_address: string, _init?: RequestInit) => {
        const [status, wait] = answers.shift() ?? [500];

        return new Response(null, {
            status,
            headers: wait ? { 'Retry-After': wait } : {},
        });
    });
    vi.stubGlobal('fetch', asked);

    return asked;
}

const fail = () => act(async () => void fireEvent.error(film()));

describe('before the press', () => {
    it('asks for nothing, shows the cover, the length and both sizes', async () => {
        const { onAsk, container } = show();

        expect(onAsk).not.toHaveBeenCalled();
        expect(src()).toBeNull();
        expect(film()).toHaveAttribute('preload', 'none');
        expect(film()).toHaveAttribute('poster', '/cover/960');
        expect(film()).toHaveAttribute('playsinline');
        expect(film()).not.toHaveAttribute('autoplay');
        expect(film().getAttribute('controlslist')).toBe('nodownload');
        expect(playButton()).toBeEnabled();
        expect(screen.getByText('Length 4:05')).toBeInTheDocument();
        expect(quality(/^Low data, 6.8 MB$/)).toBeVisible();
        expect(quality(/^Standard, 56 MB$/)).toBeVisible();
        await expectNoAxeViolations(container);
    });

    it('without a cover the title stands on a plain tile', () => {
        show({ poster: null });

        expect(film()).not.toHaveAttribute('poster');
        expect(screen.getByText('Sample: what diabetes is')).toBeVisible();
    });

    it('prints the captions track when there is one', () => {
        show({ captions: { src: '/captions.vtt', language: 'bn' } });
        const track = film().querySelector('track')!;

        expect(track.getAttribute('kind')).toBe('captions');
        expect(track.getAttribute('src')).toBe('/captions.vtt');
        expect(track.getAttribute('srclang')).toBe('bn');
    });

    it('has no track otherwise', () => {
        show();
        expect(film().querySelector('track')).toBeNull();
    });

    it('speaks Bangla', async () => {
        const { container } = show({}, { locale: 'bn' });

        expect(screen.getByRole('button', { name: 'চালান' })).toBeEnabled();
        await expectNoAxeViolations(container);
    });
});

describe('which file comes first', () => {
    it.each([
        ['a wide screen', wide, false, 'standard'],
        ['a phone', { width: 390, height: 844 }, false, 'low'],
        ['a phone held sideways', { width: 844, height: 390 }, false, 'low'],
        ['a tablet', { width: 768, height: 1024 }, false, 'standard'],
        ['a wide screen with low data', wide, true, 'low'],
    ])('%s', async (_name, size, lowData, wanted) => {
        onScreen(size);
        show({}, { lowData });

        expect(quality(/^Low data/)).toHaveAttribute(
            'aria-pressed',
            String(wanted === 'low'),
        );
        expect(quality(/^Standard/)).toHaveAttribute(
            'aria-pressed',
            String(wanted === 'standard'),
        );
        await press();
        expect(src()).toBe(`/${wanted}?n=1`);
    });

    it('a quality chosen before the press fetches nothing and is the one that plays', async () => {
        const { onAsk } = show();
        fireEvent.click(quality(/^Low data/));

        expect(quality(/^Low data/)).toHaveAttribute('aria-pressed', 'true');
        expect(onAsk).not.toHaveBeenCalled();
        await press();
        expect(src()).toBe('/low?n=1');
    });
});

describe('the press', () => {
    it('calls load() inside the click, before it asks, then plays with the normal controls', async () => {
        show();
        fireEvent.click(playButton());

        // Nothing was awaited yet: this is still the click.
        expect(calls).toEqual(['load', 'ask']);
        expect(screen.getByRole('button', { name: 'Loading' })).toBeDisabled();
        await waitFor(() => expect(calls).toEqual(['load', 'ask', 'play']));
        expect(film().controls).toBe(true);
        expect(screen.queryByRole('button', { name: 'Play' })).toBeNull();
        // The pressed button is gone: the keyboard goes on with the film.
        await waitFor(() => expect(document.activeElement).toBe(film()));
    });

    it('a browser that will not start by itself keeps its controls and no message', async () => {
        vi.spyOn(HTMLMediaElement.prototype, 'play').mockRejectedValue(
            new DOMException('no', 'NotAllowedError'),
        );
        show();
        await press();

        expect(film().controls).toBe(true);
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('a second change of quality keeps the second and asks for no new address', async () => {
        const { onAsk } = show();
        await press();
        runTo(42);

        fireEvent.click(quality(/^Low data/));
        await waitFor(() => expect(src()).toBe('/low?n=1'));
        // The element begins at 0 with a new address and says so: that is not where the visitor is.
        film().currentTime = 0;
        fireEvent.timeUpdate(film());
        fireEvent.loadedMetadata(film());

        expect(film().currentTime).toBe(42);
        expect(onAsk).toHaveBeenCalledTimes(1);
    });
});

describe('a piece is refused', () => {
    it('asks the same address for two bytes, and nothing else', async () => {
        const asked = serverSays([500]);
        show();
        await press();
        await fail();

        expect(asked).toHaveBeenCalledTimes(1);
        expect(asked.mock.calls[0]![0]).toBe('/standard?n=1');
        expect(new Headers(asked.mock.calls[0]![1]?.headers).get('Range')).toBe(
            'bytes=0-1',
        );
    });

    it('403: asks for a new address once and goes on at the same second', async () => {
        serverSays([403], [403]);
        const { onAsk } = show();
        await press();
        runTo(97);
        await fail();

        await waitFor(() => expect(src()).toBe('/standard?n=2'));
        fireEvent.loadedMetadata(film());
        expect(film().currentTime).toBe(97);
        expect(onAsk).toHaveBeenCalledTimes(2);

        // A second one without a second of film between them is the end of it.
        await fail();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'The video could not be loaded',
        );
        expect(onAsk).toHaveBeenCalledTimes(2);
    });

    it('403 again after the film ran on: another new address (a long pause, twice)', async () => {
        serverSays([403], [403]);
        const { onAsk } = show();
        await press();
        runTo(10);
        await fail();
        await waitFor(() => expect(src()).toBe('/standard?n=2'));
        runTo(20);
        await fail();

        await waitFor(() => expect(src()).toBe('/standard?n=3'));
        expect(onAsk).toHaveBeenCalledTimes(3);
    });

    it('429: says how long, waits, goes on by itself, three times and no more', async () => {
        serverSays([429, '7'], [429, '7'], [429, '7'], [429, '7']);
        show();
        await press();
        runTo(30);
        vi.useFakeTimers();

        for (let round = 1; round <= 3; round++) {
            calls.length = 0;
            await fail();
            expect(screen.getByRole('status')).toHaveTextContent(
                'Too many people are watching from your network. Trying again in 7 seconds',
            );
            await act(() => vi.advanceTimersByTimeAsync(6_900));
            expect(calls).toEqual([]);
            await act(() => vi.advanceTimersByTimeAsync(200));
            expect(calls).toEqual(['play']);
        }
        fireEvent.loadedMetadata(film());
        expect(film().currentTime).toBe(30);

        await fail();
        expect(screen.getByRole('alert')).toHaveTextContent(
            'The video could not be loaded',
        );
    });

    it.each([
        ['no header', undefined, 30],
        ['a word', 'soon', 30],
        ['an hour', '3600', 120],
        ['nothing', '0', 1],
    ])('429 with %s waits %s, %i seconds', async (_name, header, seconds) => {
        serverSays([429, header]);
        show();
        await press();
        await fail();

        expect(screen.getByRole('status')).toHaveTextContent(
            `in ${seconds} seconds`,
        );
    });

    it('404: no longer available, a link to all videos, no second try', async () => {
        serverSays([404]);
        const { container } = show();
        await press();
        await fail();

        expect(screen.getByRole('alert')).toHaveTextContent(
            'This video is no longer available',
        );
        expect(
            screen.getByRole('link', { name: 'All videos' }),
        ).toHaveAttribute('href', '/en/videos');
        expect(screen.queryAllByRole('button')).toEqual([]);
        await expectNoAxeViolations(container);
    });

    it.each([[206], [400], [416], [500]])(
        '%i: could not be loaded, and "Try again" starts over at the same second',
        async (status) => {
            serverSays([status]);
            show();
            await press();
            runTo(55);
            await fail();
            calls.length = 0;

            fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
            // load() sets the element back to 0, which it reports.
            film().currentTime = 0;
            fireEvent.timeUpdate(film());
            await waitFor(() => expect(src()).toBe('/standard?n=2'));
            fireEvent.loadedMetadata(film());

            expect(calls).toEqual(['load', 'ask', 'play']);
            expect(film().currentTime).toBe(55);
        },
    );

    it('no answer at all is the same', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(() => Promise.reject(new TypeError('offline'))),
        );
        show();
        await press();
        await fail();

        expect(screen.getByRole('alert')).toHaveTextContent(
            'The video could not be loaded',
        );
    });

    it('an error of an element without an address is not a refusal', async () => {
        const asked = serverSays([404]);
        show();
        await fail();

        expect(asked).not.toHaveBeenCalled();
        expect(playButton()).toBeEnabled();
    });
});

describe('the address itself is refused', () => {
    it.each([
        [new PlayRefused(404), 'This video is no longer available'],
        [new PlayRefused(0), 'The video could not be loaded'],
        [new Error('anything'), 'The video could not be loaded'],
    ])('%s', async (error, words) => {
        show({ onAsk: vi.fn(() => Promise.reject(error)) });
        fireEvent.click(playButton());

        expect(await screen.findByRole('alert')).toHaveTextContent(words);
        expect(src()).toBeNull();
    });

    it('429: waits and asks again', async () => {
        vi.useFakeTimers();
        const onAsk = vi
            .fn(async () => ({ standard: '/s', lowData: '/l' }))
            .mockRejectedValueOnce(new PlayRefused(429, '5'));
        show({ onAsk });
        await act(async () => void fireEvent.click(playButton()));
        expect(screen.getByRole('status')).toHaveTextContent('in 5 seconds');

        await act(() => vi.advanceTimersByTimeAsync(5_000));
        expect(onAsk).toHaveBeenCalledTimes(2);
        expect(src()).toBe('/s');
    });
});

it('a page that is left stops the film and drops the answer that comes late', async () => {
    let answer: (addresses: {
        standard: string;
        lowData: string;
    }) => void = () => undefined;
    const { unmount } = show({
        onAsk: () => new Promise((resolve) => (answer = resolve)),
    });
    fireEvent.click(playButton());
    const element = film();
    unmount();
    await act(async () => answer({ standard: '/s', lowData: '/l' }));

    expect(element.getAttribute('src')).toBeNull();
    expect(calls).not.toContain('play');
});

it('a film that runs is stopped when its page is left', async () => {
    const { unmount } = show();
    await press();
    const element = film();
    calls.length = 0;
    unmount();

    expect(element.getAttribute('src')).toBeNull();
    expect(calls).toEqual(['load']);
});
