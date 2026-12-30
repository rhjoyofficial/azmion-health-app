import { describe, expect, it } from 'vitest';
import { lostOfThousand, NetworkJudge } from './network';
import type { Sample } from './network';

const quiet: Sample = {
    at: 0,
    received: 0,
    receivedLost: 0,
    receivedBytes: 0,
    sentBytes: 0,
    sentLostShare: 0,
    delayMs: 60,
    isHeldBack: false,
    isPaused: false,
};

/** So many seconds, one sample each; the counters grow by 50 packets a second. */
function run(
    judge: NetworkJudge,
    from: number,
    seconds: number,
    more: Partial<Sample> = {},
    lostEach = 0,
) {
    let verdict = judge.verdict();
    for (let second = from; second < from + seconds; second++) {
        verdict = judge.take({
            ...quiet,
            at: second * 1000,
            received: second * (50 - lostEach),
            receivedLost: second * lostEach,
            ...more,
        });
    }

    return verdict;
}

describe('the picture on a weak line (plan-WP-16 decision 15)', () => {
    it('stays on while the line is good', () => {
        expect(run(new NetworkJudge(), 0, 60)).toEqual({
            down: 'on',
            up: 'on',
        });
    });

    it('takes the received picture away after 3 weak seconds, not after 2, and leaves our own on', () => {
        const judge = new NetworkJudge();
        run(judge, 0, 1);
        expect(run(judge, 1, 2, { isPaused: true }).down).toBe('on');
        expect(run(judge, 3, 1, { isPaused: true })).toEqual({
            down: 'off',
            up: 'on',
        });
    });

    it('counts lost packets as weak', () => {
        const judge = new NetworkJudge();
        expect(run(judge, 0, 5, {}, 10).down).toBe('off');
        expect(run(new NetworkJudge(), 0, 5, {}, 1).down).toBe('on');
    });

    it('takes our own picture away after 8 weak seconds', () => {
        const judge = new NetworkJudge();
        run(judge, 0, 1);
        expect(run(judge, 1, 7, { isHeldBack: true }).up).toBe('on');
        expect(run(judge, 8, 1, { isHeldBack: true })).toEqual({
            down: 'on',
            up: 'off',
        });
    });

    it('begins to count anew after one good second', () => {
        const judge = new NetworkJudge();
        run(judge, 0, 3, { isPaused: true });
        run(judge, 3, 1);
        expect(run(judge, 4, 2, { isPaused: true }).down).toBe('on');
    });

    it('offers the picture after 20 good seconds and never switches it on by itself', () => {
        const judge = new NetworkJudge();
        run(judge, 0, 4, { isPaused: true });
        expect(run(judge, 4, 19).down).toBe('off');
        expect(run(judge, 23, 1).down).toBe('offered');
        expect(run(judge, 24, 300).down).toBe('offered');
        expect(judge.switchOn('down').down).toBe('on');
    });

    it('takes the offer back when the line is weak again', () => {
        const judge = new NetworkJudge();
        run(judge, 0, 4, { isPaused: true });
        run(judge, 4, 25);
        expect(run(judge, 29, 1, { isPaused: true }).down).toBe('off');
    });

    it('does not count the hours a phone slept as weak seconds', () => {
        const judge = new NetworkJudge();
        judge.take({ ...quiet, at: 0 });
        expect(
            judge.take({ ...quiet, at: 3_600_000, isPaused: true }).down,
        ).toBe('on');
    });

    it('says nothing about loss when nothing came', () => {
        expect(lostOfThousand(quiet, quiet)).toBeNull();
        expect(
            lostOfThousand(quiet, { ...quiet, received: 95, receivedLost: 5 }),
        ).toBe(50);
    });
});
