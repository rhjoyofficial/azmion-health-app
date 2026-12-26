// The recording of a patient (kit/media/voice-player.tsx): one fetch, one line in the access log, however often it is heard; the
// blob is given back; and every way it can fail says its own words.
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { VoicePlayer } from './voice-player';
import type { VoicePlayerProps } from './voice-player';

const props: VoicePlayerProps = {
    url: '/sound/1?signature=a',
    recordedAt: '2027-01-16T12:00:00Z',
    label: 'The recording of the patient',
};
const fetched = vi.fn<typeof fetch>();
const play = vi.fn<() => Promise<void>>();
const canPlay = vi.fn<(type: string) => CanPlayTypeResult>();
const made = vi.fn<(blob: Blob) => string>();
const givenBack = vi.fn<(url: string) => void>();

const sound = (type = 'audio/mp4') =>
    new Response('sound', { status: 200, headers: { 'Content-Type': type } });
const refused = (status: number) => new Response('', { status });
const word = (key: string) => w('en', `booking.sound.${key}`);
const listen = () =>
    userEvent.click(screen.getByRole('button', { name: word('listen') }));
const controls = () => screen.queryByLabelText(props.label);

beforeEach(() => {
    vi.clearAllMocks();
    let count = 0;
    fetched.mockImplementation(() => Promise.resolve(sound()));
    play.mockResolvedValue();
    canPlay.mockReturnValue('maybe');
    made.mockImplementation(() => `blob:${++count}`);
    vi.stubGlobal('fetch', fetched);
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(play);
    vi.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockImplementation(
        canPlay,
    );
    URL.createObjectURL = made as typeof URL.createObjectURL;
    URL.revokeObjectURL = givenBack;
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('one fetch', () => {
    it('asks for nothing before "Listen", then once, and plays from memory', async () => {
        const { container } = renderKit(<VoicePlayer {...props} />);

        expect(fetched).not.toHaveBeenCalled();
        expect(controls()).toBeNull();
        await listen();

        await waitFor(() => expect(play).toHaveBeenCalledTimes(1));
        expect(controls()).toHaveAttribute('src', 'blob:1');
        expect(controls()).toHaveAttribute('controls');
        expect(controls()).toHaveAttribute('controlslist', 'nodownload');

        // To the end, back, and again: all of it from memory.
        const audio = controls() as HTMLAudioElement;
        fireEvent.ended(audio);
        fireEvent.seeking(audio);
        fireEvent.play(audio);
        expect(fetched).toHaveBeenCalledTimes(1);
        await expectNoAxeViolations(container);
    });

    it('is one for two presses on a slow line', async () => {
        let answer: (response: Response) => void = () => undefined;
        fetched.mockImplementation(
            () => new Promise((resolve) => (answer = resolve)),
        );
        renderKit(<VoicePlayer {...props} />);
        await listen();
        await listen();
        act(() => answer(sound()));

        // Until it plays: a test that ends earlier leaves play() to the real element, which has none here.
        await waitFor(() => expect(play).toHaveBeenCalled());
        expect(controls()).not.toBeNull();
        expect(fetched).toHaveBeenCalledTimes(1);
    });

    it('leaves the controls ready when the browser refuses to start by itself', async () => {
        play.mockRejectedValue(new DOMException('no', 'NotAllowedError'));
        renderKit(<VoicePlayer {...props} />);
        await listen();

        await waitFor(() => expect(play).toHaveBeenCalled());
        expect(controls()).toBeInTheDocument();
        expect(screen.queryByRole('alert')).toBeNull();
    });
});

describe('the memory', () => {
    it('is given back when the page is left', async () => {
        const { unmount } = renderKit(<VoicePlayer {...props} />);
        await listen();
        await waitFor(() => expect(controls()).not.toBeNull());
        expect(givenBack).not.toHaveBeenCalled();
        unmount();

        expect(givenBack).toHaveBeenCalledExactlyOnceWith('blob:1');
    });

    it('is given back for a new recording, which begins again; a new address alone changes nothing', async () => {
        const { rerender } = renderKit(<VoicePlayer {...props} />);
        await listen();
        await waitFor(() => expect(controls()).not.toBeNull());

        rerender(<VoicePlayer {...props} url="/sound/1?signature=b" />);
        expect(controls()).toHaveAttribute('src', 'blob:1');

        rerender(
            <VoicePlayer
                {...props}
                url="/sound/2?signature=c"
                recordedAt="2027-01-16T13:00:00Z"
            />,
        );
        expect(controls()).toBeNull();
        expect(givenBack).toHaveBeenCalledExactlyOnceWith('blob:1');
        await listen();
        expect(fetched.mock.lastCall?.[0]).toBe('/sound/2?signature=c');
    });

    it('is never taken when the answer comes after the page was left', async () => {
        let answer: (response: Response) => void = () => undefined;
        fetched.mockImplementation(
            () => new Promise((resolve) => (answer = resolve)),
        );
        const { unmount } = renderKit(<VoicePlayer {...props} />);
        await listen();
        unmount();
        expect(fetched.mock.lastCall?.[1]?.signal?.aborted).toBe(true);
        answer(sound());
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(made).not.toHaveBeenCalled();
    });
});

describe('what can go wrong', () => {
    it.each([
        ['the type is unknown here', () => canPlay.mockReturnValue('')],
        ['the file cannot be read', () => undefined],
    ])('says that this device cannot play it: %s', async (_name, prepare) => {
        prepare();
        renderKit(<VoicePlayer {...props} />);
        await listen();
        const audio = controls();

        if (audio !== null) {
            fireEvent.error(audio);
        }

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'This device cannot play this recording. Open it on a computer or another phone.',
        );
        expect(controls()).toBeNull();
        expect(screen.queryByRole('button')).toBeNull();
        expect(givenBack).toHaveBeenCalledTimes(made.mock.calls.length);
    });

    it('asks once for a new link when the old one has run out, and plays', async () => {
        fetched.mockResolvedValueOnce(refused(403));
        const renew = vi.fn(() => Promise.resolve('/sound/1?signature=new'));
        renderKit(<VoicePlayer {...props} renew={renew} />);
        await listen();

        await waitFor(() => expect(controls()).not.toBeNull());
        expect(renew).toHaveBeenCalledTimes(1);
        expect(fetched.mock.calls.map(([url]) => url)).toEqual([
            props.url,
            '/sound/1?signature=new',
        ]);
    });

    it.each([
        ['expired', () => Promise.resolve(refused(403))],
        ['gone', () => Promise.resolve(refused(404))],
        ['lost', () => Promise.reject(new TypeError('Failed to fetch'))],
        ['lost', () => Promise.resolve(refused(500))],
        ['expired', () => Promise.resolve(sound('text/html'))],
    ] as const)('says "%s" and offers another try', async (key, answer) => {
        fetched.mockImplementation(answer);
        renderKit(
            <VoicePlayer {...props} renew={() => Promise.resolve(null)} />,
        );
        await listen();

        expect(await screen.findByRole('alert')).toHaveTextContent(word(key));
        fetched.mockImplementation(() => Promise.resolve(sound()));
        await userEvent.click(
            screen.getByRole('button', { name: word('try_again') }),
        );
        await waitFor(() => expect(controls()).not.toBeNull());
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('goes no second time to the server for a dead line', async () => {
        fetched.mockRejectedValue(new TypeError('Failed to fetch'));
        const renew = vi.fn(() => Promise.resolve('/new'));
        renderKit(<VoicePlayer {...props} renew={renew} />);
        await listen();

        await screen.findByRole('alert');
        expect(fetched).toHaveBeenCalledTimes(1);
        expect(renew).not.toHaveBeenCalled();
    });
});
