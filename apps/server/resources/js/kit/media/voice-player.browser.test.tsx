// The player in a real browser: a real sound out of memory plays and can be jumped in although the server knows no byte ranges, the
// words for a device that cannot, and the look at 360 with text of 130 %.
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import { VoicePlayer } from './voice-player';

/** Three seconds of silence as a WAV file: no codec that one browser has and another has not. */
function wav(seconds = 3): Uint8Array<ArrayBuffer> {
    const rate = 8000;
    const size = rate * seconds;
    const bytes = new Uint8Array(44 + size).fill(128);
    const view = new DataView(bytes.buffer);
    const text = (at: number, word: string) =>
        Array.from(word).forEach((letter, i) =>
            view.setUint8(at + i, letter.charCodeAt(0)),
        );
    text(0, 'RIFF');
    view.setUint32(4, 36 + size, true);
    text(8, 'WAVEfmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, 1, true);
    view.setUint32(24, rate, true);
    view.setUint32(28, rate, true);
    view.setUint16(32, 1, true);
    view.setUint16(34, 8, true);
    text(36, 'data');
    view.setUint32(40, size, true);

    return bytes;
}

const answer = (body: BodyInit, type: string) => {
    const real = window.fetch;
    const asked = vi.fn();
    vi.spyOn(window, 'fetch').mockImplementation((input, init) => {
        if (input !== '/sound') {
            return real(input, init);
        }

        asked();

        // The headers the file route really sends (FileStore::serve): they bind the file, not the page that plays it.
        return Promise.resolve(
            new Response(body, {
                headers: {
                    'Content-Type': type,
                    'Content-Security-Policy': "default-src 'none'; sandbox",
                    'X-Content-Type-Options': 'nosniff',
                },
            }),
        );
    });

    return asked;
};
const node = (
    <main className="p-4">
        <h1>Test</h1>
        <VoicePlayer
            url="/sound"
            recordedAt="2027-01-16T12:00:00Z"
            label="The recording"
        />
    </main>
);
const press = (locale: 'bn' | 'en') =>
    userEvent.click(
        page.getByRole('button', { name: w(locale, 'booking.sound.listen') }),
    );

afterEach(() => vi.restoreAllMocks());

it('plays from memory, jumps and plays again with one fetch', async () => {
    const asked = answer(wav(), 'audio/wav');
    await renderKitPage(node);
    await press('en');
    const audio = () => document.querySelector('audio');

    await expect.poll(() => audio()?.src.startsWith('blob:')).toBe(true);
    await expect.poll(() => Math.round(audio()?.duration ?? 0)).toBe(3);
    await expect.poll(() => (audio()?.currentTime ?? 0) > 0).toBe(true);

    for (const at of [2, 0.5]) {
        audio()!.currentTime = at;
        await expect.poll(() => audio()?.seeking).toBe(false);
        expect(audio()!.currentTime).toBeGreaterThanOrEqual(at);
    }

    await audio()!.play();
    expect(asked).toHaveBeenCalledTimes(1);
    expect(document.querySelector('[role=alert]')).toBeNull();
});

it('says that this device cannot play what the browser cannot read', async () => {
    answer('this is no sound', 'audio/ogg');
    await renderKitPage(node);
    await press('en');

    await expect
        .element(page.getByRole('alert'))
        .toHaveTextContent(w('en', 'booking.sound.unplayable'));
    expect(document.querySelector('audio')).toBeNull();
});

describe.each(combinations)('$theme, $locale', ({ theme, locale }) => {
    it.each([
        ['before', 'audio/wav', false],
        ['playing', 'audio/wav', true],
        ['unplayable', 'audio/none', true],
    ] as const)('looks right at 360: %s', async (name, type, listens) => {
        answer(wav(), type);
        await page.viewport(360, 800);
        await renderKitPage(node, { theme, locale, largeText: true });

        if (listens) {
            await press(locale);
            await expect
                .poll(() => document.querySelector('audio, [role=alert]'))
                .not.toBeNull();
        }

        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(
            `W12-voice-${name}-360-${locale}-${theme}.png`,
            360,
            'wp-09',
        );
    });
});
