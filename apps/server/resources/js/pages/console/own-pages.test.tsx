// DC-26, the consent page and the own profile of a doctor after the approval (plan-WP-11 decisions
// 9, 16, 20, 46, 47).
import { router } from '@inertiajs/react';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    consentProps,
    credentialsProps,
    profileProps,
} from '@/kit/test/doctor-own-fixtures';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import DoctorConsent from './consent/doctor';
import Credentials from './credentials/index';
import EditProfile from './profile/edit';

const post = vi.fn();
const put = vi.fn();
const visit = vi.fn();

beforeEach(() => {
    vi.clearAllMocks();
    Object.assign(router, { post, put, visit });
    setPageProps({});
});

const pending = {
    bioBn: 'পুরোনো লেখা',
    bioEn: 'The waiting text.',
    photoUrl: '/console/files/credential/file-9?signature=cc',
    submittedAt: '2027-01-15T06:00:00Z',
};

describe.each(['en', 'bn'] as const)('the own pages, %s', (locale) => {
    it.each([
        ['documents', <Credentials key="1" {...credentialsProps} />],
        ['consent', <DoctorConsent key="2" {...consentProps} />],
        ['profile', <EditProfile key="3" {...profileProps} />],
        [
            'profile with a change that waits',
            <EditProfile
                key="4"
                {...profileProps}
                pending={pending}
                consentDueUrl="/console/consent/doctor"
            />,
        ],
    ])('%s: words and axe', async (_name, page) => {
        const { container } = renderKit(page, { locale });

        expect(container.textContent).not.toMatch(/doctors\.[a-z]/);
        await expectNoAxeViolations(container);
    });
});

describe('the documents', () => {
    it('warns before the end, shows a refusal, and renews the accepted one only', async () => {
        const user = userEvent.setup();
        renderKit(<Credentials {...credentialsProps} />);

        expect(
            screen.getByText('Ends on 20/02/2027. Send the renewal in time.'),
        ).toBeVisible();
        expect(screen.getByText('The scan cannot be read.')).toBeVisible();
        const renew = screen.getAllByRole('button', { name: /renewal of/ });
        expect(renew).toHaveLength(1);
        await user.click(renew[0]);
        const list = screen.getByRole('region', { name: 'Your documents' });
        const file = new File(['%PDF-1.7'], 'new.pdf', {
            type: 'application/pdf',
        });
        fireEvent.change(
            list.querySelector('input[type=file]') as HTMLInputElement,
            { target: { files: [file] } },
        );

        await waitFor(() => expect(post).toHaveBeenCalledOnce());
        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            '/console/credentials',
            {
                type: 'bmdc_registration',
                replaces_id: 'cred-3',
                files: [file],
            },
        ]);
    });

    it('leads to a new consent text', async () => {
        const user = userEvent.setup();
        renderKit(
            <Credentials
                {...credentialsProps}
                consentDueUrl="/console/consent/doctor"
            />,
        );
        await user.click(screen.getByRole('button', { name: 'Read now' }));

        expect(visit).toHaveBeenCalledWith('/console/consent/doctor');
    });
});

describe('the consent', () => {
    it('sends the version that is on the page', async () => {
        const user = userEvent.setup();
        renderKit(<DoctorConsent {...consentProps} />);
        await user.click(screen.getByRole('checkbox', { name: /I agree/ }));
        await user.click(screen.getByRole('button', { name: 'Agree' }));

        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            '/console/consent/doctor',
            { consent: true, consent_version: 2 },
        ]);
    });

    it('asks for nothing once the newest text is agreed to', () => {
        renderKit(
            <DoctorConsent
                {...consentProps}
                isCurrent
                given={{ version: 2, at: '2027-01-15T06:00:00Z' }}
            />,
        );

        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(
            screen.getByText('You agreed to this text on 15/01/2027 12:00 pm.'),
        ).toBeVisible();
    });

    it('has no form when no text is published', () => {
        renderKit(
            <DoctorConsent
                {...consentProps}
                consent={{ version: 0, title: '', body: [], isDraft: false }}
                given={null}
            />,
        );

        expect(screen.getByText('No text to agree to')).toBeVisible();
        expect(screen.queryByRole('button', { name: 'Agree' })).toBeNull();
    });
});

describe('the profile', () => {
    it('sends a new text for review, with a photo when one was chosen', async () => {
        const user = userEvent.setup();
        renderKit(<EditProfile {...profileProps} />);
        const bio = screen.getByRole('textbox', {
            name: /About you in English/,
        });
        await user.clear(bio);
        await user.type(bio, 'The new text.');
        // jsdom's File cannot be read by the test runner's own createObjectURL.
        vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:sample');
        vi.spyOn(URL, 'revokeObjectURL').mockReturnValue();
        const photo = new File(['x'], 'me.jpg', { type: 'image/jpeg' });
        await user.upload(screen.getByLabelText(/New photo/), photo);
        await user.click(
            screen.getByRole('button', { name: 'Send for review' }),
        );

        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            '/console/profile/change',
            { bio_bn: 'পুরোনো লেখা', bio_en: 'The new text.', photo },
        ]);
        expect(put).not.toHaveBeenCalled();
    });

    it('starts from the text that waits, keeps its photo, and removes that photo by itself', async () => {
        const user = userEvent.setup();
        renderKit(<EditProfile {...profileProps} pending={pending} />);
        const bio = screen.getByRole('textbox', {
            name: /About you in English/,
        });

        expect(bio).toHaveValue('The waiting text.');
        expect(screen.getByText(/It stays unless/)).toBeVisible();
        await user.type(bio, ' More.');
        await user.click(
            screen.getByRole('button', { name: 'Send for review' }),
        );
        expect(post.mock.lastCall?.[1]).toEqual({
            bio_bn: 'পুরোনো লেখা',
            bio_en: 'The waiting text. More.',
        });
        const options = post.mock.lastCall?.[2] as { onFinish: () => void };
        act(() => options.onFinish());
        await user.click(
            screen.getByRole('button', { name: 'Remove the photo that waits' }),
        );
        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            '/console/profile/change',
            { remove_photo: true },
        ]);
        expect(bio).toHaveValue('The waiting text. More.');
    });

    it('saves the languages and the number by themselves, and shows the refusal there', async () => {
        const user = userEvent.setup();
        renderKit(<EditProfile {...profileProps} />);
        const live = screen.getByRole('region', { name: 'Changed at once' });
        await user.click(
            within(live).getByRole('checkbox', { name: 'English' }),
        );
        await user.click(within(live).getByRole('button', { name: 'Save' }));

        expect(put.mock.lastCall?.slice(0, 2)).toEqual([
            '/console/profile',
            { languages: ['bn'], contact_phone: '+8801712345678' },
        ]);
        const options = put.mock.lastCall?.[2] as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() => options.onError({ languages: 'Choose a language.' }));
        expect(
            within(live).getAllByText('Choose a language.').length,
        ).toBeGreaterThan(0);
        expect(
            within(
                screen.getByRole('region', { name: 'Photo and bio' }),
            ).queryByRole('alert'),
        ).toBeNull();
    });
});
