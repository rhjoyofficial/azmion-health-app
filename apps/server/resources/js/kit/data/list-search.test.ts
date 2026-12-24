// The one header a list may send with its search word (plan-WP-18 decision 21).
import { describe, expect, it } from 'vite-plus/test';
import { rememberedWord, rememberWord, searchHeaders } from './list-search';

const WORD = 'রক্ত sugar';
const ENCODED = encodeURIComponent(WORD);

describe('searchHeaders', () => {
    it('knows one header name and sends only plain ASCII', () => {
        expect(searchHeaders(WORD)).toEqual({
            headers: { 'X-Dorodi-Search': ENCODED },
        });
        expect(ENCODED).toMatch(/^[!-~]+$/);
        expect(decodeURIComponent(ENCODED)).toBe(WORD);
        // A line break cannot start a second header.
        expect(searchHeaders('a\r\nX-Other: b').headers).toEqual({
            'X-Dorodi-Search': 'a%0D%0AX-Other%3A%20b',
        });
    });

    it('is nothing for no word', () => {
        expect(searchHeaders('')).toEqual({});
        expect(searchHeaders(' \n ')).toEqual({});
        expect(searchHeaders(undefined)).toEqual({});
    });

    it('does not break on half a character (a cut emoji), which has no UTF-8', () => {
        expect(searchHeaders('ab\ud83d').headers).toEqual({
            'X-Dorodi-Search': 'ab',
        });
        expect(searchHeaders('\ud83d')).toEqual({});
        expect(searchHeaders('🩸').headers).toEqual({
            'X-Dorodi-Search': '%F0%9F%A9%B8',
        });
    });
});

describe('the remembered word', () => {
    it('belongs to the signed-in person, and another one ends it for good', () => {
        rememberWord('a', 'papers /p', WORD);
        expect(rememberedWord('a', 'papers /p')).toBe(WORD);
        expect(rememberedWord('b', 'papers /p')).toBe('');
        expect(rememberedWord(null, 'papers /p')).toBe('');

        rememberWord('b', 'values /p', 'kidney');
        expect(rememberedWord('b', 'papers /p')).toBe('');
        expect(rememberedWord('a', 'papers /p')).toBe('');
    });

    it('is never kept while nobody is signed in', () => {
        rememberWord('a', 'papers /p', WORD);
        rememberWord(null, 'papers /p', WORD);

        expect(rememberedWord(null, 'papers /p')).toBe('');
        expect(rememberedWord('a', 'papers /p')).toBe('');
    });
});
