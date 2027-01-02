// AD-36 one version of a consent text (plan-WP-08 decision 25): both languages side by side, a
// draft is saved per language with the purposes and a reason; publishing says who is asked again
// and that it cannot be undone, needs both languages saved, a reason and the step-up; a published
// or retired version is read-only. A text that someone else saved while the page was open is never
// written over with older words. Both languages, Light and Night, axe clean.
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import type { ConsentTextEditPageProps } from '@/types/admin-pages';
import ConsentTextEdit from './edit';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

const URL = '/admin/consent-texts/signup_required/3';
const CHANGED = 'This was changed by someone else after you opened the form.';

type Props = ConsentTextEditPageProps;

const draft: Props = {
    textKey: 'signup_required',
    version: 3,
    draftVersion: 'both-1',
    status: 'draft',
    audience: 'patient',
    signupTick: 1,
    required: true,
    purposes: ['terms', 'privacy', 'recording', 'ai_listening'],
    lockedPurposes: ['terms', 'privacy', 'recording', 'ai_listening'],
    texts: {
        en: {
            documentId: 'd-en',
            version: 'en-1',
            title: 'Terms and care',
            body: 'Your consults are recorded.',
            updateUrl: '/admin/consent-texts/d-en',
        },
        bn: {
            documentId: 'd-bn',
            version: 'bn-1',
            title: 'শর্ত ও সেবা',
            body: 'আপনার পরামর্শ রেকর্ড করা হয়।',
            updateUrl: '/admin/consent-texts/d-bn',
        },
    },
    actions: { publish: `${URL}/publish`, back: '/admin/consent-texts' },
};

const published: Props = {
    ...draft,
    draftVersion: null,
    status: 'published',
    texts: {
        en: { ...draft.texts.en, updateUrl: null },
        bn: { ...draft.texts.bn, updateUrl: null },
    },
    actions: { ...draft.actions, publish: null },
};

/** The page after someone else saved the Bangla text. */
const banglaSaved: Props = {
    ...draft,
    draftVersion: 'both-2',
    texts: {
        ...draft.texts,
        bn: {
            ...draft.texts.bn,
            version: 'bn-2',
            body: 'আপনার পরামর্শ রেকর্ড হয় ও রাখা হয়।',
        },
    },
};

function cardOf(language: 'English' | 'Bangla') {
    const heading = screen.getByRole('heading', {
        level: 2,
        name: `${language}, version 3`,
    });

    return within(heading.closest('section')!);
}

function bodyOf(language: 'English' | 'Bangla') {
    return cardOf(language).getByRole('textbox', { name: /^Text/ });
}

async function confirmWith(
    user: ReturnType<typeof userEvent.setup>,
    button: string,
) {
    const dialog = screen.getByRole('alertdialog');
    await user.type(
        within(dialog).getByRole('textbox', { name: /^Reason for the change/ }),
        'Asked by the lawyer',
    );
    await user.click(within(dialog).getByRole('button', { name: button }));
}

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(URL, {
        permissions: ['accounts.consent_texts.publish'],
    });
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'one consent text, %s',
    (_name, look) => {
        it('a draft has the title, both languages and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(<ConsentTextEdit {...draft} />, {
                locale: look.locale,
            });
            const en = look.locale === 'en';

            expect(
                screen.getByRole('heading', {
                    level: 1,
                    name: en
                        ? 'Terms and privacy, version 3'
                        : 'শর্তাবলি ও গোপনীয়তা, সংস্করণ 3',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByDisplayValue('Your consults are recorded.'),
            ).toBeInTheDocument();
            expect(
                screen.getByDisplayValue('আপনার পরামর্শ রেকর্ড করা হয়।'),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });

        it('a published version has no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <ConsentTextEdit {...published} />,
                { locale: look.locale },
            );

            await expectNoAxeViolations(container);
        });
    },
);

