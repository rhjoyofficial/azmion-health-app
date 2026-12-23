// The length and the size beside a video (plan-WP-10 decisions 24 and 24a).
import { expect, it } from 'vite-plus/test';
import { clockText, megabytes } from './media-text';

it.each([
    [0, '0:00'],
    [5, '0:05'],
    [65, '1:05'],
    [245, '4:05'],
    [3599, '59:59'],
    [3725, '1:02:05'],
])('%i seconds is %s', (seconds, text) => {
    expect(clockText(seconds, 'latin')).toBe(text);
});

it.each([
    [1, '0.1'],
    [180_000, '0.2'],
    [6_750_000, '6.8'],
    [7_000_000, '7'],
    [9_960_000, '10'],
    [56_250_000, '56'],
])('%i bytes are %s MB', (bytes, text) => {
    expect(megabytes(bytes, 'latin')).toBe(text);
});

it('both follow the digits of the visitor', () => {
    expect(clockText(245, 'bangla')).toBe('৪:০৫');
    expect(megabytes(56_250_000, 'bangla')).toBe('৫৬');
});
