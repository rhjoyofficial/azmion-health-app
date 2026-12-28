// Where "reduce motion" is on, a question goes away as slowly as everywhere else: it fades, and nothing in it moves. Else it is gone
// before the second press of a hand, and that press means something different there than for everybody else (kit/booking/pay-desk.ts).
import { useEffect, useState } from 'react';
import { flushSync } from 'react-dom';
import { afterEach, beforeEach, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { kitCommands } from '@/kit/test/browser-setup';
import { ConfirmDialog } from './confirm-dialog';
import { Dialog } from './dialog';

const nothing = () => {};
const kinds = {
    ConfirmDialog: (open: boolean) => (
        <ConfirmDialog
            open={open}
            onOpenChange={nothing}
            title="Let it go?"
            confirmLabel="Yes"
            onConfirm={nothing}
        />
    ),
    Dialog: (open: boolean) => (
        <Dialog open={open} onOpenChange={nothing} title="A word" />
    ),
};

type Kind = keyof typeof kinds;

let closeIt = nothing;

function Page({ kind }: { kind: Kind }) {
    const [open, setOpen] = useState(true);
    useEffect(() => {
        closeIt = () => setOpen(false);
    }, []);

    return kinds[kind](open);
}

// The browser tests stand still by a rule of their own. It is there twice: the setup file runs once by itself and once for the test that
// imports it. Here the page moves as it does for a person.
const standStill = (isStill: boolean) => {
    for (const rule of document.querySelectorAll<HTMLStyleElement>(
        'style[data-no-motion]',
    )) {
        rule.disabled = !isStill;
    }
};

beforeEach(() => standStill(false));
afterEach(async () => {
    standStill(true);
    await kitCommands.reduceMotion(false);
});

const theWindow = () =>
    document.querySelector('[role="dialog"], [role="alertdialog"]');

/** Every step of an animation, read from the rules it is made of. */
const looksOf = (one: Element) =>
    one.getAnimations().map((animation) => {
        const { duration } = animation.effect!.getComputedTiming();
        const frames = (animation.effect as KeyframeEffect).getKeyframes();

        return {
            duration,
            moves: frames.some(
                ({ transform }) =>
                    typeof transform === 'string' &&
                    transform !== 'none' &&
                    !new DOMMatrix(transform).isIdentity,
            ),
            fades: frames.some(({ opacity }) => opacity === '0'),
        };
    });

for (const kind of ['ConfirmDialog', 'Dialog'] as const) {
    it.each([false, true])(
        `${kind}: it fades away in 0.15 s, reduced motion %s`,
        async (isReduced) => {
            await page.viewport(360, 640);
            await kitCommands.reduceMotion(isReduced);
            expect(
                window.matchMedia('(prefers-reduced-motion: reduce)').matches,
            ).toBe(isReduced);
            await renderKitPage(<Page kind={kind} />);
            await expect.poll(theWindow).not.toBeNull();
            // It has opened, whatever that took.
            await new Promise((done) => setTimeout(done, 400));

            flushSync(closeIt);
            expect(looksOf(theWindow()!)).toEqual([
                { duration: 150, moves: false, fades: true },
            ]);
            await expect.poll(theWindow).toBeNull();
        },
    );

    it(`${kind}: with reduced motion only the window and the shade behind it take their time, and only while they go away`, async () => {
        await page.viewport(360, 640);
        await kitCommands.reduceMotion(true);
        await renderKitPage(
            <>
                <button className="transition-colors">Behind</button>
                <Page kind={kind} />
            </>,
        );
        await expect.poll(theWindow).not.toBeNull();
        /** What takes longer than a hundredth of a millisecond, though it says it moves. */
        const slow = () =>
            [...document.body.querySelectorAll('*')].filter((one) => {
                const { animationName, animationDuration, transitionDuration } =
                    getComputedStyle(one);

                return (
                    (animationName !== 'none' &&
                        parseFloat(animationDuration) > 0.0001) ||
                    parseFloat(transitionDuration) > 0.0001
                );
            });
        expect(slow()).toEqual([]);

        flushSync(closeIt);
        const card = theWindow()!;
        const shade = card.previousElementSibling ?? document.body;
        expect(shade.className).toContain('bg-surface-overlay');
        expect(slow()).toEqual([shade, card]);
        expect(card.getAnimations({ subtree: true })).toEqual(
            card.getAnimations(),
        );
        expect([...looksOf(shade), ...looksOf(card)]).toEqual([
            { duration: 150, moves: false, fades: true },
            { duration: 150, moves: false, fades: true },
        ]);
    });
}
