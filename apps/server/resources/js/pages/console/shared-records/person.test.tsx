// One patient's shared papers (plan-WP-18 decision 42), in every state. A share that ends while the
// page is open: ends.browser.test.tsx.
import { screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { vaultPageStates } from '@/kit/test/vault-pages';
import SharedPerson from './person';

const { props } = vaultPageStates['console/shared-records/person'].full;
const url = '/console/shared-records/p1';

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    signedIn({}, url);
});

describe.each(looks)('papers of a patient, %s, %s', (locale, theme) => {
    it('has no axe violation', async () => {
        wear(theme);
        const { container } = renderKit(<SharedPerson {...props} />, {
            locale,
        });

        await expectNoAxeViolations(container);
    });
});

describe('papers of a patient', () => {
    it('names the patient, lists the papers and leads back', () => {
        renderKit(<SharedPerson {...props} />);

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'Papers of Rahima Begum',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Back to Shared with me' }),
        ).toHaveAttribute('href', '/console/shared-records');

        const [, ...rows] = within(
            screen.getByRole('table', { name: 'Papers' }),
        ).getAllByRole('row');

        expect(rows).toHaveLength(2);
        expect(
            within(rows[0]).getByRole('link', { name: 'Blood test' }),
        ).toHaveAttribute('href', `${url}/items/i1`);
        expect(rows[0]).toHaveTextContent('Report01/12/20263');
        expect(rows[1]).toHaveTextContent('Picture20/11/20261');
    });

    it('writes Bangla words and digits', () => {
        renderKit(<SharedPerson {...props} />, {
            locale: 'bn',
            digits: 'bangla',
        });

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'Rahima Begum-এর কাগজ',
            }),
        ).toBeInTheDocument();
        expect(screen.getByText('০১/১২/২০২৬')).toBeInTheDocument();
        expect(screen.getByText('রিপোর্ট')).toBeInTheDocument();
    });

    it('gives no hint of other papers, and nothing to search, share or download', () => {
        const { container } = renderKit(<SharedPerson {...props} />);
        const main = within(container.querySelector('main')!);

        expect(
            main.queryByText(/hidden|other papers|only|total/i),
        ).not.toBeInTheDocument();
        expect(main.queryByRole('searchbox')).not.toBeInTheDocument();
        expect(main.queryByRole('button')).not.toBeInTheDocument();
    });
});
