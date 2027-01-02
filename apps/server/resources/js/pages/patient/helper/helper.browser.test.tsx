// The helper of the patients in a real browser (plan-WP-21, PA-75 to PA-77): a small cheap phone, 360 px wide, in Bangla and English, day
// and night, with large text and with the keyboard alone. axe runs with the contrast rule on real colours.
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { combinations, renderKitPage } from '@/kit/test/browser-pages';
import { expectNoAxeViolationsAll } from '@/kit/test/browser-setup';
import { expectFits, shoot } from '@/kit/test/browser-shots';
import { tooSmall } from '@/kit/test/browser-touch';
import { w } from '@/kit/test/lang-words';
import type { HelperPage, HelperTalk } from '@/types/helper-pages';
import type { Locale } from '@/types/ui-kit';
import DoctorAnswer from '../doctor-chats/show';
import Helper from './index';
import {
    doctorAnswer,
    help,
    helperLine,
    helperPage,
    helperTalk,
} from './samples';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', () => ({ requestJson }));
// The live line needs a server.
vi.mock('@/kit/helper/live', () => ({ default: () => null }));

const name = 'মোছাম্মৎ রহিমা খাতুন চৌধুরী';
const props = { auth: { user: { id: 'u1', name } } };
const url = '/app/helper?person=p1';
const sent = (talk: HelperTalk, isDanger = false) => ({
    ok: true,
    status: 201,
    data: { talk, isDanger, isKept: true },
});
const danger = helperTalk({ level: 'danger', help });

const states: [string, ReactElement][] = [
    ['first', <Helper key="1" {...long()} />],
    ['talk', <Helper key="2" {...long({ talk: helperTalk() })} />],
    ['danger', <Helper key="3" {...long({ talk: danger })} />],
    [
        'answer',
        <DoctorAnswer
            key="4"
            {...doctorAnswer({ state: 'late' })}
            barName={name}
            person={{ name }}
        />,
    ],
    [
        'answered',
        <DoctorAnswer
            key="5"
            {...doctorAnswer({
                state: 'answered',
                lines: [
                    {
                        id: 'x2',
                        isDoctor: true,
                        text: 'Drink water, and come if it stays.',
                        doctor: `Dr. ${name}, BMDC A-12345`,
                        at: '2027-01-15T08:05:00Z',
                    },
                ],
            })}
            barName={name}
            person={{ name }}
        />,
    ],
    [
        'unpaid',
        <Helper
            key="6"
            {...long({
                talk: helperTalk({
                    doctor: {
                        canSend: true,
                        isOnDuty: true,
                        feeTaka: 12500,
                        chatId: 'c1',
                        fee: {
                            taka: 12500,
                            payBy: '2027-01-15T18:15:00Z',
                            payUrl: '/app/people/p1/doctor-chats/c1/pay',
                        },
                    },
                }),
            })}
        />,
    ],
    ...([true, false] as const).map((isMine): [string, ReactElement] => [
        isMine ? 'late-paid' : 'late-paid-by-other',
        <DoctorAnswer
            key={isMine ? '7' : '8'}
            {...doctorAnswer({
                state: 'late',
                paid: {
                    taka: 12500,
                    paymentUrl: isMine ? '/app/payments/k1' : null,
                    isAsked: false,
                },
            })}
            barName={name}
            person={{ name }}
        />,
    ]),
];
/** Long names and a long medicine: they must break and never push the page wide. */
function long(over: Partial<HelperPage> = {}): HelperPage {
    return helperPage({
        barName: name,
        person: { id: 'p1', name },
        medicines: [
            { id: 'm1', name: 'Paracetamol/Caffeine 500 mg + 65 mg tablet' },
        ],
        ...over,
    });
}

async function open(
    element: ReactElement,
    locale: Locale,
    look: { theme?: 'light' | 'dark'; largeText?: boolean } = {},
) {
    await renderKitPage(element, { ...look, locale, url, props });
    await expect.element(page.getByRole('main')).toBeInTheDocument();
}

beforeEach(() => requestJson.mockReset());

