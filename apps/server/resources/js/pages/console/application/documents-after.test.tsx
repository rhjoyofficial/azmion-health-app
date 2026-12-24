// DC-03 after a decision (browser walk N15): a document nobody looked at does not wait any more.
import { screen } from '@testing-library/react';
import { beforeEach, expect, it } from 'vite-plus/test';
import { degreePdf, statusProps } from '@/kit/test/doctor-own-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import ApplicationStatus from './status';

beforeEach(() => setPageProps({}));

const credentials = [{ ...degreePdf, status: 'pending' as const }];

it.each([
    ['rejected', 'en'],
    ['rejected', 'bn'],
    ['left', 'en'],
] as const)('%s, %s', (status, locale) => {
    renderKit(
        <ApplicationStatus
            {...statusProps}
            status={status}
            credentials={credentials}
        />,
        { locale },
    );

    expect(
        screen.queryByText(w(locale, 'doctors.document.status.pending')),
    ).toBeNull();
    expect(
        screen.getByText(w(locale, 'doctors.document.status.not_checked')),
    ).toBeInTheDocument();
});

it('waits while the application waits', () => {
    renderKit(<ApplicationStatus {...statusProps} credentials={credentials} />);

    expect(
        screen.getByText(w('en', 'doctors.document.status.pending')),
    ).toBeInTheDocument();
});
