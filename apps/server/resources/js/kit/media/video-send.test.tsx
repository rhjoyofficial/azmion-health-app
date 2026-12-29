// The key of a video write (plan-WP-23, 23a): one key for one wish, however often it is pressed while nobody knows the answer, and
// what the page does when the server knows the key already.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import { useVideoSend } from './video-send';

const toast = vi.hoisted(() => ({ success: vi.fn() }));
vi.mock('@/kit/feedback/toast', () => ({ toast }));

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const heard = () => post.mock.calls.at(-1)![2] as Required<VisitOptions>;
const key = () => heard().headers['Idempotency-Key'];
const press = () => userEvent.click(screen.getByRole('button'));
const noAnswer = w('en', 'videos_common.form.no_answer');

function Page({ title = 'One', ended = () => undefined }) {
    const { send, busy, errors } = useVideoSend();

    return (
        <>
            <button
                type="button"
                aria-busy={busy !== null}
                onClick={() =>
                    send(
                        {
                            method: 'post',
                            url: '/console/videos',
                            data: { title },
                            withKey: true,
                            said: 'It is there.',
                            doneAt: '/console/videos',
                        },
                        { onEnd: ended },
                    )
                }
            >
                Send
            </button>
            <p role="status">{errors.form}</p>
        </>
    );
}

const answer = {
    lost: () => heard().onNetworkError(new Error('gone')),
    refused: () => heard().onError({ title: 'Too short.' }),
    expired: () => heard().onError({ expired: '' }),
    problem: (status: number, code: string) =>
        heard().onHttpException({
            status,
            headers: { 'content-type': 'application/problem+json' },
            data: { code },
        } as never),
    replayed: () =>
        heard().onHttpException({
            status: 303,
            headers: { 'Idempotent-Replayed': 'true' },
            data: '',
        } as never),
};
const end = (given: () => unknown) => {
    let handled: unknown;
    act(() => {
        handled = given();
        heard().onFinish({} as never);
    });

    return handled;
};
const expectFree = () =>
    expect(screen.getByRole('button')).toHaveAttribute('aria-busy', 'false');

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({}, '/console/videos');
});

describe('the focus', () => {
    /** A browser takes the focus from a button that is switched off while it waits; the stand-in browser does not. */
    const loseFocus = () => (document.activeElement as HTMLElement).blur();

    it.each([
        ['no answer came', answer.lost],
        ['the server refused it', answer.refused],
    ])('goes back to the button when %s', async (_name, given) => {
        renderKit(<Page />);
        await press();
        loseFocus();
        end(given);

        expect(screen.getByRole('button')).toHaveFocus();
    });

    it('stays where somebody has put it meanwhile', async () => {
        renderKit(
            <>
                <Page />
                <input aria-label="other" />
            </>,
        );
        await userEvent.click(screen.getByRole('button', { name: 'Send' }));
        screen.getByLabelText('other').focus();
        end(answer.lost);

        expect(screen.getByLabelText('other')).toHaveFocus();
    });

    it('goes to the heading of another page, which opens at its top', async () => {
        renderKit(
            <>
                <h1>The next page</h1>
                <Page />
            </>,
        );
        await press();
        loseFocus();
        const { preserveScroll } = heard();
        const stays = preserveScroll as unknown as (page: object) => boolean;
        act(() => {
            expect(stays({ component: 'another/page' })).toBe(false);
            heard().onFinish({} as never);
        });

        expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
    });
});

describe('the key', () => {
    it.each([
        ['no answer came', answer.lost],
        ['the page was open too long', answer.expired],
        ['the server had trouble', () => answer.problem(502, '')],
        [
            'the first press is still at work',
            () => answer.problem(409, 'idempotency_request_in_progress'),
        ],
    ])('stays while nobody knows: %s', async (_name, given) => {
        renderKit(<Page />);
        await press();
        const first = key();
        end(given);
        expectFree();
        await press();

        expect(post).toHaveBeenCalledTimes(2);
        expect(key()).toBe(first);
    });

    it('is a new one for other content', async () => {
        const { rerender } = renderKit(<Page />);
        await press();
        const first = key();
        end(answer.lost);
        rerender(<Page title="Two" />);
        await press();

        expect(key()).not.toBe(first);
    });

    it.each([
        ['yes', () => heard().onSuccess({ props: {} } as never)],
        ['no', answer.refused],
    ])('is a new one after an answer: %s', async (_name, given) => {
        renderKit(<Page />);
        await press();
        const first = key();
        end(given);
        await press();

        expect(key()).not.toBe(first);
    });
});

