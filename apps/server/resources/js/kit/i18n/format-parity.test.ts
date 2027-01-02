// The same case file as tests/Unit/Core/Ui/FormatParityTest.php (plan-WP-06 decision 18).
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';
import type { Digits, Grouping } from './format';
import {
    formatDate,
    formatDateTime,
    formatMoney,
    formatNumber,
    formatTime,
} from './format';

interface Cases {
    money: { taka: number; digits: Digits; grouping: Grouping; out: string }[];
    number: {
        value: number;
        digits: Digits;
        grouping: Grouping;
        out: string;
    }[];
    moment: {
        utc: string;
        digits: Digits;
        date: string;
        time: string;
        dateTime: string;
    }[];
}

const cases = JSON.parse(
    readFileSync(resolve('tests/Fixtures/format-cases.json'), 'utf8'),
) as Cases;

describe('the case file', () => {
    // Verifier round 1, LOW 9: an empty or cut file would make the parity tests pass on nothing.
    it('holds enough cases of each kind', () => {
        expect(cases.money.length).toBeGreaterThanOrEqual(10);
        expect(cases.number.length).toBeGreaterThanOrEqual(5);
        expect(cases.moment.length).toBeGreaterThanOrEqual(6);
    });
});

describe('digit strings with leading zeros', () => {
    // A digit string is read as the number it writes: "007" is 7 taka.
    it('drops leading zeros', () => {
        expect(formatMoney('007')).toBe('7৳');
        expect(formatMoney('000')).toBe('0৳');
        expect(formatMoney('0012345')).toBe('12,345৳');
        expect(formatNumber('-007')).toBe('-7');
        expect(formatNumber('-000')).toBe('0');
    });
});

describe('formatters match the server exactly', () => {
    it('formats money', () => {
        for (const c of cases.money) {
            expect(formatMoney(c.taka, c), JSON.stringify(c)).toBe(c.out);
        }
    });

    it('formats whole numbers', () => {
        for (const c of cases.number) {
            expect(formatNumber(c.value, c), JSON.stringify(c)).toBe(c.out);
        }
    });

    it('formats moments in Dhaka time', () => {
        for (const c of cases.moment) {
            expect(formatDate(c.utc, c), c.utc).toBe(c.date);
            expect(formatTime(c.utc, c), c.utc).toBe(c.time);
            expect(formatDateTime(c.utc, c), c.utc).toBe(c.dateTime);
        }
    });
});

describe('money stays whole taka', () => {
    it('refuses fractions and unsafe integers instead of rounding', () => {
        expect(() => formatMoney(12.5)).toThrow();
        expect(() => formatMoney(Number.MAX_SAFE_INTEGER + 2)).toThrow();
    });

    // A sum that may not be below zero is stopped where it is made: by the database, the actions and the fields. What only shows
    // it never takes the page down with it: a part paid from the wallet stands in the lines of a payment as -300.
    it('shows a sum below zero with its minus', () => {
        expect(formatMoney(-300)).toBe('-300৳');
        expect(formatMoney(-1234567, { digits: 'bangla' })).toBe('-১২,৩৪,৫৬৭৳');
        expect(formatMoney('-0')).toBe('0৳');
    });

    it('accepts a digit string or a bigint for amounts beyond 2^53', () => {
        expect(formatMoney('123456789012345678')).toBe(
            '1,23,45,67,89,01,23,45,678৳',
        );
        expect(
            formatMoney(123456789012345678n, { grouping: 'international' }),
        ).toBe('123,456,789,012,345,678৳');
    });
});
