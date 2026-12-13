import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { FileText } from 'lucide-react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { Avatar } from './avatar';
import { DraftMark } from './draft-mark';
import { ListItem } from './list-item';
import { StatTile } from './stat-tile';
import { StatusBadge } from './status-badge';
import { DateText, MoneyText, NumberText } from './text';
import { Timeline, TimelineItem } from './timeline';

describe('MoneyText, NumberText, DateText', () => {
    it('format through the kit formatters with Latin digits and lakh grouping', () => {
        renderKit(
            <p>
                <MoneyText taka={1250000} /> <NumberText value={42} />{' '}
                <DateText value="2027-01-15T14:05:00Z" />{' '}
                <DateText value="2027-01-15T14:05:00Z" mode="time" />{' '}
                <DateText value="2027-01-15T14:05:00Z" mode="datetime" />
            </p>,
        );

        expect(screen.getByText('12,50,000৳')).toBeInTheDocument();
        expect(screen.getByText('42')).toBeInTheDocument();
        expect(screen.getByText('15/01/2027')).toHaveAttribute(
            'dateTime',
            '2027-01-15T14:05:00Z',
        );
        expect(screen.getByText('8:05 pm')).toBeInTheDocument();
        expect(screen.getByText('15/01/2027 8:05 pm')).toBeInTheDocument();
    });

    it('follow Bangla digits and international grouping when set', () => {
        renderKit(<MoneyText taka={1250000} />, {
            locale: 'bn',
            digits: 'bangla',
            grouping: 'international',
        });

        expect(screen.getByText('১,২৫০,০০০৳')).toBeInTheDocument();
    });

    it('refuse money that is not whole taka', () => {
        vi.spyOn(console, 'error').mockImplementation(() => undefined);

        expect(() => renderKit(<MoneyText taka={12.5} />)).toThrow(RangeError);
    });
});

describe('StatusBadge and DraftMark', () => {
    it('maps a status to a tone and translated words, always with words', async () => {
        const { container } = renderKit(
            <p>
                <StatusBadge status="completed" />{' '}
                <StatusBadge status="cancelled" />{' '}
                <StatusBadge status="weird_code" />
            </p>,
        );

        expect(
            screen.getByText('Completed').closest('[data-tone]'),
        ).toHaveAttribute('data-tone', 'success');
        expect(
            screen.getByText('Cancelled').closest('[data-tone]'),
        ).toHaveAttribute('data-tone', 'danger');
        expect(
            screen.getByText('weird_code').closest('[data-tone]'),
        ).toHaveAttribute('data-tone', 'neutral');
        await expectNoAxeViolations(container);
    });

    it('takes a caller map for module statuses', () => {
        renderKit(
            <StatusBadge
                status="on_the_way"
                map={{ on_the_way: { tone: 'info', label: 'On the way' } }}
            />,
        );

        expect(
            screen.getByText('On the way').closest('[data-tone]'),
        ).toHaveAttribute('data-tone', 'info');
    });

    it('draft mark in Bangla', () => {
        renderKit(<DraftMark />, { locale: 'bn' });

        expect(screen.getByText('খসড়া')).toBeInTheDocument();
    });
});

describe('Avatar', () => {
    it('shows initials, or a photo with words when it is not decorative', async () => {
        const { container } = renderKit(
            <div>
                <Avatar name="Sadia Islam" size="s" />
                <Avatar
                    name="Farid Ahmed"
                    src="/a.jpg"
                    size="l"
                    decorative={false}
                />
            </div>,
        );

        expect(screen.getByText('SI')).toHaveAttribute('aria-hidden', 'true');
        expect(
            screen.getByRole('img', { name: 'Photo of Farid Ahmed' }),
        ).toHaveAttribute('src', '/a.jpg');
        await expectNoAxeViolations(container);
    });
});

describe('ListItem', () => {
    it('navigation, value and two-line kinds; a button when it acts', async () => {
        const user = userEvent.setup();
        const onClick = vi.fn();
        const { container } = renderKit(
            <ul>
                <ListItem
                    title="Health records"
                    icon={FileText}
                    href="/records"
                />
                <ListItem title="Language" value="Bangla" onClick={onClick} />
                <ListItem
                    title="Dr. Sadia Islam"
                    subtitle="General physician"
                />
            </ul>,
        );

        expect(
            screen.getByRole('link', { name: /Health records/ }),
        ).toHaveAttribute('href', '/records');
        await user.click(screen.getByRole('button', { name: /Language/ }));
        expect(onClick).toHaveBeenCalledTimes(1);
        expect(screen.getByText('Bangla')).toBeInTheDocument();
        expect(screen.getByText('General physician')).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});

describe('Timeline and StatTile', () => {
    it('timeline items say their state in words, not colour only', async () => {
        const { container } = renderKit(
            <Timeline label="Progress">
                <TimelineItem
                    state="done"
                    title="Booked and paid"
                    meta="05/12/2026"
                />
                <TimelineItem state="current" title="Waiting for the doctor" />
                <TimelineItem state="upcoming" title="Prescription" />
            </Timeline>,
        );
        const items = screen.getAllByRole('listitem');

        expect(items).toHaveLength(3);
        expect(items[0]).toHaveTextContent('Done');
        expect(items[1]).toHaveAttribute('aria-current', 'step');
        expect(items[2]).toHaveTextContent('Next');
        await expectNoAxeViolations(container);
    });

    it('stat tile shows the trend with an icon and words', async () => {
        const { container } = renderKit(
            <div>
                <StatTile
                    label="Consults today"
                    value={128}
                    delta="+12% vs last week"
                    trend="up"
                />
                <StatTile
                    label="Refunds"
                    value={3}
                    delta="-1 vs last week"
                    trend="down"
                />
                <StatTile label="Doctors" value={9} trend="flat" />
            </div>,
        );

        expect(screen.getByText('128')).toBeInTheDocument();
        expect(screen.getByText('Up')).toHaveClass('sr-only');
        expect(screen.getByText('Down')).toBeInTheDocument();
        expect(screen.getByText('No change')).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });
});