describe('the server knows the key already', () => {
    it('it is done: the page with the result opens, the words are said, nothing is red', async () => {
        renderKit(<Page />);
        await press();
        const first = key();
        end(answer.lost);
        await press();

        expect(end(answer.replayed)).toBe(false);
        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit.mock.calls[0]![0]).toBe('/console/videos');
        expect(screen.getByRole('status')).toBeEmptyDOMElement();
        expect(toast.success).not.toHaveBeenCalled();

        const then = visit.mock.calls[0]![1] as Required<VisitOptions>;
        act(() => {
            then.onSuccess({ props: {} } as never);
            then.onFinish({} as never);
        });
        expect(toast.success).toHaveBeenCalledWith('It is there.');
        expectFree();
        await press();
        expect(key()).not.toBe(first);
    });

    it('and that page does not come: the same key again, and words', async () => {
        renderKit(<Page />);
        await press();
        const first = key();
        end(answer.replayed);
        const then = visit.mock.calls[0]![1] as Required<VisitOptions>;
        act(() => {
            expect(then.onNetworkError(new Error('gone'))).toBe(false);
            then.onFinish({} as never);
        });

        expect(screen.getByRole('status')).toHaveTextContent(noAnswer);
        expectFree();
        await press();
        expect(key()).toBe(first);
    });

    it('with other content it is not done: the page comes fresh, and the next press has a new key', async () => {
        renderKit(<Page />);
        await press();
        const first = key();

        expect(end(() => answer.problem(409, 'idempotency_key_reused'))).toBe(
            false,
        );
        expect(visit).not.toHaveBeenCalled();
        expect(reload).toHaveBeenCalledTimes(1);
        expect(screen.getByRole('status')).toHaveTextContent(noAnswer);
        // The next press waits for the fresh page: it goes with the version of that one.
        act(() => reload.mock.calls[0]![0]!.onFinish!({} as never));
        await press();
        expect(key()).not.toBe(first);
    });

    it('a press that is still at work is not opened again and not shown as raw text', async () => {
        renderKit(<Page />);
        await press();

        expect(
            end(() => answer.problem(409, 'idempotency_request_in_progress')),
        ).toBe(false);
        expect(visit).not.toHaveBeenCalled();
        expect(screen.getByRole('status')).toHaveTextContent(noAnswer);
    });
});

describe('the server has a problem', () => {
    it.each([500, 502, 503])(
        '%i: nobody knows whether it went through, and what was typed is still here',
        async (status) => {
            renderKit(<Page />);
            await press();

            // The page stays: an error page would throw the typing away.
            expect(end(() => answer.problem(status, ''))).toBe(false);
            expect(screen.getByRole('status')).toHaveTextContent(
                w('en', 'videos_common.form.server_failed'),
            );
            expect(toast.success).not.toHaveBeenCalled();
            expectFree();
        },
    );

    it('also while the page with the result opens', async () => {
        renderKit(<Page />);
        await press();
        const first = key();
        end(answer.replayed);
        const then = visit.mock.calls[0]![1] as Required<VisitOptions>;
        act(() => {
            expect(
                then.onHttpException({
                    status: 503,
                    headers: {},
                    data: '',
                } as never),
            ).toBe(false);
            then.onFinish({} as never);
        });

        expect(screen.getByRole('status')).toHaveTextContent(
            w('en', 'videos_common.form.server_failed'),
        );
        expect(toast.success).not.toHaveBeenCalled();
        await press();
        expect(key()).toBe(first);
    });
});

it('a page that was open too long says it itself: no words here', async () => {
    renderKit(<Page />);
    await press();
    end(answer.expired);

    expect(screen.getByRole('status')).toBeEmptyDOMElement();
});

it('the end is told once for every answer', async () => {
    const ended = vi.fn();
    renderKit(<Page ended={ended} />);
    await press();
    expect(ended).not.toHaveBeenCalled();
    end(answer.refused);

    expect(ended).toHaveBeenCalledTimes(1);
});
