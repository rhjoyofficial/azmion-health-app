// ScopePicker (plan-WP-09 decision 6): who a change applies to. Everyone, or one target of a
// scope type the definition allows, found by name through the scope-target URL of the props
// (GET ?q=, 2 to 50 characters, JSON {data: [{id, label}]}).
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ScopePicker } from './scope-picker';
import type { ScopeChoice } from './scope-picker';

afterEach(() => {
    vi.unstubAllGlobals();
});

function Harness({ onChange }: { onChange: (choice: ScopeChoice) => void }) {
    const [choice, setChoice] = useState<ScopeChoice>({
        scope: 'global',
        scopeId: null,
        label: null,
    });

    return (
        <ScopePicker
            scopes={['global', 'speciality', 'doctor']}
            urls={{
                speciality: '/admin/settings/scope-targets/speciality',
                doctor: '/admin/settings/scope-targets/doctor',
            }}
            value={choice}
            onChange={(next) => {
                setChoice(next);
                onChange(next);
            }}
        />
    );
}

describe('ScopePicker', () => {
    it('finds a target by name and picks it', async () => {
        const fetchMock = vi.fn(
            async () =>
                new Response(
                    JSON.stringify({
                        data: [{ id: 'sp-1', label: 'Paediatrics' }],
                    }),
                    { status: 200 },
                ),
        );
        vi.stubGlobal('fetch', fetchMock);
        const user = userEvent.setup();
        const onChange = vi.fn();
        renderKit(<Harness onChange={onChange} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Applies to' }),
            'speciality',
        );
        await user.type(screen.getByRole('searchbox'), 'pa');

        await waitFor(() =>
            expect(fetchMock).toHaveBeenCalledWith(
                '/admin/settings/scope-targets/speciality?q=pa',
                expect.objectContaining({ method: 'GET' }),
            ),
        );
        await user.click(
            await screen.findByRole('button', { name: 'Paediatrics' }),
        );

        expect(onChange).toHaveBeenLastCalledWith({
            scope: 'speciality',
            scopeId: 'sp-1',
            label: 'Paediatrics',
        });
    });

    it('asks nothing for fewer than 2 characters', async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
        const user = userEvent.setup();
        renderKit(<Harness onChange={vi.fn()} />);

        await user.selectOptions(
            screen.getByRole('combobox', { name: 'Applies to' }),
            'doctor',
        );
        await user.type(screen.getByRole('searchbox'), 'a');

        expect(fetchMock).not.toHaveBeenCalled();
    });

    it.each(LOOKS.map((look) => [lookName(look), look] as const))(
        'has no axe violation, %s',
        async (_name, look) => {
            applyTheme(look.theme);
            const { container } = renderKit(<Harness onChange={vi.fn()} />, {
                locale: look.locale,
            });

            await expectNoAxeViolations(container);
        },
    );
});
