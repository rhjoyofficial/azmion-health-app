// The read-only lines of a person (plan-WP-08 decision 48): what the reader gets is listed, what the
// reader does not get is left out, and the fields the form beside it shows are not repeated.
import { renderHook, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe, expect, it } from 'vite-plus/test';
import { I18nProvider } from '@/kit/i18n/i18n';
import { messagesFor, renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { AreaChoices } from '@/types/accounts-pages';
import { PersonSummary, useAgeAndSex } from './person-summary';
import { looks, useLooks, wear } from '@/kit/test/accounts';

const areas: AreaChoices = {
    districts: [{ id: 'd1', name: 'Barguna' }],
    upazilas: [{ id: 'u2', districtId: 'd1', name: 'Barguna Sadar' }],
};

const rahima = {
    name: 'Rahima Begum',
    sex: 'female',
    birthDate: '1980-03-09',
    upazilaId: 'u2',
    preferredLanguage: 'bn',
    bloodGroup: null,
} as const;

useLooks();

describe.each(looks)('PersonSummary, %s, %s', (locale, theme) => {
    it('has no axe violation', async () => {
        wear(theme);

        const { container } = renderKit(
            <main>
                <PersonSummary person={rahima} areas={areas} />
            </main>,
            { locale },
        );

        await expectNoAxeViolations(container);
    });
});

describe('PersonSummary', () => {
    it('lists every value the reader gets', () => {
        renderKit(<PersonSummary person={rahima} areas={areas} />);

        expect(screen.getByText('Rahima Begum')).toBeVisible();
        expect(screen.getByText('09/03/1980')).toBeVisible();
        expect(screen.getByText('Female')).toBeVisible();
        expect(screen.getByText('Barguna Sadar, Barguna')).toBeVisible();
        expect(screen.getByText('বাংলা')).toBeVisible();
        expect(screen.getByText('Not known')).toBeVisible();
    });

    it('leaves out what the reader does not get', () => {
        renderKit(
            <PersonSummary
                person={{ name: 'Farid Ahmed', sex: 'male' }}
                areas={null}
            />,
        );

        expect(screen.getByText('Farid Ahmed')).toBeVisible();
        expect(screen.getByText('Male')).toBeVisible();
        expect(screen.queryByText('Date of birth')).toBeNull();
        expect(screen.queryByText('Upazila')).toBeNull();
        expect(screen.queryByText('Language')).toBeNull();
        expect(screen.queryByText('Blood group')).toBeNull();
    });

    it('does not repeat the fields of the form, and shows nothing when all are there', () => {
        const { container, rerender } = renderKit(
            <PersonSummary
                person={rahima}
                areas={areas}
                hide={['name', 'sex']}
            />,
        );

        expect(screen.queryByText('Rahima Begum')).toBeNull();
        expect(screen.getByText('09/03/1980')).toBeVisible();

        rerender(
            <PersonSummary
                person={rahima}
                areas={areas}
                hide={[
                    'name',
                    'birth_date',
                    'sex',
                    'upazila_id',
                    'preferred_language',
                    'blood_group',
                ]}
            />,
        );

        expect(container.querySelector('dl')).toBeNull();
    });
});

describe('useAgeAndSex', () => {
    it('writes the age and the sex in one line', () => {
        const wrapper = ({ children }: { children: ReactNode }) => (
            <I18nProvider
                locale="en"
                messages={messagesFor('en')}
                digits="latin"
                grouping="lakh"
            >
                {children}
            </I18nProvider>
        );
        const { result } = renderHook(() => useAgeAndSex(), { wrapper });

        expect(result.current(46, 'female')).toBe('46 years · Female');
        expect(result.current(7, 'unknown')).toBe('7 years · Not known');
    });
});
