import { describe, expect, it } from 'vite-plus/test';
import { clockOf, isOff, leaderAt, lengthOf, placeIn } from './timeline';

const doctor = { offsetMs: 0, durationMs: 60_000 };
const patient = { offsetMs: 2_000, durationMs: 50_000 };
const again = { offsetMs: 90_000, durationMs: 30_000 };

describe('the films of one call', () => {
    it('stand where they began, and nowhere else', () => {
        expect(placeIn(patient, 1_999)).toBeNull();
        expect(placeIn(patient, 2_000)).toBe(0);
        expect(placeIn(patient, 52_000)).toBeNull();
        expect(lengthOf([doctor, patient, again])).toBe(120_000);
        expect(lengthOf([])).toBe(0);
    });

    it('are led by the first that runs, and by nobody in a break', () => {
        const films = [doctor, patient, again];
        expect(leaderAt(films, 5_000)).toBe(0);
        expect(leaderAt(films, 75_000)).toBe(-1);
        expect(leaderAt(films, 95_000)).toBe(2);
    });

    it('are set right only when it would be seen', () => {
        expect(isOff(1_000, 1_200)).toBe(false);
        expect(isOff(1_000, 1_300)).toBe(true);
        expect(clockOf(65_900)).toBe('1:05');
        expect(clockOf(3_725_000)).toBe('1:02:05');
    });
});
