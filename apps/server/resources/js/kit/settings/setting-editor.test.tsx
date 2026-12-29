// SettingEditor (plan-WP-09 decision 9): one component, driven by the definition. bool a switch,
// int and duration a number with the unit, money whole taka, bp a percent with two decimals sent
// as integer basis points, text and enum, text_list limited to `allowed` (two_step.roles_may_disable
// offers only PAT, FAD, DOC, DUT), int_list chips, and the json shapes as forms (bilingual, the
// rate-limit pair, HH:MM values, the int map); a JSON text area only for a json key with no form.
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createRef, useState } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { SettingDefinitionProp, SettingValue } from '@/types/admin-pages';
import { SettingEditor } from './setting-editor';
import type { SettingEditorHandle } from './setting-editor';

function definition(
    over: Partial<SettingDefinitionProp>,
): SettingDefinitionProp {
    return {
        key: 'x.key',
        label: { en: 'A setting', bn: 'একটি সেটিং' },
        description: { en: 'What it does.', bn: 'এটি কী করে।' },
        type: 'int',
        min: 0,
        max: 1000,
        allowed: null,
        scopes: ['global'],
        effect: 'now',
        sensitive: false,
        needsStepUp: false,
        stepUpClass: 'none',
        default: 0,
        ...over,
    };
}

function Harness({
    def,
    start,
    onChange,
}: {
    def: SettingDefinitionProp;
    start: SettingValue;
    onChange: (value: SettingValue) => void;
}) {
    const [value, setValue] = useState<SettingValue>(start);

    return (
        <SettingEditor
            definition={def}
            value={value}
            onChange={(next) => {
                setValue(next);
                onChange(next);
            }}
        />
    );
}

