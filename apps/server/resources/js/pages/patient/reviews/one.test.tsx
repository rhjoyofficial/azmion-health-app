// The review of one consult (plan-WP-15 decisions 35 and 39): stars are needed and words are not, few stars offer a complaint, and what is
// given is sent once.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { REVIEW_URL, givenReview, ownReviewPage } from '@/kit/reviews/samples';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import OwnReview from './one';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const button = (name: string) => screen.getByRole('button', { name });

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({ auth: { user: null } }, REVIEW_URL);
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'a review, %s',
    (_name, look) => {
        it.each([
            ['to give', ownReviewPage()],
            ['given', givenReview({ stars: 1, offersComplaint: true })],
            [
                'too late',
                ownReviewPage({
                    canGive: false,
                    until: null,
                    why: 'review_too_late',
                }),
            ],
        ])(
            'has no axe violation, %s',
            async (_what, page) => {
                applyTheme(look.theme);
                const { container } = renderKit(<OwnReview {...page} />, {
                    locale: look.locale,
                });

                await expectNoAxeViolations(container);
            },
            30_000,
        );
    },
);

it('needs stars, not words, and sends both once', async () => {
    const user = userEvent.setup();
    renderKit(<OwnReview {...ownReviewPage()} />);
    await user.click(button('Send the review'));
    expect(post).not.toHaveBeenCalled();
    expect(screen.getByText(/^This field is needed/)).toBeInTheDocument();

    await user.click(screen.getByRole('radio', { name: '5 stars, very good' }));
    expect(screen.queryByText('Do you want to complain?')).toBeNull();
    await user.click(button('Send the review'));
    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
        REVIEW_URL,
        { stars: '5', words: null },
    ]);
});

it.each(['1 star, very bad', '2 stars, bad'])(
    'offers a complaint beside the review, %s',
    async (stars) => {
        const user = userEvent.setup();
        renderKit(<OwnReview {...ownReviewPage()} />);
        await user.click(screen.getByRole('radio', { name: stars }));

        expect(
            screen.getByRole('link', { name: 'Write a complaint' }),
        ).toHaveAttribute('href', '/app/complaints');
        expect(button('Send the review')).toBeEnabled();
    },
);

it('says why only the stars count', () => {
    renderKit(
        <OwnReview
            {...givenReview({ state: 'stars_only', reason: 'health_detail' })}
        />,
    );

    expect(
        screen.getByText(
            'Your words are not shown. The reason: It tells something about health',
        ),
    ).toBeInTheDocument();
});

it('asks before it takes one back, and then does it', async () => {
    const user = userEvent.setup();
    renderKit(<OwnReview {...givenReview()} />);
    await user.click(button('Take the review back'));
    expect(visit).not.toHaveBeenCalled();
    await user.click(
        within(screen.getByRole('alertdialog')).getByRole('button', {
            name: 'Yes, take it back',
        }),
    );

    expect(visit).toHaveBeenCalledTimes(1);
    expect(visit.mock.calls[0]?.[0]).toBe(REVIEW_URL);
    expect(visit.mock.calls[0]?.[1]).toMatchObject({ method: 'delete' });
});

it('gives nobody else a way to take it back', () => {
    renderKit(<OwnReview {...givenReview({ isOwn: false, words: null })} />);

    expect(screen.getByText('This consult has a review')).toBeInTheDocument();
    expect(
        screen.queryByRole('button', { name: 'Take the review back' }),
    ).toBeNull();
});
