// The pages of reviews as the server gives them, for the tests and pictures of this folder.
import type { Paginated } from '@/kit/data/list-query';
import type { ReviewRow, ReviewsPage } from '@/types/review-pages';

export function pageOf<T>(data: T[]): Paginated<T> {
    return {
        data,
        meta: { page: 1, limit: 20, total: data.length, last_page: 1 },
        links: { first: null, last: null, prev: null, next: null },
    };
}

export function reviewRow(values: Partial<ReviewRow> = {}): ReviewRow {
    return {
        id: 'r-1',
        stars: 2,
        words: 'ডাক্তার সময় দেননি। Napa 500 দিলেন, 01711000000 এ ফোন করতে বললেন।',
        marks: ['medicine', 'number'],
        doctor: 'Dr. Rahima Khatun',
        reason: null,
        givenAt: '2027-01-15T06:00:00Z',
        isLate: false,
        decidedAt: null,
        decidedBy: null,
        ...values,
    };
}

export function reviewsPage(values: Partial<ReviewsPage> = {}): ReviewsPage {
    return {
        list: pageOf([reviewRow()]),
        reasons: {
            words: ['health_detail', 'insult', 'names_somebody'],
            whole: ['not_about_visit', 'advertising', 'not_genuine'],
        },
        numbers: null,
        listUrl: '/admin/reviews',
        ...values,
    };
}

export const reviewNumbers: ReviewsPage['numbers'] = {
    days: 90,
    byStars: [1, 2, 3, 4, 5].map((stars) => ({
        stars,
        waiting: 6 - stars,
        oldest: stars === 1 ? 12 : null,
        published: 2,
        stars_only: 1,
        refused: 0,
        taken_down: 0,
    })),
    byStaff: [
        {
            name: 'Nadia Office',
            published: 10,
            stars_only: 5,
            refused: 0,
            taken_down: 0,
        },
    ],
};
