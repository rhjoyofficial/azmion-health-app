// DC-17: the page around the editor, in both languages, and what a stale save does to the form.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import {
    SCHEDULE_ACTIONS,
    fullPlan,
    weeklyPlan,
} from '@/kit/test/schedule-fixtures';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import Schedule from './index';

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps(
        {
            auth: {
                user: { id: 'u1', name: 'Morium Khatun' },
                permissions: [],
            },
            sidebar: 'expanded',
            sampleMode: false,
        },
        '/console/schedule',
    );
});

it.each([
    ['en', 'Weekly schedule', '2 consults stand outside the hours'],
    ['bn', 'সাপ্তাহিক সময়সূচি', '2টি পরামর্শ কাজের সময়ের বাইরে রয়েছে'],
] as const)('shows the whole schedule, %s', async (locale, title, kept) => {
    const { container } = renderKit(
        <Schedule
            consentDueUrl="/console/consent"
            plan={fullPlan()}
            actions={SCHEDULE_ACTIONS}
        />,
        { locale },
    );

    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(title);
    expect(screen.getByText(kept)).toBeInTheDocument();
    expect(container.textContent).not.toMatch(/schedule\.[a-z]/);
    expect(
        screen
            .getAllByRole('link')
            .some((link) => link.getAttribute('href') === '/console/consent'),
    ).toBe(true);
    await expectNoAxeViolations(container);
});

describe('the save through Inertia', () => {
    it('starts again from the fresh page after a stale save, and keeps the form after a refusal', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Response(
                        JSON.stringify({
                            timesAdded: 1,
                            timesRemoved: 0,
                            keptConsults: [],
                        }),
                    ),
            ),
        );
        const user = userEvent.setup();
        renderKit(
            <Schedule
                consentDueUrl={null}
                plan={weeklyPlan()}
                actions={SCHEDULE_ACTIONS}
            />,
        );
        await user.click(
            screen.getByRole('button', { name: /^Change: 10:00 am/ }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Remove this time' }),
        );
        await user.click(
            screen.getByRole('button', { name: 'Check and save' }),
        );
        await user.click(
            within(await screen.findByRole('alertdialog')).getByRole('button', {
                name: 'Save schedule',
            }),
        );
        vi.unstubAllGlobals();

        // oxlint-disable-next-line typescript/unbound-method
        const [url, options] = vi.mocked(router.visit).mock.calls[0]!;
        expect(url).toBe('/console/schedule');
        expect(options).toMatchObject({ method: 'put', data: { version: 4 } });
        const keeps = options!.preserveState as (page: unknown) => boolean;
        expect(keeps({ props: { errors: { stale_write: 'x' } } })).toBe(false);
        expect(keeps({ props: { errors: { blocks: 'x' } } })).toBe(true);
    });
});
