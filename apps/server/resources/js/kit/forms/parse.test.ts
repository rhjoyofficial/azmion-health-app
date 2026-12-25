import { describe, expect, it } from 'vite-plus/test';
import {
    formatBytes,
    formatPhoneLocal,
    formatPhoneNational,
    parseDate,
    parseMoney,
    parsePhone,
    parseTime,
} from './parse';

describe('parsePhone (Bangladesh mobile, sent as E.164)', () => {
    it.each([
        ['০১৭১২৩৪৫৬৭৮', '+8801712345678'],
        ['01712345678', '+8801712345678'],
        ['1712345678', '+8801712345678'],
        ['1712-345678', '+8801712345678'],
        ['+880 1712 345678', '+8801712345678'],
        ['8801912345678', '+8801912345678'],
        ['+৮৮০১৩১২৩৪৫৬৭৮', '+8801312345678'],
    ])('%s -> %s', (typed, e164) => {
        expect(parsePhone(typed)).toEqual({
            ok: true,
            e164,
            national: e164.slice(4),
        });
    });

    it.each([
        ['', 'empty'],
        ['   ', 'empty'],
        ['0171234567', 'invalid'],
        ['017123456789', 'invalid'],
        ['01212345678', 'invalid'],
        ['+8811712345678', 'invalid'],
        ['01712a45678', 'invalid'],
        ['2712345678', 'invalid'],
    ])('%s is refused (%s)', (typed, reason) => {
        expect(parsePhone(typed)).toEqual({ ok: false, reason });
    });

    it('shows the national part as in Figma (1712-345678)', () => {
        expect(formatPhoneNational('1712345678')).toBe('1712-345678');
        expect(formatPhoneNational('17123')).toBe('17123');
    });
});

describe('formatPhoneLocal (the number as a person here reads and dials it)', () => {
    it.each([
        ['+8801712345678', '01712-345678'],
        ['8801712345678', '01712-345678'],
        ['+880 1712-345678', '01712-345678'],
        ['00880 1712 345678', '01712-345678'],
        ['+880 (0)1712345678', '01712-345678'],
        ['01712345678', '01712-345678'],
        ['01712-345678', '01712-345678'],
        ['+880244812345', '0244812345'],
        ['+880 448-62222', '0448-62222'],
        ['02-44812345', '02-44812345'],
        ['999', '999'],
        ['16263', '16263'],
        ['8801', '8801'],
        ['+911123456789', '+911123456789'],
        ['Sample 0448-000001', 'Sample 0448-000001'],
        ['01712345678, 02-44812345', '01712345678, 02-44812345'],
        ['', ''],
    ])('%s stands as %s', (stored, shown) => {
        expect(formatPhoneLocal(stored)).toBe(shown);
    });
});

describe('parseMoney (whole taka only)', () => {
    it.each([
        ['1250', 1250],
        ['1,250', 1250],
        ['12,50,000', 1250000],
        ['১২৫০', 1250],
        ['১,২৫০৳', 1250],
        [' 500 ', 500],
        ['0', 0],
        ['007', 7],
    ])('%s -> %d', (typed, value) => {
        expect(parseMoney(typed)).toEqual({ ok: true, value });
    });

    it.each([
        ['', 'empty'],
        ['12.5', 'not_whole'],
        ['১২.৫', 'not_whole'],
        ['.5', 'not_whole'],
        ['1e3', 'invalid'],
        ['-5', 'invalid'],
        ['12abc', 'invalid'],
        ['0x10', 'invalid'],
        ['9007199254740992', 'too_large'],
    ])('%s is refused (%s)', (typed, reason) => {
        expect(parseMoney(typed)).toEqual({ ok: false, reason });
    });

    it('keeps the largest safe integer', () => {
        expect(parseMoney('9007199254740991')).toEqual({
            ok: true,
            value: Number.MAX_SAFE_INTEGER,
        });
    });

    it('checks the caller limits', () => {
        expect(parseMoney('5', { min: 10 })).toEqual({
            ok: false,
            reason: 'too_small',
        });
        expect(parseMoney('5000', { max: 1000 })).toEqual({
            ok: false,
            reason: 'too_large',
        });
    });
});

describe('parseDate (DD/MM/YYYY in, YYYY-MM-DD out)', () => {
    it.each([
        ['12/03/1968', '1968-03-12', '12/03/1968'],
        ['1/2/2027', '2027-02-01', '01/02/2027'],
        ['29/02/2028', '2028-02-29', '29/02/2028'],
        ['১২/০৩/১৯৬৮', '1968-03-12', '12/03/1968'],
        ['12-03-1968', '1968-03-12', '12/03/1968'],
        ['12.03.1968', '1968-03-12', '12/03/1968'],
    ])('%s -> %s', (typed, iso, display) => {
        expect(parseDate(typed)).toEqual({ ok: true, iso, display });
    });

    it.each([
        ['', 'empty'],
        ['31/02/2027', 'not_real'],
        ['29/02/2027', 'not_real'],
        ['00/01/2027', 'not_real'],
        ['12/13/2027', 'not_real'],
        ['2027-02-01', 'format'],
        ['12/03/68', 'format'],
        ['12/03/1850', 'not_real'],
    ])('%s is refused (%s)', (typed, reason) => {
        expect(parseDate(typed)).toEqual({ ok: false, reason });
    });

    it('checks min and max (ISO, inclusive)', () => {
        expect(parseDate('01/01/2027', { min: '2027-01-02' })).toEqual({
            ok: false,
            reason: 'before_min',
        });
        expect(parseDate('03/01/2027', { max: '2027-01-02' })).toEqual({
            ok: false,
            reason: 'after_max',
        });
        expect(parseDate('02/01/2027', { min: '2027-01-02' }).ok).toBe(true);
    });
});

describe('parseTime (sent as HH:MM, 24 hours)', () => {
    it.each([
        ['7:30 pm', '19:30', '7:30 pm'],
        ['07:30PM', '19:30', '7:30 pm'],
        ['19:30', '19:30', '7:30 pm'],
        ['12:00 am', '00:00', '12:00 am'],
        ['12:00 pm', '12:00', '12:00 pm'],
        ['0:05', '00:05', '12:05 am'],
        ['৭:৩০ pm', '19:30', '7:30 pm'],
        ['8.05 am', '08:05', '8:05 am'],
    ])('%s -> %s', (typed, value, display) => {
        expect(parseTime(typed)).toEqual({ ok: true, value, display });
    });

    it.each([
        ['', 'empty'],
        ['24:00', 'invalid'],
        ['13:00 pm', 'invalid'],
        ['0:30 am', 'invalid'],
        ['7:60', 'invalid'],
        ['730', 'invalid'],
    ])('%s is refused (%s)', (typed, reason) => {
        expect(parseTime(typed)).toEqual({ ok: false, reason });
    });
});

describe('formatBytes', () => {
    it.each([
        [512, '1 KB'],
        [620 * 1024, '620 KB'],
        [4.2 * 1024 * 1024, '4.2 MB'],
        [1024 * 1024, '1.0 MB'],
    ])('%d -> %s', (bytes, text) => {
        expect(formatBytes(bytes)).toBe(text);
    });

    it('follows Bangla digits', () => {
        expect(formatBytes(4.2 * 1024 * 1024, 'bangla')).toBe('৪.২ MB');
    });
});
