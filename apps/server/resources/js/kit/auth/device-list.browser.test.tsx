// The device list in a real browser (walk of WP-11, P1): on a phone the button "Sign out this device"
// stood beside the words and pressed them to 5 px, letter under letter. This is the page where one
// decides which device is a stranger, so the words come first.
import { describe, expect, it } from 'vite-plus/test';
import { page } from 'vite-plus/test/browser/context';
import { renderKitPage } from '@/kit/test/browser-pages';
import { expectFits } from '@/kit/test/browser-shots';
import { w } from '@/kit/test/lang-words';
import type { DeviceRow } from '@/types/auth-pages';
import type { Locale } from '@/types/ui-kit';
import { DeviceList } from './device-list';
import { AuthWorkArea } from './session-timeout-dialog';

const other = (id: string, name: string): DeviceRow => ({
    id,
    name,
    app: 'web',
    platform: 'web',
    isThisDevice: false,
    state: 'signed_in',
    lastSeenAt: '2026-12-14T10:00:00Z',
    signedInAt: '2026-12-01T10:00:00Z',
    ipMasked: '103.12.45.x',
});

const devices: DeviceRow[] = [
    { ...other('d1', 'Chrome on Android'), isThisDevice: true },
    other('d2', 'Chrome on Windows'),
    other(
        'd3',
        'Samsung Internet Browser Beta 27.0.1 on Android tablet SM-X916',
    ),
    other('d4', 'Reallylongdevicenamewithoutanyspaceinitatall-1234567890'),
];

async function open(width: number, locale: Locale, largeText: boolean) {
    await page.viewport(width, 800);
    // The card and the frame of the security page (two-step-panel.tsx), so that the row is as wide as there.
    await renderKitPage(
        <AuthWorkArea surface="console" title="Security" activeKey="security">
            <section className="rounded-lg border border-border-default bg-surface-card p-6 max-md:p-4">
                <DeviceList
                    devices={devices}
                    revokeUrls={{ d2: '/d/d2', d3: '/d/d3', d4: '/d/d4' }}
                    signOutOthersUrl="/d/others"
                />
            </section>
        </AuthWorkArea>,
        {
            locale,
            largeText,
            props: {
                auth: {
                    user: { id: 'u1', name: 'Sadia Islam' },
                    permissions: [],
                },
            },
        },
    );
}

/** The row of a device that is not the one in the hand: its box, the name, the button. */
const rows = (locale: Locale) =>
    devices.slice(1).map(({ name }) => {
        const label = [...document.querySelectorAll('li p')].find(
            (p) => p.textContent === name,
        )!;
        const row = label.closest('li')!;
        const button = row.querySelector('button')!;
        expect(button.textContent).toBe(w(locale, 'auth.sign_out_device'));

        return {
            row: row.getBoundingClientRect(),
            words: label.getBoundingClientRect(),
            button: button.getBoundingClientRect(),
            parts: [...row.querySelectorAll('*')].map((part) =>
                part.getBoundingClientRect(),
            ),
        };
    });

describe('the words of a device', () => {
    it.each(
        [360, 320].flatMap((width) =>
            (['bn', 'en'] as const).flatMap((locale) =>
                [false, true].map((largeText) => ({
                    width,
                    locale,
                    largeText,
                    name: `${width} ${locale} ${largeText ? '130 %' : '100 %'}`,
                })),
            ),
        ),
    )(
        'have at least half of the row on a phone: $name',
        async ({ width, locale, largeText }) => {
            await open(width, locale, largeText);

            for (const { row, words, parts } of rows(locale)) {
                expect(words.width).toBeGreaterThanOrEqual(row.width / 2);
                for (const part of parts) {
                    expect(part.left).toBeGreaterThanOrEqual(row.left - 0.5);
                    expect(part.right).toBeLessThanOrEqual(row.right + 0.5);
                }
            }
            expectFits(width);
        },
    );

    it.each(['bn', 'en'] as const)(
        'keep the button beside them at 1440 (%s)',
        async (locale) => {
            await open(1440, locale, false);

            for (const { row, words, button } of rows(locale)) {
                expect(button.left).toBeGreaterThanOrEqual(words.right);
                expect(button.top).toBeLessThan(words.bottom);
                expect(words.width).toBeGreaterThanOrEqual(row.width / 2);
            }
        },
    );
});
