// The end of a share in Dhaka time (plan-WP-18 decisions 39 and 48): a day of the person's own ends
// at 11:59 pm, and only what the server would take is offered.
import { describe, expect, it } from 'vite-plus/test';
import { endChoices, endOf } from './share-end';

const shareWindow = { presetHours: [24, 72, 168, 720], maxHours: 720 };
const HOUR = 60 * 60 * 1000;
/** 24 December 2026, 12:00 in Dhaka. */
const noon = new Date('2026-12-24T06:00:00Z');
const plus = (moment: Date, hours: number) =>
    new Date(moment.getTime() + hours * HOUR);

describe('the end of a share', () => {
    it('is nothing until something is chosen', () => {
        expect(endOf({ choice: null, day: null }, noon)).toBeNull();
        expect(endOf({ choice: 'day', day: null }, noon)).toBeNull();
    });

    it('sends the hours of a length, and says the moment they mean', () => {
        expect(endOf({ choice: '72', day: null }, noon)).toEqual({
            at: plus(noon, 72),
            body: { hours: 72 },
        });
    });

    it('ends on a whole minute, as it is shown', () => {
        expect(
            endOf(
                { choice: '24', day: null },
                new Date('2026-12-24T06:00:42.500Z'),
            )?.at,
        ).toEqual(plus(noon, 24));
    });

    it('sends 11:59 pm in Dhaka for a day', () => {
        expect(endOf({ choice: 'day', day: '2026-12-31' }, noon)?.body).toEqual(
            { ends_at: '2026-12-31T17:59:00.000Z' },
        );
    });

    it('offers today until an hour before midnight, and the last whole day', () => {
        expect(endChoices(shareWindow, plus(noon, 1), noon)).toEqual({
            hours: [24, 72, 168, 720],
            // 30 days from noon is noon of the 23rd: that evening is too late.
            days: { min: '2026-12-24', max: '2027-01-22' },
        });

        const late = new Date('2026-12-24T17:30:00Z');

        expect(endChoices(shareWindow, plus(late, 1), late).days?.min).toBe(
            '2026-12-25',
        );
    });

    it('offers only what ends later than the share already does', () => {
        expect(endChoices(shareWindow, plus(noon, 100), noon)).toEqual({
            hours: [168, 720],
            days: { min: '2026-12-28', max: '2027-01-22' },
        });
        expect(endChoices(shareWindow, plus(noon, 720), noon)).toEqual({
            hours: [],
            days: null,
        });
    });
});