describe.each(states)('%s', (state, element) => {
    it.each(combinations)('$theme, $locale', async ({ theme, locale }) => {
        await page.viewport(360, 800);
        await open(element, locale, { theme });

        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(
            `W21-helper-${state}-360-${locale}-${theme}.png`,
            360,
            'wp-09',
        );
    });

    it.each(['bn', 'en'] as const)(
        '%s: fits with large text (130), targets for a finger',
        async (locale) => {
            await page.viewport(360, 800);
            await open(element, locale, { largeText: true });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );
});

// PA-76 opens inside the talk: every own line has a tick, and a long word may not push the page wide.
describe('what goes to the doctor', () => {
    const talk = helperTalk({
        level: 'danger',
        help,
        lines: [
            helperLine({ id: 'l1', isMe: true, text: 'গলা শুকিয়ে যায়' }),
            helperLine({ id: 'l2', isMe: true, text: 'a'.repeat(90) }),
        ],
    });
    const openSend = async (
        locale: Locale,
        look: { theme?: 'light' | 'dark'; largeText?: boolean },
    ) => {
        await page.viewport(360, 800);
        await open(<Helper {...long({ talk })} />, locale, look);
        await userEvent.click(
            page.getByRole('button', {
                name: w(locale, 'helper_page.send.open'),
            }),
        );
        await expect
            .element(
                page.getByRole('heading', {
                    name: w(locale, 'helper_page.send.title'),
                }),
            )
            .toBeInTheDocument();
    };

    it.each(combinations)('$theme, $locale', async ({ theme, locale }) => {
        await openSend(locale, { theme });

        expectFits(360);
        await expectNoAxeViolationsAll();
        await shoot(`W21-helper-send-360-${locale}-${theme}.png`, 360, 'wp-09');
    });

    it.each(['bn', 'en'] as const)(
        '%s: fits with large text (130), targets for a finger',
        async (locale) => {
            await openSend(locale, { largeText: true });

            expectFits(360);
            expect(tooSmall()).toEqual([]);
        },
    );
});

describe.each(['bn', 'en'] as const)(
    'with the keyboard alone, %s',
    (locale) => {
        const field = () =>
            page.getByRole('textbox', { name: w(locale, 'helper_page.field') });

        it('a danger comes into sight, has the focus and offers 999 next', async () => {
            await page.viewport(360, 800);
            await open(<Helper {...long({ talk: helperTalk() })} />, locale);
            requestJson.mockResolvedValue(sent(danger, true));
            await userEvent.fill(field(), 'শ্বাস নিতে পারছি না');
            await userEvent.keyboard('{Tab}{Enter}');

            const alert = page.getByRole('alert');
            await expect.element(alert).toHaveFocus();
            const box = alert.element().getBoundingClientRect();
            expect(box.top).toBeGreaterThanOrEqual(0);
            expect(box.top).toBeLessThan(800);
            await userEvent.keyboard('{Tab}');
            expect(document.activeElement?.getAttribute('href')).toBe(
                'tel:999',
            );
        });

        it('stays of use when the service stops in the middle', async () => {
            await page.viewport(360, 800);
            await open(<Helper {...long({ talk: helperTalk() })} />, locale);
            requestJson.mockResolvedValue({
                ok: false,
                status: 0,
                errors: {},
                code: null,
                message: null,
            });
            await userEvent.fill(field(), 'গলা শুকিয়ে যায়');
            await userEvent.keyboard('{Tab}{Enter}');

            await expect
                .element(
                    page.getByText(w(locale, 'helper_page.not_sent'), {
                        exact: false,
                    }),
                )
                .toBeInTheDocument();
            await expect.element(field()).toHaveValue('গলা শুকিয়ে যায়');
            requestJson.mockResolvedValue(
                sent(
                    helperTalk({
                        lines: [
                            helperLine({ isMe: true, text: 'গলা শুকিয়ে যায়' }),
                        ],
                    }),
                ),
            );
            await userEvent.click(
                page.getByRole('button', {
                    name: w(locale, 'helper_page.again'),
                }),
            );
            await expect.element(field()).toHaveValue('');
        });
    },
);
