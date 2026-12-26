// Where the focus stands after a day was asked for or a time was refused (WALK-W12A, finding 8). While the page asks the server,
// every button is shut, and a real browser takes the focus off a shut button: whoever uses a keyboard or a screen reader would
// start again at the top of the page. jsdom does not do that, so this runs in the browser.
import { useState } from 'react';
import { expect, it } from 'vite-plus/test';
import { userEvent } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import type { FreeDay, FreeTime } from '@/types/booking-pages';
import { SlotPicker } from './slot-picker';

const days: FreeDay[] = [
    { day: '2027-01-16', free: 2 },
    { day: '2027-01-17', free: 1 },
];
const timesOf = (day: string): FreeTime[] => [
    {
        id: `${day}-a`,
        startsAt: `${day}T10:00:00Z`,
        endsAt: `${day}T10:15:00Z`,
        modes: ['video'],
    },
    {
        id: `${day}-b`,
        startsAt: `${day}T10:30:00Z`,
        endsAt: `${day}T10:45:00Z`,
        modes: ['video'],
    },
];
const REFUSED = 'This time is not free any more.';

/** A page round the picker: the answer to a day or to "book" comes a moment later, as from a server. */
function Page() {
    const [day, setDay] = useState('2027-01-16');
    const [slot, setSlot] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const later = (answer: () => void) => {
        setBusy(true);
        setTimeout(() => {
            answer();
            setBusy(false);
        }, 50);
    };

    return (
        <>
            <SlotPicker
                day={day}
                days={days}
                times={timesOf(day)}
                value={slot}
                onDay={(next) => later(() => setDay(next))}
                onPick={setSlot}
                disabled={busy}
                error={error}
            />
            <button
                type="button"
                disabled={busy}
                onClick={() => later(() => setError(REFUSED))}
            >
                Book
            </button>
            <input aria-label="Elsewhere" />
        </>
    );
}

const button = (name: RegExp) =>
    [...document.querySelectorAll('button')].find((one) =>
        name.test(one.textContent ?? ''),
    )!;
const focused = () =>
    document.activeElement === document.body
        ? 'nothing'
        : (document.activeElement?.textContent ?? '');

it('keeps the focus on the day that was asked for', async () => {
    await renderKitPage(<Page />);
    button(/17\/01/).focus();
    await userEvent.keyboard('{Enter}');

    await expect.poll(() => button(/17\/01/).ariaPressed).toBe('true');
    await expect.poll(() => button(/17\/01/).disabled).toBe(false);
    await expect.poll(focused).toMatch(/17\/01/);
});

it('brings the focus to the refusal, which is said aloud', async () => {
    await renderKitPage(<Page />);
    button(/^Book$/).focus();
    await userEvent.keyboard('{Enter}');

    await expect.poll(focused).toContain(REFUSED);
    expect(document.activeElement?.closest('[role="alert"]')).not.toBeNull();
});

it('takes the focus from nobody who went on in the meantime', async () => {
    await renderKitPage(<Page />);
    button(/17\/01/).focus();
    await userEvent.keyboard('{Enter}');
    document.querySelector('input')!.focus();

    await expect.poll(() => button(/17\/01/).ariaPressed).toBe('true');
    await expect.poll(() => button(/17\/01/).disabled).toBe(false);
    expect(document.activeElement).toBe(document.querySelector('input'));
});
