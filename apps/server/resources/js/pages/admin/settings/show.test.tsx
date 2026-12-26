// AD-32 editor and AD-33 confirm (plan-WP-09 decisions 3 to 11): the value for everyone and every
// override, Remove override, the scheduled changes with their cancel, the editor by type, the
// preview before the confirm, the confirm with old and new value, warnings that never block,
// problems that do, the reason, and the save through the step-up aware sender. Both languages,
// Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type {
    SettingPreview,
    SettingShowPageProps,
    SettingValue,
} from '@/types/admin-pages';
import SettingShow from './show';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const base = '/admin/settings/payments.platform_fee_bp';

const props: SettingShowPageProps = {
    definition: {
        key: 'payments.platform_fee_bp',
        label: { en: 'Platform fee', bn: 'প্ল্যাটফর্ম ফি' },
        description: {
            en: 'Our share of each paid consult.',
            bn: 'প্রতিটি পরামর্শ ফি থেকে আমাদের অংশ।',
        },
        type: 'bp',
        min: 0,
        max: 10000,
        allowed: null,
        scopes: ['global', 'speciality'],
        effect: 'new_records',
        sensitive: true,
        needsStepUp: true,
        stepUpClass: 'money',
        default: 2000,
    },
    canEdit: true,
    canSeeHistory: true,
    global: {
        scope: 'global',
        scopeId: null,
        scopeLabel: null,
        value: 2000,
        isCleared: false,
        expectedVersion: 4,
        clearUrl: null,
    },
    overrides: [
        {
            scope: 'speciality',
            scopeId: 'sp-1',
            scopeLabel: 'Paediatrics',
            value: 1500,
            isCleared: false,
            expectedVersion: 2,
            clearUrl: `${base}/overrides/speciality/sp-1`,
        },
    ],
    scheduled: [
        {
            changeId: 'c1',
            scope: 'global',
            scopeId: null,
            scopeLabel: null,
            action: 'set',
            value: 2500,
            effectiveFrom: '2027-01-01T00:00:00+06:00',
            changedBy: 'Rafiq Hasan',
            cancelUrl: `${base}/scheduled/c1/cancel`,
        },
    ],
    prefill: undefined,
    write: { stepUp: true },
    actions: {
        preview: `${base}/preview`,
        save: base,
        history: `${base}/history`,
        scopeTargets: {
            speciality: '/admin/settings/scope-targets/speciality',
        },
        back: '/admin/settings',
    },
};

const preview: SettingPreview = {
    value: 1800,
    effect: 'new_records',
    effectiveFrom: '2026-12-19T10:00:00+06:00',
    problems: [],
    warnings: [],
};

function answer(body: unknown, status = 200) {
    const fetchMock = vi.fn(
        async () => new Response(JSON.stringify(body), { status }),
    );
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(base, { permissions: ['settings.edit'] });
});

afterEach(() => {
    vi.unstubAllGlobals();
});

async function typeNewValue(
    user: ReturnType<typeof userEvent.setup>,
    value: string,
) {
    const box = screen.getByRole('textbox', { name: /New value/ });
    await user.clear(box);
    await user.type(box, value);
}

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'setting editor page, %s',
    (_name, look) => {
        it('has the title, the levels, the glossary words and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<SettingShow {...props} />, {
                locale: look.locale,
            });

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: look.locale === 'bn' ? 'প্ল্যাটফর্ম ফি' : 'Platform fee',
                }),
            ).toBeInTheDocument();
            const words =
                look.locale === 'bn'
                    ? [
                          'আলাদা মান সরান',
                          'নির্ধারিত পরিবর্তন বাতিল করুন',
                          'পরে কার্যকর করার সময় ঠিক করুন',
                          'এই বিশেষত্বের জন্য আলাদা মান',
                          'ইতিহাস',
                      ]
                    : [
                          'Remove override',
                          'Cancel the scheduled change',
                          'Schedule for later',
                          'Override for this speciality',
                          'History',
                      ];
            for (const word of words) {
                expect(screen.getAllByText(word).length).toBeGreaterThan(0);
            }
            await expectNoAxeViolations(container);
        });
    },
);

