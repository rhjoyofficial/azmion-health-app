// The code of an invitation (plan-WP-16 decision 6): six digits and the ticked terms, and no word about who invited.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { CallCodePage } from '@/types/calls-pages';
import CallCode from './code';

const page: CallCodePage = {
    terms: {
        version: 3,
        title: 'Joining a call',
        body: 'I keep what I hear to myself.\n\nI do not record it.',
        locale: 'en',
    },
    postUrl: '/app/calls/code',
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Uncle Kamal' } } });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the page of the code, %s',
    (_name, { locale, theme }) => {
        it('axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<CallCode {...page} />, { locale });
            await expectNoAxeViolations(container);
        });
    },
);

it('sends the code with the version and the language of the text that was ticked', async () => {
    const user = userEvent.setup();
    renderKit(<CallCode {...page} />, { locale: 'en' });
    expect(screen.getByText('I do not record it.')).toBeVisible();
    await user.type(screen.getByLabelText('Code from the SMS'), '482913');
    await user.click(screen.getByRole('checkbox'));
    await user.click(screen.getByRole('button', { name: 'Join the call' }));

    // oxlint-disable-next-line typescript/unbound-method
    expect(vi.mocked(router.post).mock.calls[0]?.slice(0, 2)).toEqual([
        '/app/calls/code',
        { code: '482913', version: 3, locale: 'en', agreed: true },
    ]);
});

it('sends nothing without the tick or with half a code, and says what is missing', async () => {
    const user = userEvent.setup();
    renderKit(<CallCode {...page} />, { locale: 'en' });
    await user.type(screen.getByLabelText('Code from the SMS'), '48');
    await user.click(screen.getByRole('button', { name: 'Join the call' }));

    expect(await screen.findByText('Type all six digits.')).toBeVisible();
    expect(screen.getByText('Accept the terms before you join.')).toBeVisible();
    // oxlint-disable-next-line typescript/unbound-method
    expect(router.post).not.toHaveBeenCalled();
});

it('shows the words of the server at their field', () => {
    setPageProps({
        auth: { user: { name: 'Uncle Kamal' } },
        errors: { code: 'This code does not fit or has run out.' },
    });
    renderKit(<CallCode {...page} />, { locale: 'en' });

    expect(
        screen.getByText('This code does not fit or has run out.'),
    ).toBeVisible();
});
