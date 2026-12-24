// One is one (browser walk L6): "1 consult", "1 page", and Bangla as it was.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { OwnCredentials } from '@/kit/doctors/own-credentials';
import { degreePdf } from '@/kit/test/doctor-own-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { ScheduleEditor } from './schedule-editor';
import { SlotPreview } from './slot-preview';
import { KEPT, SCHEDULE_ACTIONS, planBlock, weeklyPlan } from './test-fixtures';

const oneHour = weeklyPlan({
    blocks: [planBlock({ start: '09:00', end: '10:00', slotMinutes: 60 })],
    keptConsults: KEPT.slice(0, 1),
});

it.each([
    ['en', '1 consult of 60 minutes', '1 consult stands outside the hours'],
    ['bn', '1টি পরামর্শ, প্রতিটি 60 মিনিট', '1টি পরামর্শ কাজের সময়ের বাইরে রয়েছে'],
] as const)('one consult in the plan, %s', (locale, block, kept) => {
    const { container } = renderKit(
        <ScheduleEditor plan={oneHour} actions={SCHEDULE_ACTIONS} />,
        { locale },
    );

    expect(container).toHaveTextContent(block);
    expect(screen.getByText(kept)).toBeInTheDocument();
});

it.each([
    [1, '1 consult will stand outside the new hours'],
    [2, '2 consults will stand outside the new hours'],
])('%s in the preview', (many, words) => {
    renderKit(
        <SlotPreview
            answer={{
                timesAdded: 0,
                timesRemoved: 1,
                keptConsults: KEPT.slice(0, many),
            }}
        />,
    );

    expect(screen.getByText(words)).toBeInTheDocument();
});

it.each([
    [1, /\b1 page\b/],
    [2, /\b2 pages\b/],
])('%s of a document', (pageCount, words) => {
    const { container } = renderKit(
        <OwnCredentials
            credentials={[
                {
                    ...degreePdf,
                    files: [{ ...degreePdf.files[0], pageCount }],
                },
            ]}
        />,
    );

    expect(container.textContent).toMatch(words);
});

it('one day in the list of renewals', () => {
    expect(w('en', 'doctors_admin.times_lost.soon.one', { count: 1 })).toMatch(
        /in 1 day$/,
    );
    expect(
        w('en', 'doctors_admin.times_lost.soon.other', { count: 2 }),
    ).toMatch(/in 2 days$/);
});
