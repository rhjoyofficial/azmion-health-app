// Nothing but a living wish reaches the payment (WALK-W12A-3, finding 1). Read from the source, so that a button or a step that is
// written later cannot pay past it: this list has to be changed first, and whoever changes it reads why.
import { readFileSync, readdirSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';
import type { Locale } from '@/types/ui-kit';

const root = resolve('resources/js');
// Written by the server's own tool from the routes; what matters is who uses them.
const GENERATED = /^(actions|routes|wayfinder)\//;
const files = (readdirSync(root, { recursive: true }) as string[])
    .map((name) => relative(root, join(root, name)).replaceAll('\\', '/'))
    .filter(
        (name) =>
            /\.tsx?$/.test(name) &&
            !/\.(test|d)\.tsx?$/.test(name) &&
            !GENERATED.test(name) &&
            // The addresses the server would give.
            !/^(kit\/((booking|money)\/test-fixtures|test\/help-samples)|pages\/patient\/home-fixtures)\.ts$/.test(
                name,
            ),
    )
    .map((name) => ({
        name,
        text: readFileSync(join(root, name), 'utf8').replace(
            /\/\*[\s\S]*?\*\/|^\s*\/\/.*$/gm,
            '',
        ),
    }));

const DESK = 'kit/booking/pay-desk.ts';
const STEPS = 'pages/patient/booking/steps.tsx';
const PAY = 'pages/patient/payments/pay.tsx';
/** The difference to a dearer doctor (plan-WP-19 decision 17). */
const NEW_DOCTOR = 'pages/patient/booking/new-doctor.tsx';
const NEWS = 'kit/booking/pay-news.tsx';
/** A health worker beside the patient (plan-WP-24 decision 25): a door of their own, in cash or at the bank, never the wallet. */
const BESIDE = 'pages/admin/hw/booking.tsx';

/** Every place of these words: the file, once for each. */
const found = (words: RegExp) =>
    files.flatMap(({ name, text }) =>
        [...text.matchAll(new RegExp(words, 'g'))].map(() => name),
    );
const textOf = (name: string) =>
    files.find((file) => file.name === name)?.text ?? '';

describe('the way to the payment', () => {
    it('reads the real source', () => {
        expect(files.length).toBeGreaterThan(300);
        expect(textOf(STEPS)).toContain('usePayDesk(');
        expect(textOf(PAY)).toContain('usePayDesk(');
    });

    it('is one function, called in one place, with the wish', () => {
        expect(found(/\bsendPayment\b/)).toEqual([DESK, DESK]);
        expect(textOf(DESK)).toMatch(
            /const sendPayment = \(wish: PayWish\) => \{\s+if \(!isAlive\(wish\)/,
        );
        expect(textOf(DESK)).toContain('sendPayment(wish);');
        // What it sends is written in three places: the type here, and the one press of each page with a sum. The health worker's page has its own.
        expect(found(/\buse_wallet['"]?\s*:/)).toEqual([
            DESK,
            BESIDE,
            NEW_DOCTOR,
            PAY,
        ]);
        expect(textOf(BESIDE)).toMatch(/\buse_wallet: false,/);
        // One send opens the page with the sum, one pays. No other way leads to an address.
        expect(textOf(DESK).match(/\bsend\(/g)).toHaveLength(2);
        expect(textOf(DESK)).toMatch(/send\(\s*'get',\s*url,\s*\{\},/);
        expect(textOf(DESK)).toMatch(/send\(\s*'post',\s*url,\s*wish\.how,/);
        expect(textOf(DESK)).not.toMatch(/location\.(assign|replace|href)/);
    });

    it('begins with a press: only there a wish is made', () => {
        expect(found(/new PayWish\b/)).toEqual([DESK]);
        expect(textOf(DESK)).not.toMatch(/export\s+(class|\{[^}]*)\s*PayWish/);
        expect(textOf(DESK)).toMatch(
            /press: \(how, steps\) => \{[\s\S]*new PayWish\(how\)/,
        );
        // One desk on each of the three pages. The new doctor: one place, for the "yes" that is paid now. The steps: "Pay", and the answer to the question about the recording. The page with the
        // sum: one place, for "Pay" and for the answer to "pay instead".
        expect(found(/\busePayDesk\(/)).toEqual([DESK, NEW_DOCTOR, STEPS, PAY]);
        expect(found(/\bdesk\.press\(/)).toEqual([
            NEW_DOCTOR,
            STEPS,
            STEPS,
            PAY,
        ]);
        expect(textOf(NEW_DOCTOR)).not.toMatch(/desk\.press\(\s*'go'/);
        expect(textOf(STEPS).match(/desk\.press\('go', /g)).toHaveLength(2);
        expect(textOf(PAY)).not.toMatch(/desk\.press\(\s*'go'/);
        expect(
            [...new Set(found(/PayDesk\b/))].filter((name) => name !== DESK),
        ).toEqual([NEWS, NEW_DOCTOR, STEPS, PAY]);
    });

    it('sends the sum that stands on the button, and "instead" only after its question', () => {
        expect(textOf(PAY)).toMatch(
            /desk\.press\(\s*\{\s*use_wallet: useWallet,\s*total,\s*instead,\s*coupon: price\.discount\?\.code \?\? null,\s*use_tokens: price\.wish\.usesTokens,\s*\},\s*\[\],?\s*\)/,
        );
        // `true` once: in the answer to the question.
        expect(textOf(PAY).match(/\bsend\(true\)/g)).toHaveLength(1);
        expect(textOf(PAY)).toMatch(
            /onConfirm=\{\(\) => \{\s+flushSync\(\(\) => setAsksInstead\(false\)\);\s+send\(true\);/,
        );
    });

    it('is asked again before every step', () => {
        const go = textOf(DESK).slice(textOf(DESK).indexOf('const go = '));

        expect(go).toMatch(
            /^const go = \(wish: PayWish, steps: PayStep\[\]\) => \{\s+if \(!isAlive\(wish\)\) \{\s+return;/,
        );
        // Once in itself, once in the press.
        expect(textOf(DESK).match(/\bgo\(wish, /g)).toHaveLength(2);
    });

    it('has an address that nobody else sends to', () => {
        // The page asks only whether there is one.
        const uses = [...textOf(STEPS).matchAll(/\bpay\.url\b(.{0,9})/g)];
        expect(uses.map(([, after]) => after)).toEqual([' === null']);
        expect(found(/\bpay\.url\b/)).toEqual([STEPS]);
        // The page with the sum gives it to the desk, and asks whether there is one.
        expect(
            [...textOf(PAY).matchAll(/\bpayUrl\b(.{0,9})/g)].map(
                ([, after]) => after,
            ),
        ).toEqual(["',", ' }, isOve', ' === null']);
        expect(found(/\bprops\.payUrl\b/)).toEqual([PAY, PAY]);
        expect(found(/bookings[^'"`\n]*\/pay\b|\/pay['"`]/)).toEqual([]);
        expect(
            files
                .filter(({ text }) =>
                    /from ['"]@\/(actions|routes)\/[^'"]*[Bb]ooking/.test(text),
                )
                .map(({ name }) => name),
        ).toEqual([]);
    });
});

/** Said by the server about a booking it has just read, or by a page that has just asked it. */
const FROM_THE_SERVER: Record<Locale, string[]> = {
    en: [],
    bn: [
        'booking.status.expired',
        'booking_errors.too_many_let_go',
        'booking_steps.form.earlier_body',
    ],
};

// A page knows what a press on it did, never what another window, another person or a slow server did (WALK-W12A-4, 1). The state of a
// booking is said by the server, or by a page that has just asked for it.
describe('the words about money', () => {
    const folders = readdirSync(resolve('lang/json')).filter((name) =>
        name.startsWith('booking'),
    );
    const wordsOf = (locale: Locale) =>
        Object.entries(
            Object.assign(
                {},
                ...folders.map(
                    (name) =>
                        JSON.parse(
                            readFileSync(
                                resolve(`lang/json/${name}/${locale}.json`),
                                'utf8',
                            ),
                        ) as Record<string, string>,
                ),
            ) as Record<string, string>,
        );

    it('are read', () => {
        expect(folders).toContain('booking_steps');
        expect(wordsOf('bn').length).toBeGreaterThan(200);
    });

    it.each([
        ['en', /(?<!if )(nothing was|nobody has) paid/i],
        ['bn', /(?<!চাপে )টাকা(ও)? দেওয়া হয়নি/],
    ] as const)('never claim that nothing was paid (%s)', (locale, claim) => {
        expect(
            wordsOf(locale)
                .filter(([, words]) =>
                    new RegExp(claim.source.normalize('NFC'), 'i').test(
                        words.normalize('NFC'),
                    ),
                )
                .map(([key]) => key),
        ).toEqual(FROM_THE_SERVER[locale]);
    });
});
