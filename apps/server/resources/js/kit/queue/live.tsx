// The live lines of "a doctor now": of the patient who waits, and of the duty doctor. A file of its own, loaded only by those pages and
// only after they stand: Echo and Pusher weigh as much as a page. The events say that something changed and nothing of what, so the page
// asks the server; it asks every ten seconds as well, so a lost connection costs seconds and not the consult.
import { useEcho } from '@/lib/echo';

export function LiveBooking({
    bookingId,
    onNews,
}: {
    bookingId: string;
    onNews: () => void;
}) {
    useEcho(`bookings.${bookingId}`, '.queue.moved', onNews, [onNews]);

    return null;
}

/** The board of a shift. Whoever joins shows the others their id and no name. */
export function LiveBoard({
    shiftId,
    onNews,
}: {
    shiftId: string;
    onNews: () => void;
}) {
    useEcho(
        `duty-shifts.${shiftId}`,
        '.board.moved',
        onNews,
        [onNews],
        'presence',
    );

    return null;
}

export function LiveOffers({
    doctorId,
    onNews,
}: {
    doctorId: string;
    onNews: () => void;
}) {
    useEcho(`doctors.${doctorId}`, '.offer.changed', onNews, [onNews]);

    return null;
}
