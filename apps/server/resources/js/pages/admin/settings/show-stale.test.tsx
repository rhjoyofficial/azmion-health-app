// AD-32 against a lost update (review RW8E2, M10): the typed value and the version of the level it
// is typed for (everyone, or one target) are ONE snapshot. A level another admin changed meanwhile
// holds the check back until the fresh value is loaded; another level that is chosen brings its
// own version, and the typing goes along.
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { FEE_URL, feePreview, settingShow } from '@/kit/test/admin-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { SettingShowPageProps } from '@/types/admin-pages';
import SettingShow from './show';

type User = ReturnType<typeof userEvent.setup>;

const CHANGED = 'This was changed by someone else after you opened the form.';

const first = settingShow();

/** The page after another admin set the fee for everyone to 22 percent. */
const second: SettingShowPageProps = {
    ...first,
    global: { ...first.global, value: 2200, expectedVersion: 5 },
};

const box = () => screen.getByRole('textbox', { name: /New value/ });
const check = () => screen.getByRole('button', { name: 'Check the change' });

async function typeValue(user: User, value: string) {
    await user.clear(box());
    await user.type(box(), value);
}

/** The body of the last request to the preview. */
async function checked(user: User) {
    await user.click(check());

    const calls = vi
        .mocked(fetch)
        .mock.calls.filter(([url]) => url === `${FEE_URL}/preview`);

    expect(calls.length).toBeGreaterThan(0);

    return JSON.parse(calls.at(-1)![1]!.body as string) as Record<
        string,
        unknown
    >;
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(FEE_URL, { permissions: ['settings.edit'] });
    vi.stubGlobal(
        'fetch',
        vi.fn(
            async (url: string) =>
                new Response(
                    JSON.stringify(
                        url.includes('scope-targets')
                            ? { data: [{ id: 'sp-1', label: 'Paediatrics' }] }
                            : feePreview(),
                    ),
                ),
        ),
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('setting editor, a newer value under a kept page', () => {
    it('typing is kept, and nothing is checked until the fresh value is loaded', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<SettingShow {...first} />);

        await typeValue(user, '18');
        rerender(<SettingShow {...second} />);

        expect(screen.getByText(CHANGED)).toBeInTheDocument();
        expect(box()).toHaveValue('18');
        expect(check()).toBeDisabled();

        await user.click(
            screen.getByRole('button', { name: 'Load the fresh values' }),
        );
        expect(box()).toHaveValue('22.00');
        await typeValue(user, '18');

        expect(await checked(user)).toMatchObject({
            value: 1800,
            expectedVersion: 5,
        });
    });

    it('an untouched editor goes on from the fresh value', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<SettingShow {...first} />);

        rerender(<SettingShow {...second} />);

        expect(screen.queryByText(CHANGED)).toBeNull();
        expect(box()).toHaveValue('22.00');
        expect(await checked(user)).toMatchObject({
            value: 2200,
            expectedVersion: 5,
        });
    });

    it('a value offered again from the history stands on the version of the page it came with', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(
            <SettingShow {...first} prefill={2500} />,
        );

        expect(box()).toHaveValue('25.00');
        expect(await checked(user)).toMatchObject({
            value: 2500,
            expectedVersion: 4,
        });
        await user.keyboard('{Escape}');
        rerender(<SettingShow {...second} prefill={2500} />);

        expect(box()).toHaveValue('25.00');
        expect(check()).toBeDisabled();
    });

    it('another target brings its own version, and the typing goes along', async () => {
        const user = userEvent.setup();
        renderKit(<SettingShow {...first} />);

        await typeValue(user, '18');
        await user.selectOptions(
            screen.getByRole('combobox', {
                name: new RegExp(`^${w('en', 'admin_settings.editor.scope')}`),
            }),
            'speciality',
        );
        await user.type(screen.getByRole('searchbox'), 'paed');
        await user.click(
            await screen.findByRole('button', { name: 'Paediatrics' }),
        );

        expect(screen.queryByText(CHANGED)).toBeNull();
        expect(box()).toHaveValue('18');
        const body = await checked(user);

        await waitFor(() =>
            expect(body).toMatchObject({
                value: 1800,
                scope: 'speciality',
                scopeId: 'sp-1',
                expectedVersion: 2,
            }),
        );
    });
});
