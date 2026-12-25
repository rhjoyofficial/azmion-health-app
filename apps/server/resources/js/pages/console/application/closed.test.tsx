// The page a form of an old tab ends on when the application was already sent (browser walk L1).
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { statusProps } from '@/kit/test/doctor-own-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import ApplicationStatus from './status';

it.each(['en', 'bn'] as const)(
    'says above everything that nothing was saved, %s',
    async (locale) => {
        const words = w(locale, 'doctors.problem.application_not_open');
        setPageProps({ errors: { form: words } });
        const { container } = renderKit(
            <ApplicationStatus {...statusProps} />,
            {
                locale,
            },
        );

        expect(screen.getByRole('alert')).toHaveTextContent(words);
        await expectNoAxeViolations(container);
    },
);

it('says nothing of it on a plain visit', () => {
    setPageProps({});
    renderKit(<ApplicationStatus {...statusProps} />);

    expect(screen.queryByRole('alert')).toBeNull();
});
