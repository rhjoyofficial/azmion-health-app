// The page of a review as the server gives it, for tests and pictures.
import type { OwnReview, OwnReviewPage } from '@/types/review-pages';

export const REVIEW_URL = '/app/consults/c-1/review';

export function ownReviewPage(
    consult: Partial<OwnReviewPage['consult']> = {},
): OwnReviewPage {
    return {
        consult: {
            consultId: 'c-1',
            doctor: 'Dr. Rahima Khatun',
            heldAt: '2027-01-14T05:00:00Z',
            canGive: true,
            why: null,
            until: '2027-02-13T05:30:00Z',
            review: null,
            ...consult,
        },
        mostLetters: 1000,
        reviewUrl: REVIEW_URL,
        complaintUrl: '/app/complaints',
    };
}

export function givenReview(values: Partial<OwnReview> = {}): OwnReviewPage {
    return ownReviewPage({
        canGive: false,
        until: null,
        review: {
            state: 'waiting',
            stars: 4,
            isOwn: true,
            words: 'সময়মতো কল করেছেন।\nClear advice.',
            reason: null,
            givenAt: '2027-01-14T07:00:00Z',
            offersComplaint: false,
            ...values,
        },
    });
}