describe('setting editor page', () => {
    it('shows the value for everyone and each override with its target', () => {
        renderKit(<SettingShow {...props} />);

        expect(screen.getAllByText('20.00 %').length).toBeGreaterThan(0);
        expect(screen.getByText('15.00 %')).toBeInTheDocument();
        expect(screen.getAllByText(/Paediatrics/).length).toBeGreaterThan(0);
        expect(screen.getByRole('link', { name: 'History' })).toHaveAttribute(
            'href',
            `${base}/history`,
        );
    });

    it('previews, confirms with old and new value, then saves with the reason', async () => {
        const fetchMock = answer(preview);
        const user = userEvent.setup();
        renderKit(<SettingShow {...props} />);

        await typeNewValue(user, '18');
        await user.click(
            screen.getByRole('button', { name: 'Check the change' }),
        );

        await waitFor(() =>
            expect(fetchMock).toHaveBeenCalledWith(
                `${base}/preview`,
                expect.objectContaining({ method: 'POST' }),
            ),
        );
        const sent = JSON.parse(
            (fetchMock.mock.calls[0] as unknown as [string, RequestInit])[1]
                .body as string,
        );
        expect(sent).toEqual({
            value: 1800,
            scope: 'global',
            scopeId: null,
            effectiveFrom: null,
            expectedVersion: 4,
        });

        const dialog = await screen.findByRole('alertdialog', {
            name: 'Change Platform fee?',
        });
        expect(dialog).toHaveTextContent('Old value');
        expect(dialog).toHaveTextContent('18.00 %');

        await user.type(
            screen.getByRole('textbox', { name: /Reason for the change/ }),
            'Launch offer',
        );
        await user.click(screen.getByRole('button', { name: 'Save change' }));

        expect(visit).toHaveBeenCalledWith(
            base,
            expect.objectContaining({
                method: 'put',
                data: {
                    value: 1800,
                    scope: 'global',
                    scopeId: null,
                    effectiveFrom: null,
                    expectedVersion: 4,
                    reason: 'Launch offer',
                    confirmWarnings: false,
                },
            }),
        );

        // The line dies or the server fails: the question stays with its reason, and it can be sent again.
        act(() => {
            const options = visit.mock.lastCall![1]!;
            options.onNetworkError?.(new Error('offline'));
            options.onHttpException?.({ status: 500 } as never);
            options.onFinish?.({} as never);
        });
        expect(screen.getByRole('alertdialog')).toBeInTheDocument();
        expect(
            screen.getByRole('textbox', { name: /Reason for the change/ }),
        ).toHaveValue('Launch offer');
        expect(
            screen.getByRole('button', { name: 'Save change' }),
        ).toBeEnabled();
    });

    it('warnings are shown and do not block; they go back as confirmWarnings', async () => {
        answer({
            ...preview,
            warnings: [
                'The 1,200 outstanding tokens are worth 10৳ now and 8৳ at the new rate.',
            ],
        });
        const user = userEvent.setup();
        renderKit(<SettingShow {...props} />);

        await typeNewValue(user, '18');
        await user.click(
            screen.getByRole('button', { name: 'Check the change' }),
        );
        await screen.findByText(/outstanding tokens/);
        await user.type(
            screen.getByRole('textbox', { name: /Reason for the change/ }),
            'x',
        );
        await user.click(screen.getByRole('button', { name: 'Save change' }));

        expect(visit).toHaveBeenCalledWith(
            base,
            expect.objectContaining({
                data: expect.objectContaining({ confirmWarnings: true }),
            }),
        );
    });

    it('problems block the save: no confirm opens', async () => {
        answer({ ...preview, problems: ['Must be below the doctor share.'] });
        const user = userEvent.setup();
        renderKit(<SettingShow {...props} />);

        await typeNewValue(user, '18');
        await user.click(
            screen.getByRole('button', { name: 'Check the change' }),
        );

        expect(
            await screen.findByText('Must be below the doctor share.'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });

    it('a refused value shows the server message by the field', async () => {
        answer({ message: 'x', errors: { value: ['At most 100.00 %.'] } }, 422);
        const user = userEvent.setup();
        renderKit(<SettingShow {...props} />);

        await typeNewValue(user, '180');
        await user.click(
            screen.getByRole('button', { name: 'Check the change' }),
        );

        expect(
            await screen.findByText('At most 100.00 %.'),
        ).toBeInTheDocument();
    });

    // WALK-W12A-2, finding E: the window opened with the old value as the new one, or with "12" for "12.5".
    describe('what cannot be read is refused with words, never cut or left out', () => {
        const opened = (
            over: Partial<SettingShowPageProps['definition']>,
            value: SettingValue,
            label: string | RegExp = /New value/,
        ) => {
            const fetchMock = answer(preview);
            renderKit(
                <SettingShow
                    {...props}
                    definition={{ ...props.definition, ...over }}
                    global={{ ...props.global, value }}
                />,
            );
            const user = userEvent.setup();
            const box = screen.getByRole('textbox', { name: label });

            return {
                box,
                fetchMock,
                type: async (typed: string) => {
                    await user.clear(box);

                    if (typed !== '') {
                        await user.type(box, typed);
                    }
                },
                check: () =>
                    user.click(
                        screen.getByRole('button', {
                            name: 'Check the change',
                        }),
                    ),
                sent: () => {
                    const [, init] = fetchMock.mock.lastCall as unknown as [
                        string,
                        RequestInit,
                    ];

                    return (
                        JSON.parse(init.body as string) as {
                            value: SettingValue;
                        }
                    ).value;
                },
            };
        };
        const whole = { key: 'booking.hold_minutes', type: 'int' } as const;

        it.each(['ten', '', '12.5', '1e3'])(
            'a whole number: "%s"',
            async (typed) => {
                const page = opened(whole, 10);
                await page.type(typed);
                await page.check();

                expect(page.fetchMock).not.toHaveBeenCalled();
                expect(screen.queryByRole('alertdialog')).toBeNull();
                expect(page.box).toHaveValue(typed);
                expect(page.box).toHaveAccessibleDescription(
                    'Error: Type a whole number.',
                );
                expect(page.box).toHaveFocus();

                await page.type('12');
                expect(page.box).toBeValid();
                await page.check();
                expect(page.sent()).toBe(12);
            },
        );

        it('takes Bangla digits, as the fields for money and time do', async () => {
            const page = opened(whole, 10);
            await page.type('১২');
            await page.check();

            expect(page.sent()).toBe(12);
        });

        it.each(['much', '', '12.345'])('a percent: "%s"', async (typed) => {
            const page = opened({}, 2000);
            await page.type(typed);
            await page.check();

            expect(page.fetchMock).not.toHaveBeenCalled();
            expect(page.box).toHaveAccessibleDescription(
                /Type a percent with at most two decimals/,
            );
        });

        it.each([
            ['12.5', /Use whole taka only/],
            ['', /Type a whole number/],
        ])('whole taka: "%s"', async (typed, words) => {
            const page = opened(
                { key: 'fees.floor_taka', type: 'money_taka' },
                500,
            );
            await page.type(typed);
            await page.check();

            expect(page.fetchMock).not.toHaveBeenCalled();
            expect(page.box).toHaveAccessibleDescription(words);
        });

        it('one number of several, and says it at that one', async () => {
            const page = opened(
                { key: 'x.limit', type: 'json' },
                [5, 10],
                /minutes/i,
            );
            await page.type('ten');
            await page.check();

            expect(page.fetchMock).not.toHaveBeenCalled();
            expect(page.box).toHaveAccessibleDescription(
                'Error: Type a whole number.',
            );
            expect(screen.getAllByText('Type a whole number.')).toHaveLength(1);
        });

        it('a number of a list, also one that was typed and not added', async () => {
            const page = opened(
                { key: 'reminders.minutes_before', type: 'int_list' },
                [60],
                'Add a number',
            );
            const add = screen.getByRole('button', { name: 'Add' });
            await page.type('ten');
            await userEvent.click(add);
            expect(page.box).toHaveAccessibleDescription(
                'Error: Type a whole number.',
            );

            await page.type('30');
            await page.check();
            expect(page.fetchMock).not.toHaveBeenCalled();
            expect(page.box).toHaveAccessibleDescription(/not in the list yet/);

            await userEvent.click(add);
            await page.check();
            expect(page.sent()).toEqual([60, 30]);
        });

        it('a text that is not JSON', async () => {
            const page = opened(
                { key: 'x.free', type: 'json' },
                { a: 1 },
                /JSON/,
            );
            await page.type('no');
            await page.check();

            expect(page.fetchMock).not.toHaveBeenCalled();
            expect(page.box).toHaveAccessibleDescription(
                'Error: This is not valid JSON.',
            );
        });
    });

    it('a scheduled change sends the Dhaka time', async () => {
        const fetchMock = answer({
            ...preview,
            effectiveFrom: '2027-01-01T09:00:00+06:00',
        });
        const user = userEvent.setup();
        renderKit(<SettingShow {...props} />);

        await typeNewValue(user, '18');
        await user.click(
            screen.getByRole('checkbox', { name: 'Schedule for later' }),
        );
        await user.type(
            screen.getByRole('textbox', { name: /Date/ }),
            '01/01/2027',
        );
        await user.type(screen.getByRole('textbox', { name: /Time/ }), '09:00');
        await user.click(
            screen.getByRole('button', { name: 'Check the change' }),
        );

        await waitFor(() => expect(fetchMock).toHaveBeenCalled());
        const sent = JSON.parse(
            (fetchMock.mock.calls[0] as unknown as [string, RequestInit])[1]
                .body as string,
        );
        expect(sent.effectiveFrom).toBe('2027-01-01 09:00');
    });

    it('removes an override with a reason', async () => {
        const user = userEvent.setup();
        renderKit(<SettingShow {...props} />);

        await user.click(
            screen.getByRole('button', { name: /Remove override/ }),
        );
        await user.type(
            screen.getByRole('textbox', { name: /Reason for the change/ }),
            'Offer ended',
        );
        await user.click(
            screen.getByRole('button', { name: 'Remove override' }),
        );

        expect(visit).toHaveBeenCalledWith(
            `${base}/overrides/speciality/sp-1`,
            expect.objectContaining({
                method: 'delete',
                data: { expectedVersion: 2, reason: 'Offer ended' },
            }),
        );
    });

    it('cancels a scheduled change with a reason and the level version', async () => {
        const user = userEvent.setup();
        renderKit(<SettingShow {...props} />);

        await user.click(
            screen.getByRole('button', { name: 'Cancel the scheduled change' }),
        );
        await user.type(
            screen.getByRole('textbox', { name: /Reason for the change/ }),
            'Not now',
        );
        await user.click(
            screen
                .getAllByRole('button', { name: 'Cancel the scheduled change' })
                .at(-1)!,
        );

        expect(post).toHaveBeenCalledWith(
            `${base}/scheduled/c1/cancel`,
            { reason: 'Not now', expectedVersion: 4 },
            expect.any(Object),
        );
    });

    it('a user without the edit right sees the values only', () => {
        renderKit(
            <SettingShow
                {...props}
                canEdit={false}
                global={{ ...props.global }}
                overrides={props.overrides.map((level) => ({
                    ...level,
                    clearUrl: null,
                }))}
                scheduled={props.scheduled.map((change) => ({
                    ...change,
                    cancelUrl: null,
                }))}
                actions={{ ...props.actions, preview: null, save: null }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Check the change' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: /Remove override/ }),
        ).toBeNull();
        expect(
            screen.getByText('Your role may look at this but not change it.'),
        ).toBeInTheDocument();
    });

    it('a prefilled value starts the editor ("Use this value again")', () => {
        renderKit(<SettingShow {...props} prefill={2500} />);

        expect(screen.getByRole('textbox', { name: /New value/ })).toHaveValue(
            '25.00',
        );
    });

    it('a brand setting is not edited here', () => {
        renderKit(
            <SettingShow
                {...props}
                definition={{
                    ...props.definition,
                    key: 'brand.name_en',
                    type: 'text',
                    stepUpClass: 'brand',
                }}
                global={{ ...props.global, value: 'Dorodi' }}
                overrides={[]}
                scheduled={[]}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Check the change' }),
        ).toBeNull();
        expect(
            screen.getByRole('link', { name: 'Open the Brand page' }),
        ).toHaveAttribute('href', '/admin/brand');
    });

    it('a spec-class setting cannot be scheduled', () => {
        renderKit(
            <SettingShow
                {...props}
                definition={{
                    ...props.definition,
                    key: 'system.sample_mode',
                    type: 'bool',
                    stepUpClass: 'spec',
                }}
                global={{ ...props.global, value: true }}
                overrides={[]}
                scheduled={[]}
            />,
        );

        expect(
            screen.queryByRole('checkbox', { name: 'Schedule for later' }),
        ).toBeNull();
    });
});
