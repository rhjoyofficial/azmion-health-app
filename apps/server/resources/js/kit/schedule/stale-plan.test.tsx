// A weekly plan that was changed elsewhere (browser walk L2): the page has started again with the new plan, so it must not say
// "Everything is saved." next to a change that is gone.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import { ScheduleEditor } from './schedule-editor';
import { SCHEDULE_ACTIONS, weeklyPlan } from './test-fixtures';

const editor = (isStaff = false) => (
    <ScheduleEditor
        plan={weeklyPlan()}
        actions={SCHEDULE_ACTIONS}
        isStaff={isStaff}
    />
);

beforeEach(() => setPageProps({}));

describe.each(['en', 'bn'] as const)('after a stale save, %s', (locale) => {
    it.each([false, true])(
        'says that nothing was saved (staff: %s)',
        async (isStaff) => {
            setPageProps({ errors: { stale_write: 'x' } });
            const { container } = renderKit(editor(isStaff), { locale });

            const alert = screen.getByRole('alert');
            expect(alert).toHaveTextContent(w(locale, 'schedule.stale.title'));
            expect(alert).toHaveTextContent(w(locale, 'schedule.stale.body'));
            expect(container).not.toHaveTextContent(
                w(locale, 'schedule.save.nothing'),
            );
            expect(container).toHaveTextContent(
                w(locale, 'schedule.stale.status'),
            );
            await expectNoAxeViolations(container);
        },
    );
});

it('goes back to the usual words with the next change', async () => {
    setPageProps({ errors: { stale_write: 'x' } });
    const user = userEvent.setup();
    const { container } = renderKit(editor());
    await user.click(screen.getByRole('button', { name: /^Change: 10:00 am/ }));
    await user.click(screen.getByRole('button', { name: 'Remove this time' }));

    expect(container).toHaveTextContent(w('en', 'schedule.save.not_saved'));
});

it('says "Everything is saved." on a plain visit', () => {
    const { container } = renderKit(editor());

    expect(screen.queryByRole('alert')).toBeNull();
    expect(container).toHaveTextContent(w('en', 'schedule.save.nothing'));
});
