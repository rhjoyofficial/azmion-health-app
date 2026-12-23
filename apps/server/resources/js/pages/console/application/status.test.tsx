// DC-03, the application while it waits or is decided (plan-WP-11 decisions 7, 11, 14).
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { degreePdf, statusProps } from '@/kit/test/doctor-own-fixtures';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { ApplicationStatusPageProps } from '@/types/doctors-pages';
import ApplicationStatus from './status';

beforeEach(() => setPageProps({}));

const statuses: ApplicationStatusPageProps['status'][] = [
    'applied',
    'under_review',
    'approved',
    'rejected',
    'suspended',
    'left',
];

describe.each(['en', 'bn'] as const)('the status page, %s', (locale) => {
    it.each(statuses)('%s has its own words', async (status) => {
        const { container } = renderKit(
            <ApplicationStatus {...statusProps} status={status} />,
            { locale },
        );

        expect(container.textContent).not.toMatch(/doctors\.[a-z]/);
        await expectNoAxeViolations(container);
    });
});

it('says nothing of a decision while it waits', () => {
    renderKit(<ApplicationStatus {...statusProps} />);

    expect(screen.getByText('Answer')).toBeVisible();
    expect(screen.queryByText('Approved')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Remove/ })).toBeNull();
});

it('gives the reason of a rejection and the time to apply again in Dhaka time', () => {
    renderKit(
        <ApplicationStatus
            {...statusProps}
            status="rejected"
            decidedAt="2027-01-16T06:00:00Z"
            rejectedReason="The certificate cannot be read."
            reapplyFrom="2027-02-15T20:00:00Z"
        />,
    );

    expect(screen.getByText(/The certificate cannot be read/)).toBeVisible();
    expect(
        screen.getByText('You can apply again from 16/02/2027 2:00 am.'),
    ).toBeVisible();
});

it('says that only reviewers can open a PDF once its time is over', () => {
    renderKit(
        <ApplicationStatus
            {...statusProps}
            credentials={[
                {
                    ...degreePdf,
                    files: [
                        { ...degreePdf.files[0], openUntil: null, link: null },
                    ],
                },
            ]}
        />,
    );

    expect(
        screen.getByText('Only our reviewers can open this file now.'),
    ).toBeVisible();
    expect(screen.queryByRole('link', { name: /degree\.pdf/ })).toBeNull();
});

it('opens the doctor pages after the approval only', () => {
    renderKit(
        <ApplicationStatus
            {...statusProps}
            status="approved"
            actions={{ feeOffers: null, start: '/console' }}
        />,
    );

    expect(
        screen.getByRole('link', { name: 'Go to my pages' }),
    ).toHaveAttribute('href', '/console');
});
