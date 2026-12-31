// The question of an emergency access (plan-WP-19 decision 22): what it says before anything opens, and that a short reason is not sent.
import { router } from '@inertiajs/react';
import { fireEvent, screen } from '@testing-library/react';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { EmergencyAskPage } from '@/types/work-pages';
import AskEmergencyAccess from './ask';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const page: EmergencyAskPage = {
    place: 'critical_alert',
    placeId: 'a1',
    minutes: 30,
    reasonMin: 20,
    reasonMax: 500,
    openUrl: '/console/emergency-access',
    stepUp: { url: '/console/step-up', method: 'pin', minutes: 10 },
    problem: null,
};
const why = 'The patient fainted, I need the allergies.';
const write = (text: string) => {
    fireEvent.change(screen.getByRole('textbox'), { target: { value: text } });
    fireEvent.click(
        screen.getByRole('button', { name: w('en', 'work_emergency.open') }),
    );
};

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: { name: 'Doctor' }, permissions: [] } });
});

it('says beforehand who is told, and sends no short reason', () => {
    renderKit(<AskEmergencyAccess {...page} />, { locale: 'en' });
    expect(
        screen.getByText(w('en', 'work_emergency.who_is_told')),
    ).toBeInTheDocument();

    write('too short');
    expect(
        screen.getByText(w('en', 'work_emergency.reason_short', { count: 20 })),
    ).toBeInTheDocument();
    expect(post).not.toHaveBeenCalled();
});

it('sends the reason with the place it is about', () => {
    renderKit(<AskEmergencyAccess {...page} />, { locale: 'en' });
    write(why);

    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0]?.[0]).toBe(page.openUrl);
    expect(post.mock.calls[0]?.[1]).toEqual({
        place: 'critical_alert',
        place_id: 'a1',
        reason: why,
    });
});

it.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'has no fault for a screen reader, %s',
    async (_name, { locale, theme }) => {
        applyTheme(theme);
        const { container } = renderKit(<AskEmergencyAccess {...page} />, {
            locale,
        });
        await expectNoAxeViolations(container);
    },
);
