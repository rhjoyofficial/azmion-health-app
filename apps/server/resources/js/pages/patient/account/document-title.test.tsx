// The title of the tab stays in the browser history of a phone that a family shares (review of
// group E1, LOW 6): it says what kind of page this is and names nobody. The page's own heading
// keeps the name.
import type { ReactNode } from 'react';
import { screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { memberProps, nusrat } from '@/kit/test/account-pages';
import { renderKit } from '@/kit/test/render';
import ConsentRenewPerson from './consent-renew-person';
import FamilyMember from './family-member';

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: ({ title }: { title?: string; children?: ReactNode }) => (
        <output data-testid="document-title">{title}</output>
    ),
    usePage: () => ({ url: '/app/people/p2', props: { errors: {} } }),
    router: { on: () => () => undefined },
}));

const title = () => screen.getByTestId('document-title').textContent;

describe('the document title names nobody', () => {
    it('on the page of a member', () => {
        renderKit(<FamilyMember {...memberProps} />);

        expect(title()).toBe('Family member');
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Nusrat Jahan',
        );
    });

    it('on the consent page of a dependant', () => {
        renderKit(
            <ConsentRenewPerson
                person={nusrat}
                documents={[]}
                own={false}
                aiListeningOff={false}
                problem={null}
                actions={{
                    submit: '/app/people/p2/consents/renew',
                    back: '/app/family',
                }}
            />,
        );

        expect(title()).toBe('Read and agree');
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'Consent needed for Nusrat Jahan',
        );
    });
});
