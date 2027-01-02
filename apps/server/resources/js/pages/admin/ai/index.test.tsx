// The page "AI" of the office (AD-31, plan-WP-20): states, switches, use and cost, and the test.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { AdminAiPage } from '@/types/ai-pages';
import AiOffice from './index';
import { aiOffice } from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const say = (key: string) => w('en', `admin_ai.${key}`);

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Nadia Office' } } });
});

const show = (change: Partial<AdminAiPage> = {}) =>
    renderKit(<AiOffice {...aiOffice} {...change} />);

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the AI page, %s',
    (_name, { locale, theme }) => {
        it('is axe clean', async () => {
            applyTheme(theme);
            const { container } = renderKit(<AiOffice {...aiOffice} />, {
                locale,
            });

            await expectNoAxeViolations(container);
        });
    },
);

describe('the AI page', () => {
    it('says that it answers, that it is the practice AI, and which limit is reached', () => {
        show();

        expect(screen.getByText(say('state.there'))).toBeVisible();
        expect(screen.getByText(say('state.practice'))).toBeVisible();
        expect(screen.getAllByText(say('state.reached'))).toHaveLength(1);
    });

    it('says that it is away, that it may not answer, and what rests', () => {
        show({
            state: {
                ...(aiOffice.state as NonNullable<AdminAiPage['state']>),
                isThere: false,
                mayAnswer: false,
                stopped: ['doctor.brief'],
            },
        });

        expect(screen.getByText(say('state.away'))).toBeVisible();
        expect(screen.getByText(say('state.not_allowed'))).toBeVisible();
        expect(
            screen.getByText(
                `Stopped for a moment after several faults: ${say('capability.doctor.brief')}`,
            ),
        ).toBeVisible();
    });

    it('leads to the page of a setting only where it may be changed', () => {
        show();

        expect(
            screen.getByRole('link', {
                name: 'Change: Brief before the consult',
            }),
        ).toHaveAttribute('href', '/admin/settings/doctor.brief');
        expect(
            screen.queryByRole('link', {
                name: 'Change: Summary of the recording',
            }),
        ).toBeNull();
    });

    it('shows finance the cost and nothing else', () => {
        show({ state: null, switches: null, testUrl: null });

        expect(screen.getByText(say('usage.title'))).toBeVisible();
        expect(screen.queryByText(say('state.title'))).toBeNull();
        expect(screen.queryByText(say('switches.title'))).toBeNull();
        expect(
            screen.queryByRole('button', { name: say('test.button') }),
        ).toBeNull();
    });

    it('sends one test', async () => {
        show();
        await userEvent.click(
            screen.getByRole('button', { name: say('test.button') }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/admin/ai/test');
    });

    it('says when a month is empty', () => {
        show({ usage: [] });

        expect(screen.getByText(say('usage.empty'))).toBeVisible();
    });
});
