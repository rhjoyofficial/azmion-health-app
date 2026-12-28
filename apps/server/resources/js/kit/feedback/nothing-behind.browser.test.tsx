// A hand that presses twice, and a window that closes with the first press: the second one falls on whatever lies behind the window. For
// half a second it does nothing there. Only a real browser knows what lies where. The time of a press is written into it, so a busy PC
// changes nothing.
import { useEffect, useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { ConfirmDialog } from './confirm-dialog';
import { Dialog } from './dialog';
import { Sheet } from './sheet';

type Place = readonly [x: number, y: number];

const behind = vi.fn();
const inside = vi.fn();

const kinds = {
    ConfirmDialog: (open: boolean, close: () => void) => (
        <ConfirmDialog
            open={open}
            onOpenChange={close}
            title="Let it go?"
            confirmLabel="Yes"
            cancelLabel="Go back"
            other={{ label: 'Another way', onPress: inside }}
            onConfirm={inside}
        />
    ),
    Dialog: (open: boolean, close: () => void) => (
        <Dialog
            open={open}
            onOpenChange={close}
            title="A word"
            closeLabel="Go back"
        />
    ),
    Sheet: (open: boolean, close: () => void) => (
        <Sheet
            open={open}
            onOpenChange={close}
            title="A list"
            cancelLabel="Go back"
        />
    ),
};
type Kind = keyof typeof kinds;

let closeIt = () => {};

/** Behind the window there is one button, as large as the screen. */
function Page({ kind, leaves }: { kind: Kind; leaves: boolean }) {
    const [open, setOpen] = useState(true);
    const close = () => setOpen(false);
    useEffect(() => {
        closeIt = () => setOpen(false);
    }, []);

    return (
        <>
            <button className="fixed inset-0" onClick={behind}>
                Behind
            </button>
            {leaves && !open ? null : kinds[kind](open, close)}
        </>
    );
}

const theWindow = () =>
    document.querySelector('[role="dialog"], [role="alertdialog"]');
const gone = () => expect.poll(theWindow).toBeNull();
const theButton = () => page.getByRole('button', { name: 'Behind' }).element();
const middleOf = (name: string): Place => {
    const box = page
        .getByRole('button', { name, exact: true })
        .element()
        .getBoundingClientRect();

    return [box.left + box.width / 2, box.top + box.height / 2];
};

/** False: something has taken away what the browser does by itself (the focus goes where the mouse goes down). */
function send(
    type: string,
    [x, y]: Place,
    at: number,
    detail: number,
    pointerType = 'mouse',
) {
    const isMouse = type.startsWith('mouse');
    const all = {
        bubbles: true,
        cancelable: true,
        composed: true,
        clientX: x,
        clientY: y,
        button: 0,
        detail,
    };
    const event = isMouse
        ? new MouseEvent(type, all)
        : new PointerEvent(type, { ...all, pointerType });
    Object.defineProperty(event, 'timeStamp', { value: at });

    return document.elementFromPoint(x, y)?.dispatchEvent(event);
}
const goDown = (place: Place, at: number) => {
    send('pointerdown', place, at, 0);

    return send('mousedown', place, at, 1);
};
const letGo = (place: Place, at: number) => {
    send('pointerup', place, at, 0);
    send('mouseup', place, at, 1);
    send('click', place, at, 1);
};
const press = (place: Place, at: number) => {
    goDown(place, at);
    letGo(place, at);
};
/** A browser tells of a finger first, and of the mouse that it plays for old pages only when the finger is up again. */
const tap = (place: Place, at: number) => {
    send('pointerdown', place, at, 0, 'touch');
    send('pointerup', place, at, 0, 'touch');
    send('mousedown', place, at, 1);
    send('mouseup', place, at, 1);
    send('click', place, at, 1, 'touch');
};

async function opened(kind: Kind, width = 360, leaves = false) {
    await page.viewport(width, width === 360 ? 640 : 900);
    await renderKitPage(<Page kind={kind} leaves={leaves} />);
    await expect.poll(theWindow).not.toBeNull();
}

/** The first press of the hand closed it. */
async function closedByHand(kind: Kind, width?: number, leaves?: boolean) {
    await opened(kind, width, leaves);
    const place = middleOf('Go back');
    const box = theWindow()!.getBoundingClientRect();
    const at = performance.now();

    press(place, at);
    await gone();

    return { place, box, at };
}

afterEach(() => {
    behind.mockClear();
    inside.mockClear();
});

describe.each(Object.keys(kinds) as Kind[])('%s', (kind) => {
    it.each([360, 1440])(
        'at %i px: the second press of a hand does not reach what lies behind',
        async (width) => {
            const { place, at } = await closedByHand(kind, width);

            press([place[0] + 9, place[1] - 9], at + 300);
            expect(behind).not.toHaveBeenCalled();
        },
    );

    it('a finger is held back like the mouse, and heard again later', async () => {
        await opened(kind);
        const place = middleOf('Go back');
        const at = performance.now();

        tap(place, at);
        await gone();
        tap(place, at + 300);
        expect(behind).not.toHaveBeenCalled();
        tap(place, performance.now() + 501);
        expect(behind).toHaveBeenCalledTimes(1);
    });

    it('the server answers more than half a second after the press, and the window closes: nothing is held back', async () => {
        await opened(kind);
        const place = middleOf('Go back');

        // On the words of the window, which do nothing: the page closes it.
        goDown(place, performance.now() - 501);
        send('pointerup', place, performance.now() - 501, 0);
        closeIt();
        await gone();
        press(place, performance.now());
        expect(behind).toHaveBeenCalledTimes(1);
    });

    it('also when the page takes the whole window away', async () => {
        const { place, at } = await closedByHand(kind, 360, true);

        press(place, at + 300);
        expect(behind).not.toHaveBeenCalled();
    });

    it('later it is a press like every other', async () => {
        const { place } = await closedByHand(kind);

        press(place, performance.now() + 501);
        expect(behind).toHaveBeenCalledTimes(1);
    });

    it('that a key closed holds nothing back', async () => {
        await opened(kind);
        const place = middleOf('Go back');

        // The hand was on the window a moment ago, but it did not close it.
        goDown(place, performance.now());
        send('pointerup', place, performance.now(), 0);
        await userEvent.keyboard('{Escape}');
        await gone();
        press(place, performance.now());
        expect(behind).toHaveBeenCalledTimes(1);
    });

    it('that the page closed by itself holds nothing back', async () => {
        await opened(kind);
        const place = middleOf('Go back');

        closeIt();
        await gone();
        press(place, performance.now());
        expect(behind).toHaveBeenCalledTimes(1);
    });
});

it('a question keeps the whole place where it stood, and nothing beside it', async () => {
    const { place, box, at } = await closedByHand('ConfirmDialog', 1440);
    const middle = box.top + box.height / 2;

    expect(place[1] - middle).toBeGreaterThan(24);
    press([box.left + 2, middle], at + 40);
    press([box.right - 2, box.top + 2], at + 40);
    expect(behind).not.toHaveBeenCalled();
    press([box.left - 30, middle], at + 40);
    expect(behind).toHaveBeenCalledTimes(1);
    expect(inside).not.toHaveBeenCalled();
});

it.each(['Dialog', 'Sheet'] as const)(
    'a %s keeps only the spot of the press: a quick press on a line of the page is heard',
    async (kind) => {
        const { place, at } = await closedByHand(kind);

        press([place[0], place[1] - 40], at + 40);
        expect(behind).toHaveBeenCalledTimes(1);
    },
);

it('a press beside the window that closed it: the second one on that spot does nothing either', async () => {
    await opened('Dialog', 1440);
    const at = performance.now();

    press([100, 100], at);
    await gone();
    press([104, 98], at + 200);
    expect(behind).not.toHaveBeenCalled();
    press([160, 100], at + 200);
    expect(behind).toHaveBeenCalledTimes(1);
});

it('a press that is held back takes no focus, and its click does nothing however late it comes', async () => {
    const { place, at } = await closedByHand('ConfirmDialog');

    expect(goDown(place, at + 200)).toBe(false);
    letGo(place, performance.now() + 900);
    expect(behind).not.toHaveBeenCalled();
    // It was that press only.
    expect(goDown(place, performance.now() + 1500)).toBe(true);
    letGo(place, performance.now() + 1500);
    expect(behind).toHaveBeenCalledTimes(1);
});

it('a press that was held back and became a drag swallows itself only, not the next one', async () => {
    const { place, at } = await closedByHand('Dialog');
    const elsewhere = [place[0], place[1] - 60] as const;

    // Down behind the window, and let go somewhere else: the browser makes no click of it.
    goDown(place, at + 100);
    send('pointerup', elsewhere, at + 150, 0);
    send('mouseup', elsewhere, at + 150, 1);
    press(elsewhere, at + 200);
    expect(behind).toHaveBeenCalledTimes(1);

    // The page was scrolled with it: the browser takes the press back.
    goDown(place, at + 250);
    send('pointercancel', place, at + 260, 0);
    press(elsewhere, at + 300);
    expect(behind).toHaveBeenCalledTimes(2);
});

/** A word, and one button of it opens a question at the same place. */
function TwoWindows({ staysOpen }: { staysOpen: boolean }) {
    const [asks, setAsks] = useState(false);

    return (
        <>
            <Dialog
                open={!asks || staysOpen}
                onOpenChange={() => setAsks(true)}
                title="A word"
                closeLabel="Go back"
            />
            <ConfirmDialog
                open={asks}
                onOpenChange={() => {}}
                title="Let it go?"
                confirmLabel="Yes"
                onConfirm={inside}
            />
        </>
    );
}

it.each([true, false])(
    'a question that a window opens hears its first press at once (the window stays: %s)',
    async (staysOpen) => {
        await page.viewport(360, 640);
        await renderKitPage(<TwoWindows staysOpen={staysOpen} />);
        await expect.poll(theWindow).not.toBeNull();
        const at = performance.now();

        press(middleOf('Go back'), at);
        await expect
            .poll(() => document.querySelector('[role="alertdialog"]'))
            .not.toBeNull();
        // Drawn in front of the other one, so that a press falls on it.
        await expect
            .poll(() =>
                document
                    .elementFromPoint(...middleOf('Yes'))
                    ?.closest('[role="alertdialog"]'),
            )
            .toBeTruthy();
        press(middleOf('Yes'), at + 40);
        expect(inside).toHaveBeenCalledTimes(1);
    },
);

it('a click without a finger or a mouse, and a key, are never held back', async () => {
    const { place, at } = await closedByHand('ConfirmDialog');

    // Also not when a press was held back a moment ago and is still down.
    goDown(place, at + 100);
    (theButton() as HTMLElement).click();
    expect(behind).toHaveBeenCalledTimes(1);
    (theButton() as HTMLElement).focus();
    await userEvent.keyboard('{Enter}');
    expect(behind).toHaveBeenCalledTimes(2);
});

it('a window that is still going away hears the press itself', async () => {
    const slow = document.createElement('style');
    slow.textContent =
        '[role="alertdialog"][data-state="closed"] { animation-duration: 30s !important; }';
    document.head.append(slow);
    await opened('ConfirmDialog');
    const place = middleOf('Go back');
    const other = middleOf('Another way');
    const at = performance.now();

    press(place, at);
    await expect
        .poll(() => theWindow()?.getAttribute('data-state'))
        .toBe('closed');
    press(other, at + 40);
    expect(inside).toHaveBeenCalledTimes(1);
    expect(behind).not.toHaveBeenCalled();
    slow.remove();
});
