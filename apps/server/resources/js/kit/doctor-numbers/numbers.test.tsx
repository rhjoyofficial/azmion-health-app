// The numbers of a doctor: minutes in words, nothing instead of a nought that means nothing, and no stars from too few.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { WorkNumbers } from '@/types/work-pages';
import { DoctorNumbers } from './numbers';

const none = {
    consults: 0,
    waitSeconds: null,
    lengthSeconds: null,
    noShows: 0,
};
const numbers = (stars: WorkNumbers['stars']): WorkNumbers => ({
    spans: {
        today: none,
        week: none,
        month: {
            consults: 12,
            waitSeconds: 300,
            lengthSeconds: 610,
            noShows: 1,
        },
    },
    stars,
    countedAt: '2027-01-15T06:00:00Z',
    hiddenUnder: null,
});

describe('the numbers of a doctor', () => {
    it('says minutes, and says it when there is no consult', async () => {
        const { container } = renderKit(
            <DoctorNumbers numbers={numbers(null)} />,
        );

        expect(screen.getByText('10 min')).toBeInTheDocument();
        expect(screen.getAllByText('No consult yet')).toHaveLength(4);
        expect(screen.queryByText(/Stars/)).toBeNull();
        // Nothing is compared here, so nothing says that a number stayed the same.
        expect(screen.queryByText('No change')).toBeNull();
        await expectNoAxeViolations(container);
    });

    it('shows the average the public sees, and says when there is none yet', () => {
        const { rerender } = renderKit(
            <DoctorNumbers numbers={numbers({ average: null, fewest: 5 })} />,
        );
        expect(
            screen.getByText(
                'The average stands here once 5 ratings are counted.',
            ),
        ).toBeInTheDocument();
        rerender(
            <DoctorNumbers numbers={numbers({ average: 4.2, fewest: 5 })} />,
        );
        expect(screen.getByText('4.2 of 5')).toBeInTheDocument();
    });

    it('says of a small number that it is not shown, and why', () => {
        const few = numbers(null);
        few.hiddenUnder = 5;
        few.spans.week = { ...none, consults: null, noShows: null };
        renderKit(<DoctorNumbers numbers={few} />);

        // Consults, length, wait and patients who did not come.
        expect(screen.getAllByText('Not shown')).toHaveLength(4);
        expect(screen.getAllByText('No consult yet')).toHaveLength(2);
        expect(screen.getByText(/fewer than 5/)).toBeInTheDocument();
    });
});
