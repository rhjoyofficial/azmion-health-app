// The page of the own templates (plan-WP-19 decision 10): look, rename, throw away.
import { router } from '@inertiajs/react';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type * as Json from '@/kit/admin/request-json';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { shelf } from '@/kit/test/work-samples';
import Templates from './index';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));
// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const en = (key: string, values = {}) => w('en', `work_shelf.${key}`, values);
const show = (kept = shelf, locale: 'bn' | 'en' = 'en') =>
    renderKit(
        <Templates
            shelf={kept}
            url="/console/templates"
            favouritesUrl="/console/favourites"
        />,
        { locale },
    );

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Dr. Farhana Haque' } } });
    requestJson.mockResolvedValue({ ok: true, status: 200, data: {} });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the templates, %s',
    (_name, { locale, theme }) => {
        it('axe clean', async () => {
            applyTheme(theme);
            await expectNoAxeViolations(show(shelf, locale).container);
        });
    },
);

it('says how to make the first one', () => {
    show({ templates: [], favourites: [] });

    expect(screen.getByText(en('none'))).toBeInTheDocument();
    expect(screen.getByText(en('no_favourites'))).toBeInTheDocument();
});

it('asks before it deletes', async () => {
    show();
    await userEvent.click(
        screen.getByRole('button', {
            name: en('delete_one', { name: 'Fever' }),
        }),
    );
    const question = await screen.findByRole('alertdialog');
    expect(requestJson).not.toHaveBeenCalled();
    await userEvent.click(
        within(question).getByRole('button', { name: en('delete') }),
    );

    await waitFor(() => expect(reload).toHaveBeenCalled());
    expect(requestJson).toHaveBeenCalledWith('/console/templates/t1', {
        method: 'DELETE',
    });
});

it('gives another name', async () => {
    show();
    await userEvent.click(
        screen.getByRole('button', {
            name: en('rename_one', { name: 'Fever' }),
        }),
    );
    const field = screen.getByLabelText(new RegExp(en('name')));
    await userEvent.clear(field);
    await userEvent.type(field, 'Cough');
    await userEvent.click(screen.getByRole('button', { name: en('keep') }));

    await waitFor(() =>
        expect(requestJson).toHaveBeenCalledWith('/console/templates/t1', {
            method: 'PUT',
            body: { name: 'Cough' },
        }),
    );
});
