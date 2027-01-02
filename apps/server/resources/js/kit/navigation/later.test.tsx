// A part of the frame that comes after the first look: what stands there until then, and that nobody loses a press or the focus.
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { later, useLater } from './later';
import type { Later } from './later';

type Part = { Button: (props: { isPressed: boolean }) => ReactNode };

const part: Part = {
    Button: ({ isPressed }) => (
        <button type="button">{isPressed ? 'Open' : 'Ready'}</button>
    ),
};

/** A part that comes, or does not, when the test says so. */
function onCall() {
    const calls: { come: () => Promise<void>; fail: () => Promise<void> }[] =
        [];
    const fetchPart = vi.fn(
        () =>
            new Promise<Part>((resolve, reject) => {
                calls.push({
                    come: () => act(async () => resolve(part)),
                    fail: () => act(async () => reject(new Error('offline'))),
                });
            }),
    );

    return { calls, fetchPart, store: later(fetchPart) };
}

function Place({ store }: { store: Later<Part> }) {
    const [there, box] = useLater(store);

    return (
        <div ref={box}>
            <button type="button">Before</button>
            {there ? (
                <there.Button isPressed={false} />
            ) : (
                <button type="button">Waiting</button>
            )}
        </div>
    );
}

describe('a part that comes later', () => {
    it('shows what stands there until then, asks once, and then the part', async () => {
        const { calls, fetchPart, store } = onCall();
        render(
            <>
                <Place store={store} />
                <Place store={store} />
            </>,
        );
        expect(screen.getAllByText('Waiting')).toHaveLength(2);
        await vi.waitFor(() => expect(fetchPart).toHaveBeenCalledTimes(1));

        await calls[0]!.come();
        expect(screen.getAllByText('Ready')).toHaveLength(2);
        expect(fetchPart).toHaveBeenCalledTimes(1);
    });

    it('leaves the focus where it was', async () => {
        const { calls, fetchPart, store } = onCall();
        render(<Place store={store} />);
        await vi.waitFor(() => expect(fetchPart).toHaveBeenCalled());
        screen.getByText('Waiting').focus();

        await calls[0]!.come();
        expect(screen.getByText('Ready')).toHaveFocus();
    });

    it('takes no focus that stands somewhere else', async () => {
        const { calls, fetchPart, store } = onCall();
        render(
            <>
                <Place store={store} />
                <input aria-label="Name" />
            </>,
        );
        await vi.waitFor(() => expect(fetchPart).toHaveBeenCalled());
        screen.getByLabelText('Name').focus();

        await calls[0]!.come();
        expect(screen.getByLabelText('Name')).toHaveFocus();
    });

    it('waits while a button is held down, so that the press is not lost', async () => {
        const { calls, fetchPart, store } = onCall();
        const onPress = vi.fn();
        const user = userEvent.setup();
        render(
            <div onClick={onPress}>
                <Place store={store} />
            </div>,
        );
        await vi.waitFor(() => expect(fetchPart).toHaveBeenCalled());
        const waiting = screen.getByText('Waiting');

        await user.pointer({ keys: '[MouseLeft>]', target: waiting });
        await calls[0]!.come();
        expect(waiting).toBeInTheDocument();

        await user.pointer({ keys: '[/MouseLeft]', target: waiting });
        expect(onPress).toHaveBeenCalledTimes(1);
        expect(await screen.findByText('Ready')).toBeVisible();
    });

    it('asks again when it did not come', async () => {
        const { calls, fetchPart, store } = onCall();
        render(<Place store={store} />);
        await vi.waitFor(() => expect(fetchPart).toHaveBeenCalledTimes(1));
        await calls[0]!.fail();
        expect(screen.getByText('Waiting')).toBeVisible();

        store.load();
        expect(fetchPart).toHaveBeenCalledTimes(2);
        await calls[1]!.come();
        expect(screen.getByText('Ready')).toBeVisible();
    });
});
