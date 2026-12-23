// Whose consent is on the page (`own`, plan-WP-08 decisions 17 and 50). The optional text alone
// comes on two addresses: the viewer gives their OWN optional consent back, or a manager answers
// for a dependant (their optional page, or their renew page when only that text is due). The page
// used to be told neither, so a dependant's page had no "Acting for" bar and its tick said only
// "I agree". Now the server says it: the bar and the tick name the person the consent is for.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { nusrat, rahima } from '@/kit/test/account-pages';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ConsentRenewPersonPageProps } from '@/types/accounts-pages';
import ConsentRenewPerson from './consent-renew-person';

const mine: ConsentRenewPersonPageProps = {
    person: rahima,
    own: true,
    documents: [
        {
            key: 'signup_optional',
            version: 2,
            locale: 'en',
            required: false,
            title: 'Offers and updates',
            body: ['We may send offers.'],
            isDraft: false,
            changes: [],
        },
    ],
    aiListeningOff: false,
    problem: null,
    actions: {
        submit: '/app/people/p1/consents/optional',
        back: '/app/people/p1/consents',
    },
};
const theirs: ConsentRenewPersonPageProps = {
    ...mine,
    person: nusrat,
    own: false,
    actions: {
        submit: '/app/people/p2/consents/optional',
        back: '/app/people/p2/consents',
    },
};
const bar = () =>
    document.querySelector('[data-acting-for="person"]')?.textContent ?? null;

useLooks();

beforeEach(() => {
    signedIn({}, '/app/people/p1/consents/optional');
});

describe.each(looks)('the optional consent alone, %s, %s', (locale, theme) => {
    it.each([
        ['the own', mine],
        ['of a dependant', theirs],
    ] as const)('%s: one h1, no axe violation', async (_, props) => {
        wear(theme);

        const { container } = renderKit(<ConsentRenewPerson {...props} />, {
            locale,
        });

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
        await expectNoAxeViolations(container);
    });
});

describe('the optional consent alone', () => {
    it.each([
        [
            'en',
            'This is about you. You can agree or leave it. Your care stays the same.',
            'I agree (optional)',
        ],
        [
            'bn',
            'এটি আপনার নিজের বিষয়ে। সম্মতি দেওয়া বা না দেওয়া আপনার ইচ্ছা। আপনার সেবা আগের মতোই থাকবে।',
            'আমি সম্মত (ঐচ্ছিক)',
        ],
    ] as const)(
        'the own, %s: speaks to the viewer, and nobody is acted for',
        (locale, sentence, tick) => {
            renderKit(<ConsentRenewPerson {...mine} />, { locale });

            expect(screen.getByText(sentence)).toBeVisible();
            expect(screen.getByRole('checkbox', { name: tick })).toBeVisible();
            expect(bar()).toBeNull();
        },
    );

    it.each([
        [
            'en',
            'This is about Nusrat Jahan. You can agree or leave it. Care stays the same.',
            'I agree for Nusrat Jahan (optional)',
        ],
        [
            'bn',
            'এটি Nusrat Jahan-এর বিষয়ে। সম্মতি দেওয়া বা না দেওয়া আপনার ইচ্ছা। সেবা আগের মতোই থাকবে।',
            'আমি Nusrat Jahan-এর হয়ে সম্মত (ঐচ্ছিক)',
        ],
    ] as const)(
        'of a dependant, %s: the bar, the sentence and the tick name them',
        (locale, sentence, tick) => {
            renderKit(<ConsentRenewPerson {...theirs} />, { locale });

            expect(bar()).toContain('Nusrat Jahan');
            expect(screen.getByText(sentence)).toBeVisible();
            expect(screen.getByRole('checkbox', { name: tick })).toBeVisible();
        },
    );

    it('nothing waits for it, for a dependant either', () => {
        renderKit(<ConsentRenewPerson {...theirs} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Offers and making the service better (optional)',
        );
        expect(screen.queryByText(/Consent needed/)).toBeNull();
        expect(screen.queryByText(/cannot book/)).toBeNull();
    });
});
