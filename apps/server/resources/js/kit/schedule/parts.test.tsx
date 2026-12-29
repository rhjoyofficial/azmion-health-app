// The small parts of the schedule: WeekGrid with TimeBlock, SlotPreview with KeptConsults, ExceptionList.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { KEPT, planException } from '@/kit/schedule/test-fixtures';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ExceptionList } from './exception-list';
import { SlotPreview } from './slot-preview';
import { TimeBlock } from './time-block';
import { WeekGrid } from './week-grid';

describe('WeekGrid and TimeBlock', () => {
    it('shows each day with its blocks, or the words of an empty day', async () => {
        const open = vi.fn();
        const { container } = renderKit(
            <WeekGrid
                label="Working hours"
                empty="No hours"
                days={[
                    {
                        key: 'a',
                        name: 'Sunday',
                        note: '17/01/2027',
                        blocks: [
                            {
                                key: '1',
                                content: (
                                    <TimeBlock
                                        times="9:00 am to 11:00 am"
                                        details="Video"
                                        openLabel="Change"
                                        onOpen={open}
                                    />
                                ),
                            },
                            {
                                key: '2',
                                content: (
                                    <TimeBlock times="5:00 pm to 8:00 pm" />
                                ),
                            },
                        ],
                    },
                    { key: 'b', name: 'Monday', blocks: [] },
                ]}
            />,
        );
        const [sunday, monday] = within(
            screen.getByRole('list', { name: 'Working hours' }),
        ).getAllByRole('listitem');

        expect(
            within(sunday!).getByRole('heading', { level: 3 }),
        ).toHaveTextContent('Sunday17/01/2027');
        expect(within(sunday!).getAllByRole('button')).toHaveLength(1);
        expect(within(monday!).getByText('No hours')).toBeInTheDocument();
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Change: 9:00 am to 11:00 am Video',
            }),
        );
        expect(open).toHaveBeenCalledOnce();
        await expectNoAxeViolations(container);
    });
});

describe('SlotPreview', () => {
    it('says what comes, what goes and which consults stay outside', async () => {
        const { container } = renderKit(
            <SlotPreview
                answer={{ timesAdded: 12, timesRemoved: 3, keptConsults: KEPT }}
            />,
        );

        expect(screen.getByText('New times: 12')).toBeInTheDocument();
        expect(screen.getByText('Times taken away: 3')).toBeInTheDocument();
        expect(
            screen.getByText('2 consults will stand outside the new hours'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('17/01/2027, 9:00 am to 9:15 am, booked'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('17/01/2027, 9:15 am to 9:30 am, being booked'),
        ).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('says when nothing changes', () => {
        renderKit(
            <SlotPreview
                answer={{ timesAdded: 0, timesRemoved: 0, keptConsults: [] }}
            />,
        );
        expect(
            screen.getByText('The times patients can book stay the same.'),
        ).toBeInTheDocument();
    });

    it('shows ten consults first and all on demand', async () => {
        const many = Array.from({ length: 12 }, (_, index) => ({
            startsAt: `2027-01-17T${String(index).padStart(2, '0')}:00:00Z`,
            endsAt: `2027-01-17T${String(index).padStart(2, '0')}:15:00Z`,
            status: 'booked' as const,
            cannotCome: false,
        }));
        renderKit(
            <SlotPreview
                answer={{ timesAdded: 0, timesRemoved: 1, keptConsults: many }}
            />,
        );

        expect(screen.getAllByText(/, booked$/)).toHaveLength(10);
        await userEvent.click(
            screen.getByRole('button', { name: 'Show all 12' }),
        );
        expect(screen.getAllByText(/, booked$/)).toHaveLength(12);
    });
});

describe('ExceptionList', () => {
    it('gives a button only to what the reader may remove', async () => {
        const remove = vi.fn();
        const mine = planException();
        const { container } = renderKit(
            <ExceptionList
                exceptions={[
                    mine,
                    planException({
                        id: 'e2',
                        kind: 'blocked',
                        note: null,
                        removeUrl: null,
                    }),
                ]}
                onRemove={remove}
            />,
        );

        expect(screen.getByText('Family visit')).toBeInTheDocument();
        expect(screen.getByText('Blocked time')).toBeInTheDocument();
        await userEvent.click(
            screen.getByRole('button', {
                name: 'Remove Days off: 20/01/2027 to 21/01/2027, all day',
            }),
        );
        expect(screen.getAllByRole('button')).toHaveLength(1);
        expect(remove).toHaveBeenCalledWith(mine);
        await expectNoAxeViolations(container);
    });

    it('has words for an empty list', () => {
        renderKit(<ExceptionList exceptions={[]} onRemove={vi.fn()} />);
        expect(screen.getByText('Nothing added')).toBeInTheDocument();
    });
});
