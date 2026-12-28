// An answer about notices says by its rows where it belongs, in whatever order the answers come (plan-WP-15 decision 16).
import { expect, it } from 'vite-plus/test';
import { firstShown, withPage } from './merge';
import { notice, pageOf, rowsOf } from './samples';

const minutes = (rows: { title: string | null }[]) =>
    rows.map((row) => Number(row.title!.split(' ')[1]));

it('puts an older page under the rows, and goes on from its cursor', () => {
    const shown = withPage(
        firstShown(pageOf(rowsOf(9, 7), 'c7')),
        pageOf(rowsOf(6, 4), 'c4'),
    );

    expect(minutes(shown.rows)).toEqual([9, 8, 7, 6, 5, 4]);
    expect(shown.next).toBe('c4');
});

it('puts new rows on top, keeps the older pages and their cursor, and takes the new state of a row', () => {
    const open = withPage(
        firstShown(pageOf(rowsOf(9, 7), 'c7')),
        pageOf(rowsOf(6, 4), 'c4'),
    );
    const shown = withPage(
        open,
        pageOf([notice(10), notice(9, { isRead: true, body: null })], 'c9'),
    );

    expect(minutes(shown.rows)).toEqual([10, 9, 8, 7, 6, 5, 4]);
    expect(shown.rows[1]).toMatchObject({ isRead: true, body: null });
    expect(shown.next).toBe('c4');
});

it('comes to the same rows when the two answers overtake each other', () => {
    const start = firstShown(pageOf(rowsOf(9, 7), 'c7'));
    const older = pageOf(rowsOf(6, 4), 'c4');
    const newest = pageOf(rowsOf(10, 8), 'c8');

    expect(withPage(withPage(start, older), newest)).toEqual(
        withPage(withPage(start, newest), older),
    );
});

it('starts again from the top when rows are missing between the new ones and the old ones', () => {
    const shown = withPage(
        firstShown(pageOf(rowsOf(5, 3), 'c3')),
        pageOf(rowsOf(30, 28), 'c28'),
    );

    expect(minutes(shown.rows)).toEqual([30, 29, 28]);
    expect(shown.next).toBe('c28');
});

it('ends the list with an empty older page, and begins an empty list with what comes', () => {
    expect(
        withPage(firstShown(pageOf(rowsOf(5, 3), 'c3')), pageOf([])),
    ).toEqual({ rows: rowsOf(5, 3), next: null });
    expect(withPage(firstShown(pageOf([])), pageOf(rowsOf(2, 1)))).toEqual({
        rows: rowsOf(2, 1),
        next: null,
    });
});

it('tells two notices of the same moment apart by their id', () => {
    const at = '2027-01-15T05:00:00.000000Z';
    const [low, high] = [notice(1, { at }), notice(2, { at })];

    expect(
        minutes(withPage(firstShown(pageOf([low])), pageOf([high, low])).rows),
    ).toEqual([2, 1]);
});
