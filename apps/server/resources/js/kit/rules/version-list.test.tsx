// VersionList (plan-WP-09 decision 12, AD-25): status, version, author, publisher and the
// "Sample rules" badge; each row opens its version. Both languages, Light and Night, axe clean.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { BASE, versionRows } from './test-fixtures';
import { VersionList } from './version-list';

const words = {
    en: ['Draft', 'In review', 'Active', 'Retired', 'Sample rules'],
    bn: ['খসড়া', 'পর্যালোচনায়', 'চালু', 'পুরোনো', 'নমুনা নিয়ম'],
} as const;

beforeEach(() => {
    setAdminPage(BASE);
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'version list, %s',
    (_name, look) => {
        it('shows every status word and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <VersionList data={pageOf(versionRows)} />,
                { locale: look.locale },
            );

            for (const word of words[look.locale]) {
                expect(screen.getAllByText(word).length).toBeGreaterThan(0);
            }
            await expectNoAxeViolations(container);
        });
    },
);

describe('version list', () => {
    it('links each version to its page and names its people', () => {
        renderKit(<VersionList data={pageOf(versionRows)} />);

        expect(screen.getByRole('link', { name: /Version 3/ })).toHaveAttribute(
            'href',
            `${BASE}/set-3`,
        );
        expect(screen.getByText('Winter signs')).toBeInTheDocument();
        expect(screen.getAllByText('Shahana Begum')).toHaveLength(2);
        expect(screen.getByText('01/12/2026')).toBeInTheDocument();
    });

    it('marks only sample versions', () => {
        renderKit(<VersionList data={pageOf(versionRows)} />);

        expect(screen.getAllByText('Sample rules')).toHaveLength(2);
    });

    it('empty list says how to start', () => {
        renderKit(<VersionList data={pageOf([])} />);

        expect(screen.getByText('No rule versions')).toBeInTheDocument();
    });
});