describe('one consent text', () => {
    it('saves one language with the purposes and a reason', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draft} />);

        await user.type(bodyOf('English'), ' An AI listens.');
        await user.click(screen.getByRole('checkbox', { name: 'Offers' }));
        await user.click(
            screen.getByRole('button', { name: 'Save the English text' }),
        );
        await confirmWith(user, 'Save the English text');

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit).toHaveBeenCalledWith(
            '/admin/consent-texts/d-en',
            expect.objectContaining({
                method: 'put',
                data: {
                    title: 'Terms and care',
                    body: 'Your consults are recorded. An AI listens.',
                    purposes: [
                        'terms',
                        'privacy',
                        'recording',
                        'ai_listening',
                        'offers',
                    ],
                    reason: 'Asked by the lawyer',
                    version: 'en-1',
                },
            }),
        );
    });

    it('a purpose the key already had is ticked and locked', () => {
        renderKit(<ConsentTextEdit {...draft} />);

        const kept = screen.getByRole('checkbox', { name: 'AI listening' });
        expect(kept).toBeChecked();
        expect(kept).toBeDisabled();
    });

    it('an empty text is not saved', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draft} />);

        await user.clear(bodyOf('Bangla'));
        await user.click(
            screen.getByRole('button', { name: 'Save the Bangla text' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByText('Type the title and the text.'),
        ).toBeInTheDocument();
        expect(visit).not.toHaveBeenCalled();
    });

    it('publishing a sign-up text says every patient is asked again and that it is final', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draft} />);

        await user.click(
            screen.getByRole('button', { name: 'Publish version 3' }),
        );
        const dialog = screen.getByRole('alertdialog', {
            name: 'Publish version 3 of Terms and privacy?',
        });

        expect(
            within(dialog).getByText(
                'Every patient must read and accept this text again before they can go on, also those who are signed in now. The version before it is retired. This cannot be undone.',
            ),
        ).toBeInTheDocument();
        // Nothing can be published before a reason is written.
        expect(
            within(dialog).getByRole('button', { name: 'Publish version 3' }),
        ).toBeDisabled();

        await confirmWith(user, 'Publish version 3');

        expect(post).toHaveBeenCalledWith(
            `${URL}/publish`,
            { reason: 'Asked by the lawyer', version: 'both-1' },
            expect.any(Object),
        );
    });

    it.each([
        ['a text outside the sign-up', { signupTick: null }],
        ['a doctor text', { audience: 'doctor', signupTick: null }],
    ] as const)('%s says nobody is asked again', async (_name, over) => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draft} {...over} />);

        await user.click(
            screen.getByRole('button', { name: 'Publish version 3' }),
        );

        expect(
            within(screen.getByRole('alertdialog')).getByText(
                'This version is used for new consents from now on. Nobody is asked again. The version before it is retired. This cannot be undone.',
            ),
        ).toBeInTheDocument();
    });

    it('unsaved words hold the publishing back', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draft} />);

        await user.type(bodyOf('English'), ' More.');

        expect(
            screen.getByRole('button', { name: 'Publish version 3' }),
        ).toBeDisabled();
        expect(
            screen.getByText('Save your changes before publishing.'),
        ).toBeInTheDocument();
    });

    it('a draft with the same words in both languages says that a translation is missing', () => {
        renderKit(
            <ConsentTextEdit
                {...draft}
                texts={{
                    ...draft.texts,
                    bn: { ...draft.texts.bn, title: draft.texts.en.title },
                }}
                actions={{ ...draft.actions, publish: null }}
            />,
        );

        expect(
            screen.getByText(
                'Each language needs its own title and its own text. Now one of them is the same in both languages. Write the translation and save it, then you can publish.',
            ),
        ).toBeInTheDocument();
        expect(
            screen.queryByText(
                'Both languages are required before publishing.',
            ),
        ).toBeNull();
    });

    it('a draft with one language empty cannot be published and says why', () => {
        renderKit(
            <ConsentTextEdit
                {...draft}
                texts={{
                    ...draft.texts,
                    bn: { ...draft.texts.bn, body: '' },
                }}
                actions={{ ...draft.actions, publish: null }}
            />,
        );

        expect(screen.queryByRole('button', { name: /^Publish/ })).toBeNull();
        expect(
            screen.getByText('Both languages are required before publishing.'),
        ).toBeInTheDocument();
    });

    it('a published version can only be read', () => {
        renderKit(<ConsentTextEdit {...published} />);

        expect(
            screen.getByText('Your consults are recorded.'),
        ).toBeInTheDocument();
        expect(screen.getByText('আপনার পরামর্শ রেকর্ড করা হয়।')).toHaveAttribute(
            'lang',
            'bn',
        );
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(screen.queryByRole('button', { name: /^Save/ })).toBeNull();
        expect(screen.queryByRole('button', { name: /^Publish/ })).toBeNull();
    });

    it('says why the server did not do it', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draft} />);

        await user.click(
            screen.getByRole('button', { name: 'Publish version 3' }),
        );
        await confirmWith(user, 'Publish version 3');
        const sent = post.mock.calls[0]?.[2] as unknown as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() => sent.onError({ version: 'This version is published.' }));

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(
            screen.getByText('This version is published.'),
        ).toBeInTheDocument();
    });
});