describe('SettingEditor', () => {
    it.each(['int', 'money_taka'] as const)(
        'is readable again when the page brings another value, %s',
        async (type) => {
            const editor = createRef<SettingEditorHandle>();
            const given = (value: number) => (
                <SettingEditor
                    ref={editor}
                    definition={definition({ type })}
                    value={value}
                    onChange={vi.fn()}
                />
            );
            const { rerender } = renderKit(given(500));
            const box = screen.getByRole('textbox');
            await userEvent.type(box, 'x');
            act(() => {
                expect(editor.current?.isReadable()).toBe(false);
            });
            expect(box).toBeInvalid();

            rerender(given(700));
            expect(box).toHaveValue('700');
            expect(box).toBeValid();
            act(() => {
                expect(editor.current?.isReadable()).toBe(true);
            });
        },
    );

    it('bp: a percent with two decimals, sent as integer basis points', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(
            <Harness
                def={definition({
                    key: 'payments.platform_fee_bp',
                    type: 'bp',
                    max: 10000,
                })}
                start={2000}
                onChange={onChange}
            />,
        );

        const box = screen.getByRole('textbox', { name: /New value/ });
        expect(box).toHaveValue('20.00');
        await user.clear(box);
        await user.type(box, '18.5');

        expect(onChange).toHaveBeenLastCalledWith(1850);
    });

    it('int: a number with the unit from the key', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(
            <Harness
                def={definition({ key: 'noshow.patient_grace_minutes' })}
                start={10}
                onChange={onChange}
            />,
        );

        const box = screen.getByRole('textbox', { name: /minutes/ });
        await user.clear(box);
        await user.type(box, '15');

        expect(onChange).toHaveBeenLastCalledWith(15);
    });

    it('bool: a switch', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(
            <Harness
                def={definition({ key: 'dues.allowed', type: 'bool' })}
                start={false}
                onChange={onChange}
            />,
        );

        await user.click(screen.getByRole('switch'));

        expect(onChange).toHaveBeenLastCalledWith(true);
    });

    it('enum: a choice from allowed', () => {
        renderKit(
            <Harness
                def={definition({
                    key: 'lang.patient_default',
                    type: 'enum',
                    allowed: ['bn', 'en'],
                })}
                start="bn"
                onChange={vi.fn()}
            />,
        );

        expect(screen.getByRole('combobox')).toHaveValue('bn');
        expect(screen.getAllByRole('option').map((o) => o.textContent)).toEqual(
            expect.arrayContaining(['bn', 'en']),
        );
    });

    it('two_step.roles_may_disable offers only PAT, FAD, DOC and DUT', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(
            <Harness
                def={definition({
                    key: 'two_step.roles_may_disable',
                    type: 'text_list',
                    allowed: ['PAT', 'FAD', 'DOC', 'DUT', 'OPS'],
                })}
                start={['PAT', 'FAD', 'DOC', 'DUT']}
                onChange={onChange}
            />,
        );

        expect(screen.getAllByRole('checkbox')).toHaveLength(4);
        await user.click(screen.getByRole('checkbox', { name: /DUT/ }));

        expect(onChange).toHaveBeenLastCalledWith(['PAT', 'FAD', 'DOC']);
    });

    it('int_list: adds and removes whole numbers', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(
            <Harness
                def={definition({
                    key: 'reminders.minutes_before',
                    type: 'int_list',
                    min: 1,
                    max: 4,
                    allowed: { item_min: 5, item_max: 2880 },
                })}
                start={[60]}
                onChange={onChange}
            />,
        );

        await user.type(screen.getByRole('textbox', { name: /Add/ }), '1440');
        await user.click(screen.getByRole('button', { name: 'Add' }));
        expect(onChange).toHaveBeenLastCalledWith([60, 1440]);

        await user.click(screen.getByRole('button', { name: 'Remove 60' }));
        expect(onChange).toHaveBeenLastCalledWith([1440]);
    });

    it('json bilingual: a Bangla and an English field', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(
            <Harness
                def={definition({
                    key: 'coverage.outside_text',
                    type: 'json',
                    allowed: { required_keys: ['bn', 'en'] },
                })}
                start={{ bn: 'ক', en: 'a' }}
                onChange={onChange}
            />,
        );

        await user.type(screen.getByRole('textbox', { name: 'English' }), 'b');

        expect(onChange).toHaveBeenLastCalledWith({ bn: 'ক', en: 'ab' });
        expect(screen.queryByRole('textbox', { name: /JSON/ })).toBeNull();
    });

    it('json rate limit: a count and minutes', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(
            <Harness
                def={definition({
                    key: 'rate_limits.api',
                    type: 'json',
                    min: 1,
                    max: 10000,
                })}
                start={[120, 1]}
                onChange={onChange}
            />,
        );

        const count = screen.getByRole('textbox', { name: 'Requests' });
        await user.clear(count);
        await user.type(count, '60');

        expect(onChange).toHaveBeenLastCalledWith([60, 1]);
        expect(screen.getByRole('textbox', { name: 'In minutes' })).toHaveValue(
            '1',
        );
    });

    it('json named rate limits: one pair per name', () => {
        renderKit(
            <Harness
                def={definition({
                    key: 'rate_limits.otp_verify',
                    type: 'json',
                    min: 1,
                    max: 10000,
                })}
                start={{ per_phone: [5, 30], per_ip: [60, 60] }}
                onChange={vi.fn()}
            />,
        );

        expect(
            screen.getAllByRole('textbox', { name: 'Requests' }),
        ).toHaveLength(2);
        expect(screen.getByText('per_phone')).toBeInTheDocument();
    });

    it('json HH:MM values: time fields', () => {
        renderKit(
            <Harness
                def={definition({
                    key: 'notifications.quiet_hours',
                    type: 'json',
                    min: null,
                    max: null,
                    allowed: { required_keys: ['from', 'to'] },
                })}
                start={{ from: '23:00', to: '07:00' }}
                onChange={vi.fn()}
            />,
        );

        expect(screen.getByRole('textbox', { name: 'from' })).toHaveValue(
            '23:00',
        );
        expect(screen.getByRole('textbox', { name: 'to' })).toHaveValue(
            '07:00',
        );
    });

    it('json int map: one whole-number field per required key', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(
            <Harness
                def={definition({
                    key: 'text.max_chars',
                    type: 'json',
                    min: 100,
                    max: 10000,
                    allowed: { required_keys: ['default', 'symptoms', 'chat'] },
                })}
                start={{ default: 2000, symptoms: 1000, chat: 1000 }}
                onChange={onChange}
            />,
        );

        const chat = screen.getByRole('textbox', { name: 'chat' });
        await user.clear(chat);
        await user.type(chat, '500');

        expect(onChange).toHaveBeenLastCalledWith({
            default: 2000,
            symptoms: 1000,
            chat: 500,
        });
    });

    it('json with no form: a JSON text area', () => {
        renderKit(
            <Harness
                def={definition({
                    key: 'documents.number_prefix',
                    type: 'json',
                    min: null,
                    max: null,
                    allowed: {
                        required_keys: ['receipt', 'invoice', 'credit_note'],
                    },
                })}
                start={{ receipt: 'RCT', invoice: 'INV', credit_note: 'CRN' }}
                onChange={vi.fn()}
            />,
        );

        expect(
            screen.getByRole('textbox', { name: /Value as JSON/ }),
        ).toBeInTheDocument();
    });

    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'has no axe violation, %s',
        async (_name, look) => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <div>
                    <Harness
                        def={definition({
                            key: 'payments.platform_fee_bp',
                            type: 'bp',
                            max: 10000,
                        })}
                        start={2000}
                        onChange={vi.fn()}
                    />
                    <Harness
                        def={definition({
                            key: 'coverage.outside_text',
                            type: 'json',
                            allowed: { required_keys: ['bn', 'en'] },
                        })}
                        start={{ bn: 'ক', en: 'a' }}
                        onChange={vi.fn()}
                    />
                </div>,
                { locale: look.locale },
            );

            expect(
                screen.getAllByText(
                    look.locale === 'bn' ? /নতুন মান/ : /New value/,
                ).length,
            ).toBeGreaterThan(0);
            await expectNoAxeViolations(container);
        },
    );
});
