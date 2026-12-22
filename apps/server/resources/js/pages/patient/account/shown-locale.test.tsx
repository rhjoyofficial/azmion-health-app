// A consent is given on the words that were on the screen (review of group C, H1): the two pages
// that ask for the sign-up texts again send `shownLocale`, the language of the texts the server
// sent. Never the language toggle: a text may come in Bangla while the page speaks English.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { signedIn } from '@/kit/test/accounts';
import { nusrat } from '@/kit/test/account-pages';
import { renderKit } from '@/kit/test/render';
import RenewConsent from '@/pages/patient/auth/renew-consent';
import type { RenewConsentPageProps } from '@/types/auth-pages';
import ConsentRenewPerson from './consent-renew-person';

type Documents = RenewConsentPageProps['documents'];
type Language = 'bn' | 'en';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const documents = (required?: Language, optional = required): Documents => [
    {
        key: 'signup_required',
        version: 4,
        locale: required,
        required: true,
        title: 'শর্ত ও গোপনীয়তা',
        body: ['আমরা আপনার রেকর্ড নিরাপদে রাখি।'],
        isDraft: false,
        changes: [],
    },
    {
        key: 'signup_optional',
        version: 2,
        locale: optional,
        required: false,
        title: 'অফার ও খবর',
        body: ['আমরা অফার পাঠাতে পারি।'],
        isDraft: false,
        changes: [],
    },
];

const pages = [
    [
        'the own renew page',
        (texts: Documents) => (
            <RenewConsent
                documents={texts}
                dataRightsUrl="/app/data-rights"
                problem={null}
                actions={{ submit: '/app/consent/renew' }}
            />
        ),
        'Continue',
    ],
    [
        'the renew page of a dependant',
        (texts: Documents) => (
            <ConsentRenewPerson
                person={nusrat}
                documents={texts}
                aiListeningOff={false}
                problem={null}
                actions={{
                    submit: '/app/people/p2/consents/renew',
                    back: '/app/family',
                }}
            />
        ),
        'Save consent',
    ],
] as const;

beforeEach(() => {
    vi.clearAllMocks();
    signedIn();
});

describe.each(pages)('%s', (_, page, button) => {
    /** The page speaks English; what goes out after the required tick. */
    async function sent(texts: Documents) {
        const user = userEvent.setup();
        renderKit(page(texts), { locale: 'en' });

        await user.click(screen.getByRole('checkbox', { name: /required/ }));
        await user.click(screen.getByRole('button', { name: button }));
        expect(post).toHaveBeenCalledTimes(1);

        return post.mock.calls[0]?.[1];
    }

    it('sends the language of the texts, not of the page', async () => {
        expect(await sent(documents('bn'))).toEqual({
            ticks: { signup_required: true, signup_optional: false },
            versions: { signup_required: 4, signup_optional: 2 },
            shownLocale: 'bn',
        });
    });

    it('sends English for English texts', async () => {
        expect(await sent(documents('en'))).toMatchObject({
            shownLocale: 'en',
        });
    });

    // One field cannot say two languages, and a guess would put a false word in a consent row.
    it.each([
        ['the server names no language', documents()],
        ['the texts are in two languages', documents('bn', 'en')],
    ])('says nothing when %s', async (_case, texts) => {
        expect(await sent(texts)).not.toHaveProperty('shownLocale');
    });
});
