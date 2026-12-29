import type { ActiveVisit, Page, VisitOptions } from '@inertiajs/core';
import { renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { setPageProps } from '@/kit/test/setup';
import { useNextPage } from './next-page';

/** What the client does with the options when an answer comes: it asks about the place, draws, then says that it is done. */
function answer(
    options: VisitOptions,
    component: string,
    draw: () => void = () => {},
    props: object = {},
): boolean {
    const { preserveScroll, onFinish } = options;
    const stays = (preserveScroll as (page: Page) => boolean)({
        component,
        props,
    } as Page);
    draw();
    onFinish?.({} as ActiveVisit);

    return stays;
}

const draw = (html: string) => () => {
    document.body.innerHTML = html;
};

afterEach(() => {
    document.body.innerHTML = '';
});

describe('useNextPage', () => {
    it('keeps the place and the focus when the same page comes back', () => {
        document.body.innerHTML = '<h1>Page</h1><button>Send</button>';
        document.querySelector('button')!.focus();
        const { result } = renderHook(() => useNextPage());

        expect(answer(result.current(), 'test')).toBe(true);
        expect(document.activeElement).toBe(document.querySelector('button'));
    });

    it('starts another page at its top with the focus on its heading', () => {
        const { result } = renderHook(() => useNextPage());

        expect(
            answer(result.current(), 'other', draw('<h1>Emergency</h1>')),
        ).toBe(false);
        expect(document.activeElement).toBe(document.querySelector('h1'));
    });

    // The sign-in and "I lost my number" are one page with steps: the form is gone and something else stands there.
    it('starts the next step of the same page at its top', () => {
        setPageProps({ step: 'form' });
        const { result } = renderHook(() => useNextPage());
        const done = draw('<h1>I lost my number</h1>');

        expect(answer(result.current(), 'test', done, { step: 'done' })).toBe(
            false,
        );
        expect(document.activeElement).toBe(document.querySelector('h1'));
        expect(answer(result.current(), 'test', done, { step: 'form' })).toBe(
            true,
        );
    });

    it('leaves the focus where the new page put it itself', () => {
        const { result } = renderHook(() => useNextPage());

        answer(result.current(), 'other', () => {
            document.body.innerHTML = '<h1>PIN</h1><input>';
            document.querySelector('input')!.focus();
        });
        expect(document.activeElement).toBe(document.querySelector('input'));
    });

    it('is the same function for as long as the page is, for a callback that is kept', () => {
        const { result, rerender } = renderHook(() => useNextPage());
        const before = result.current;

        rerender();
        expect(result.current).toBe(before);
    });

    it('keeps the options and the callback of the caller', () => {
        const onFinish = vi.fn();
        const { result } = renderHook(() => useNextPage());
        const options = result.current({
            preserveState: true,
            only: ['a'],
            onFinish,
        });

        expect(options).toMatchObject({ preserveState: true, only: ['a'] });
        answer(options, 'other');
        expect(onFinish).toHaveBeenCalledOnce();
    });
});
