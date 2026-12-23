// The gallery section of the schedule parts renders, with no axe violation.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import ScheduleSection from './schedule';

it('shows every part', async () => {
    const { container } = renderKit(<ScheduleSection />);

    expect(screen.getByRole('list', { name: 'WeekGrid' })).toBeInTheDocument();
    expect(screen.getByText('Times taken away: 6')).toBeInTheDocument();
    expect(
        screen.getByRole('button', { name: 'Check and save' }),
    ).toBeVisible();
    await expectNoAxeViolations(container);
});
