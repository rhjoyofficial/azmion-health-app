// The props contracts of reviews (plan-WP-15, 15c), read by the tests of the controllers through SupportPagesContract. A time is ISO 8601 in UTC.
import type { Paginated } from '@/kit/data/list-query';

/** Why a review cannot be given now. */
export type ReviewHindrance =
    | 'review_too_soon'
    | 'review_not_held'
    | 'review_too_late'
    | 'review_own';

/** A fault of the words: the stars count. */
export type WordsReason = 'health_detail' | 'insult' | 'names_somebody';

/** A fault of the whole. */
export type WholeReason = 'not_about_visit' | 'advertising' | 'not_genuine';

export type OwnReviewState =
    | 'waiting'
    | 'published'
    | 'stars_only'
    | 'not_shown'
    | 'taken_back';

export type OwnReview = {
    state: OwnReviewState;
    stars: number;
    /** False: another manager of the same person gave it. Then there are no words here. */
    isOwn: boolean;
    words: string | null;
    reason: WordsReason | WholeReason | null;
    givenAt: string;
    /** With one or two stars: a complaint gets an answer, a review does not. */
    offersComplaint: boolean;
};

/** component `patient/reviews/one`. POST { stars, words } and DELETE at `reviewUrl`. */
export type OwnReviewPage = {
    consult: {
        consultId: string;
        doctor: string | null;
        heldAt: string | null;
        canGive: boolean;
        why: ReviewHindrance | null;
        until: string | null;
        review: OwnReview | null;
    };
    mostLetters: number;
    reviewUrl: string;
    complaintUrl: string;
};

export type ReviewState =
    | 'waiting'
    | 'published'
    | 'stars_only'
    | 'refused'
    | 'taken_down';

/** No name of a patient: nobody needs it to read the words. */
export type ReviewRow = {
    id: string;
    /** Null: the doctor's own words, which are never public. */
    stars: number | null;
    words: string | null;
    /** What to look at twice, only while it waits. */
    marks: ('danger' | 'medicine' | 'number')[];
    doctor: string | null;
    reason: WordsReason | WholeReason | null;
    givenAt: string;
    isLate: boolean;
    decidedAt: string | null;
    decidedBy: string | null;
};

export type ReviewsDecided = {
    published: number;
    stars_only: number;
    refused: number;
    taken_down: number;
};

/** component `admin/reviews/list`. POST `{listUrl}/{id}/publish`, `/publish-stars`, `/refuse`, `/take-down`, the last three with { reason }. */
export type ReviewsPage = {
    list: Paginated<ReviewRow>;
    reasons: { words: WordsReason[]; whole: WholeReason[] };
    /** Admins only. */
    numbers: {
        days: number;
        byStars: (ReviewsDecided & {
            stars: number;
            waiting: number;
            /** Whole days that the oldest one waits. */
            oldest: number | null;
        })[];
        byStaff: (ReviewsDecided & { name: string | null })[];
    } | null;
    listUrl: string;
};

export type DoctorNoteRow = {
    id: string;
    words: string | null;
    doctor: string | null;
    givenAt: string;
};

/** component `admin/reviews/notes`. */
export type DoctorNotesPage = { list: Paginated<DoctorNoteRow> };

/** Every page of reviews by its component, for SupportPagesContract. */
export type ReviewPageComponents = {
    'patient/reviews/one': OwnReviewPage;
    'admin/reviews/list': ReviewsPage;
    'admin/reviews/notes': DoctorNotesPage;
};
