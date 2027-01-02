// AD-36 consent texts (plan-WP-08 decision 25): every key of every audience with its versions, and
// "new draft version", a pair of drafts that starts from one title and text. The purposes a key
// already has are ticked and locked; a key with a draft offers no second one; nothing on this page
// publishes. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ConsentTextsPageProps } from '@/types/admin-pages';
import ConsentTexts from './index';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: ConsentTextsPageProps = {
    keys: [
        {
            key: 'signup_required',
            audience: 'patient',
            signupTick: 1,
            required: true,
            purposes: ['terms', 'privacy', 'recording', 'ai_listening'],
            versions: [
                {
                    version: 2,
                    status: 'published',
                    publishedAt: '2026-12-10T10:00:00+06:00',
                    url: '/admin/consent-texts/signup_required/2',
                },
                {
                    version: 1,
                    status: 'retired',
                    publishedAt: '2026-11-01T10:00:00+06:00',
                    url: '/admin/consent-texts/signup_required/1',
                },
            ],
        },
        {
            key: 'doctor_onboarding',
            audience: 'doctor',
            signupTick: null,
            required: false,
            purposes: ['terms'],
            versions: [
                {
                    version: 1,
                    status: 'draft',
                    publishedAt: null,
                    url: '/admin/consent-texts/doctor_onboarding/1',
                },
            ],
        },
    ],
    actions: { create: '/admin/consent-texts' },
};

async function openDraft(user: ReturnType<typeof userEvent.setup>) {
    await user.click(
        screen.getByRole('button', {
            name: 'New draft version of Terms and privacy',
        }),
    );

    return screen.getByRole('dialog', {
        name: 'New draft version of Terms and privacy',
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/consent-texts', {
        permissions: ['accounts.consent_texts.publish'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'consent texts, %s',
    (_name, look) => {
        it('has the title, the keys, their versions and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<ConsentTexts {...props} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en ? 'Consent texts' : 'সম্মতির লেখা',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('heading', {
                    level: 2,
                    name: en ? 'Terms and privacy' : 'শর্তাবলি ও গোপনীয়তা',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByText(en ? 'Published' : 'প্রকাশিত'),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });

        it('the form of a new draft has no axe violation', async () => {
            applyTheme(look.theme);
            const user = userEvent.setup();
            renderKit(<ConsentTexts {...props} />, { locale: look.locale });

            await user.click(
                screen.getByRole('button', {
                    name: /Terms and privacy|শর্তাবলি ও গোপনীয়তা/,
                }),
            );

            await expectNoAxeViolations(screen.getByRole('dialog'));
        });
    },
);

describe('consent texts', () => {
    it('says for each key who it is for, its tick, whether it is required and its purposes', () => {
        renderKit(<ConsentTexts {...props} />);

        expect(screen.getByText('Patients')).toBeInTheDocument();
        expect(screen.getByText('Doctors')).toBeInTheDocument();
        expect(screen.getByText('Sign-up tick 1')).toBeInTheDocument();
        expect(screen.getByText('Required')).toBeInTheDocument();
        expect(screen.getByText('Optional')).toBeInTheDocument();
        expect(
            screen.getByText(
                'Purposes: Terms, Privacy, Call recording, AI listening',
            ),
        ).toBeInTheDocument();
    });

    it('links every version to its own page and publishes nothing here', () => {
        renderKit(<ConsentTexts {...props} />);

        expect(
            screen.getByRole('link', { name: 'Terms and privacy, version 2' }),
        ).toHaveAttribute('href', '/admin/consent-texts/signup_required/2');
        expect(
            screen.getByRole('link', { name: 'Terms and privacy, version 1' }),
        ).toHaveAttribute('href', '/admin/consent-texts/signup_required/1');
        expect(screen.queryByRole('button', { name: /Publish/ })).toBeNull();
    });

    it('a key that has a draft offers no second draft', () => {
        renderKit(<ConsentTexts {...props} />);

        expect(
            screen.queryByRole('button', {
                name: 'New draft version of doctor_onboarding',
            }),
        ).toBeNull();
    });

    it('a new draft sends the key, the purposes, the title, the text and the reason', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTexts {...props} />);
        const sheet = await openDraft(user);

        await user.type(
            within(sheet).getByRole('textbox', { name: /^Title/ }),
            'Terms and care',
        );
        await user.type(
            within(sheet).getByRole('textbox', { name: /^Text/ }),
            'The new text.',
        );
        await user.click(
            within(sheet).getByRole('checkbox', { name: 'Offers' }),
        );
        await user.type(
            within(sheet).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'Asked by the lawyer',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Create the drafts' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/admin/consent-texts',
            {
                key: 'signup_required',
                purposes: [
                    'terms',
                    'privacy',
                    'recording',
                    'ai_listening',
                    'offers',
                ],
                title: 'Terms and care',
                body: 'The new text.',
                reason: 'Asked by the lawyer',
            },
            expect.any(Object),
        );
    });

    it('a purpose the key already has is ticked and cannot be taken off', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTexts {...props} />);
        const sheet = await openDraft(user);

        const kept = within(sheet).getByRole('checkbox', {
            name: 'AI listening',
        });
        expect(kept).toBeChecked();
        expect(kept).toBeDisabled();

        const free = within(sheet).getByRole('checkbox', { name: 'Offers' });
        expect(free).not.toBeChecked();
        expect(free).toBeEnabled();
        expect(
            within(sheet).getByText(
                'A version may add a purpose. It can never drop one the key already has.',
            ),
        ).toBeInTheDocument();
    });

    it('an empty form is not sent and says what is missing', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTexts {...props} />);
        const sheet = await openDraft(user);

        await user.click(
            within(sheet).getByRole('button', { name: 'Create the drafts' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(within(sheet).getByText('Type the title.')).toBeInTheDocument();
        expect(within(sheet).getByText('Type the text.')).toBeInTheDocument();
        expect(
            within(sheet).getByText('Write the reason.'),
        ).toBeInTheDocument();
    });

    it('shows what the server says about a field', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTexts {...props} />);
        const sheet = await openDraft(user);

        await user.type(
            within(sheet).getByRole('textbox', { name: /^Title/ }),
            'T',
        );
        await user.type(
            within(sheet).getByRole('textbox', { name: /^Text/ }),
            'B',
        );
        await user.type(
            within(sheet).getByRole('textbox', {
                name: /^Reason for the change/,
            }),
            'R',
        );
        await user.click(
            within(sheet).getByRole('button', { name: 'Create the drafts' }),
        );
        const sent = post.mock.calls[0]?.[2] as unknown as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() => sent.onError({ title: 'This title is taken.' }));

        expect(
            within(sheet).getByText('This title is taken.'),
        ).toBeInTheDocument();
    });

    it('without any key it shows the empty state', () => {
        renderKit(<ConsentTexts {...props} keys={[]} />);

        expect(screen.getByText('No consent text yet')).toBeInTheDocument();
    });
});