describe('one consent text, a newer text under a kept page', () => {
    it('an untouched language shows the newer words and never sends the old ones', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draft} />);

        rerender(<ConsentTextEdit {...banglaSaved} />);

        expect(bodyOf('Bangla')).toHaveValue('আপনার পরামর্শ রেকর্ড হয় ও রাখা হয়।');
        // Nothing is typed, so nothing holds the publishing back.
        expect(
            screen.getByRole('button', { name: 'Publish version 3' }),
        ).toBeEnabled();

        await user.click(
            screen.getByRole('button', { name: 'Save the Bangla text' }),
        );
        await confirmWith(user, 'Save the Bangla text');

        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            data: { body: 'আপনার পরামর্শ রেকর্ড হয় ও রাখা হয়।' },
        });
    });

    it('typed words are kept, the card says so, and they are not saved over the newer ones', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draft} />);

        await user.type(bodyOf('Bangla'), ' আমার কথা');
        rerender(<ConsentTextEdit {...banglaSaved} />);

        expect(bodyOf('Bangla')).toHaveValue('আপনার পরামর্শ রেকর্ড করা হয়। আমার কথা');
        expect(cardOf('Bangla').getByText(CHANGED)).toBeInTheDocument();
        expect(cardOf('English').queryByText(CHANGED)).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Save the Bangla text' }),
        ).toBeDisabled();
        expect(
            screen.getByRole('button', { name: 'Save the English text' }),
        ).toBeEnabled();

        await user.click(
            screen.getByRole('button', { name: 'Load the fresh values' }),
        );

        expect(bodyOf('Bangla')).toHaveValue('আপনার পরামর্শ রেকর্ড হয় ও রাখা হয়।');
        expect(
            screen.getByRole('button', { name: 'Save the Bangla text' }),
        ).toBeEnabled();
    });

    it('a purpose someone else added is not dropped by the next save', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draft} />);

        rerender(
            <ConsentTextEdit
                {...draft}
                draftVersion="both-2"
                purposes={[...draft.purposes, 'offers']}
                texts={{
                    en: { ...draft.texts.en, version: 'en-2' },
                    bn: { ...draft.texts.bn, version: 'bn-2' },
                }}
            />,
        );

        expect(screen.getByRole('checkbox', { name: 'Offers' })).toBeChecked();

        await user.click(
            screen.getByRole('button', { name: 'Save the English text' }),
        );
        await confirmWith(user, 'Save the English text');

        expect(visit.mock.calls[0]?.[1]).toMatchObject({
            data: { purposes: [...draft.purposes, 'offers'] },
        });
    });

    it('goes on from what the server stored after its own save', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draft} />);

        await user.type(bodyOf('English'), ' An  AI listens.');
        await user.click(
            screen.getByRole('button', { name: 'Save the English text' }),
        );
        await confirmWith(user, 'Save the English text');

        // The server tidied the text on the way in.
        const stored: Props = {
            ...draft,
            draftVersion: 'both-2',
            texts: {
                ...draft.texts,
                en: {
                    ...draft.texts.en,
                    version: 'en-2',
                    body: 'Your consults are recorded. An AI listens.',
                },
            },
        };
        const options = visit.mock.calls[0]?.[1] as unknown as {
            onSuccess: (page: unknown) => void;
            onFinish: () => void;
        };
        rerender(<ConsentTextEdit {...stored} />);
        act(() => {
            options.onSuccess({ props: stored });
            options.onFinish();
        });

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.queryByText(CHANGED)).toBeNull();
        expect(bodyOf('English')).toHaveValue(
            'Your consults are recorded. An AI listens.',
        );
        expect(
            screen.getByRole('button', { name: 'Publish version 3' }),
        ).toBeEnabled();
    });
});
