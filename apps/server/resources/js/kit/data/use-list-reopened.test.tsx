// The browser itself went back to a list (another document was open, or the phone had dropped the
// tab). Inertia then shows the rows it kept in the history, which may be the rows of a search, and
// the word is gone: the list must be asked again, so that an empty box never stands over the rows
// of a word. In its own file: it happens once per document.
import { router } from '@inertiajs/react';
import { renderHook } from '@testing-library/react';
import { expect, it, vi } from 'vite-plus/test';
import { setPageProps } from '@/kit/test/setup';
import { useListVisit } from './use-list';

it('asks once for the whole list, without a header', () => {
    vi.spyOn(window.performance, 'getEntriesByType').mockReturnValue([
        { type: 'back_forward' } as unknown as PerformanceEntry,
    ]);
    // oxlint-disable-next-line typescript/unbound-method
    const get = vi.mocked(router).get;
    const allowed = { filters: [], sorts: [] };
    setPageProps({}, '/papers');

    renderHook(() => useListVisit('papers', allowed, null));
    expect(get).not.toHaveBeenCalled();

    renderHook(() => useListVisit('papers', allowed, null, { search: true }));
    expect(get).toHaveBeenCalledTimes(1);
    expect(get.mock.calls[0]?.[2]).not.toHaveProperty('headers');

    // A list opened later in the same document is fresh from the server.
    renderHook(() => useListVisit('papers', allowed, null, { search: true }));
    expect(get).toHaveBeenCalledTimes(1);
});
