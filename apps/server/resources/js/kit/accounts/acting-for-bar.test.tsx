// The acting-for bar of the patient web (spec/06 section 0, PA-17, plan-WP-08 decision 2): it shows
// whenever the picked person is not the viewer's own, from the shared prop `pickedPerson`, with the
// way back to the own account. No picked person, no bar.
import { screen } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { PatientWebLayout } from '@/kit/layouts/work-area-layouts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ActingForPersonBar, PickedPersonBar } from './acting-for-bar';
import { looks, signedIn, useLooks, wear } from '@/kit/test/accounts';

useLooks();

beforeEach(() => {
    signedIn();
});

describe.each(looks)('ActingForPersonBar, %s, %s', (locale, theme) => {
    it('names the person, with no axe violation', async () => {
        wear(theme);

        const { container } = renderKit(
            <main>
                <ActingForPersonBar name="Nusrat Jahan" backHref="/app/me" />
            </main>,
            { locale },
        );

        expect(
            screen.getByText(
                locale === 'en'
                    ? 'Acting for Nusrat Jahan'
                    : 'Nusrat Jahan-এর পক্ষে কাজ করছেন',
            ),
        ).toBeVisible();
        expect(
            screen.getByRole('button', {
                name: locale === 'en' ? 'Back to me' : 'নিজের কাছে ফিরুন',
            }),
        ).toBeVisible();
        await expectNoAxeViolations(container);
    });
});

describe('ActingForPersonBar', () => {
    it('has no way back when the server sent none', () => {
        renderKit(<ActingForPersonBar name="Nusrat Jahan" />);

        expect(screen.getByText('Acting for Nusrat Jahan')).toBeVisible();
        expect(screen.queryByRole('button')).toBeNull();
    });
});

describe('PickedPersonBar', () => {
    it('shows nothing while the viewer looks at their own account', () => {
        signedIn({ pickedPerson: null });

        const { container } = renderKit(<PickedPersonBar />);

        expect(container).toBeEmptyDOMElement();
    });

    it('shows nothing when the server shares no picked person at all', () => {
        const { container } = renderKit(<PickedPersonBar />);

        expect(container).toBeEmptyDOMElement();
    });

    it('shows the bar for the picked person of the shared props', () => {
        signedIn({
            pickedPerson: { personId: 'p2', name: 'Farid Ahmed' },
        });
        renderKit(<PickedPersonBar />);

        expect(screen.getByText('Acting for Farid Ahmed')).toBeVisible();
    });
});

describe('the patient layout', () => {
    it('carries the bar under the top bar on every page while a person is picked', () => {
        signedIn({
            pickedPerson: { personId: 'p2', name: 'Farid Ahmed' },
        });
        renderKit(
            <PatientWebLayout
                title="Home"
                nav={[]}
                user={{ name: 'Rahima Begum', role: 'Patient' }}
            >
                <p>Body</p>
            </PatientWebLayout>,
        );

        const bar = screen.getByText('Acting for Farid Ahmed');

        expect(bar.closest('[data-slot="layout-banners"]')).not.toBeNull();
        expect(bar.closest('main')).toBeNull();
    });

    it('carries no bar while nobody is picked', () => {
        renderKit(
            <PatientWebLayout
                title="Home"
                nav={[]}
                user={{ name: 'Rahima Begum', role: 'Patient' }}
            >
                <p>Body</p>
            </PatientWebLayout>,
        );

        expect(screen.queryByText(/Acting for/)).toBeNull();
    });
});
