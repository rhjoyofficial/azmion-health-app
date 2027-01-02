// AD-36 one consent text and its versions (review RW8E2, H2): a save sends the version of its own
// language, a publish the version of the two drafts, both from the server and both of the words the
// admin has on the screen. A stale answer keeps what was typed (a legal text can be long), says so
// once and holds the save back until the fresh words are loaded. The publish says who is asked
// again and when (L8). Also the guards no test saw: M08, M10, M32.
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    STEP_UP,
    TEXT_URL,
    answer,
    askStepUp,
    confirmWithReason,
    draftText,
    expectStepUpDialog,
    keepsPageWhenStale,
    lastWrite,
    passStepUp,
    refuse,
} from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import type { ConsentTextEditPageProps } from '@/types/admin-pages';
import ConsentTextEdit from './edit';

type User = ReturnType<typeof userEvent.setup>;

const STALE = 'Someone else changed this in the meantime.';
const CHANGED = 'This was changed by someone else after you opened the form.';

/** The page after a colleague saved the English text: that row and the draft have new versions. */
const saved: ConsentTextEditPageProps = {
    ...draftText,
    draftVersion: 'both-2',
    texts: {
        ...draftText.texts,
        en: {
            ...draftText.texts.en,
            version: 'en-2',
            body: 'Your consults are recorded and kept.',
        },
    },
};

function onPage(errors: Record<string, string> = {}) {
    setAdminPage(TEXT_URL, {
        permissions: ['accounts.consent_texts.publish'],
        stepUp: STEP_UP,
        errors,
    });
}

const body = (language: 'English' | 'Bangla') =>
    within(
        screen
            .getByRole('heading', { level: 2, name: `${language}, version 3` })
            .closest('section')!,
    ).getByRole('textbox', { name: /^Text/ });
const save = (language: 'English' | 'Bangla') =>
    screen.getByRole('button', { name: `Save the ${language} text` });

async function saveEnglish(user: User) {
    await user.click(save('English'));
    await confirmWithReason(user, 'Save the English text');
}

beforeEach(() => {
    vi.clearAllMocks();
    onPage();
});

describe('the versions of a consent text', () => {
    it('shows its key from the page prop, for a page that knows no `key`', () => {
        renderKit(<ConsentTextEdit {...draftText} />);

        expect(
            screen.getByRole('heading', {
                level: 1,
                name: 'Terms and privacy, version 3',
            }),
        ).toBeInTheDocument();
    });

    it('a save sends the version of its own language', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draftText} />);

        await user.type(body('English'), ' More.');
        await saveEnglish(user);

        expect(lastWrite('visit')).toMatchObject({
            method: 'put',
            data: { version: 'en-1' },
        });
    });

    it('typed words go with the version they were typed on, never with a newer one', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draftText} />);

        await user.type(body('English'), ' More.');
        await saveEnglish(user);
        // The step-up answer brings the fresh page under the typed words.
        askStepUp('visit');
        rerender(<ConsentTextEdit {...saved} />);
        await passStepUp(user);

        expect(lastWrite('visit').data).toMatchObject({
            version: 'en-1',
            body: 'Your consults are recorded. More.',
        });
    });

    it('new purposes give both rows a new version, and typed words go on from it', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draftText} />);

        await user.type(body('English'), ' More.');
        rerender(
            <ConsentTextEdit
                {...draftText}
                draftVersion="both-2"
                purposes={[...draftText.purposes, 'offers']}
                texts={{
                    en: { ...draftText.texts.en, version: 'en-2' },
                    bn: { ...draftText.texts.bn, version: 'bn-2' },
                }}
            />,
        );
        await saveEnglish(user);

        expect(lastWrite('visit').data).toMatchObject({
            version: 'en-2',
            body: 'Your consults are recorded. More.',
            purposes: [...draftText.purposes, 'offers'],
        });
    });

    it('a publish sends the version of the two drafts', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draftText} />);

        await user.click(
            screen.getByRole('button', { name: 'Publish version 3' }),
        );
        await confirmWithReason(
            user,
            'Publish version 3',
            'Asked by the lawyer',
        );

        expect(lastWrite('post').data).toEqual({
            reason: 'Asked by the lawyer',
            version: 'both-1',
        });
    });

    it('a publish repeated after the step-up is still about the words that were read', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draftText} />);

        await user.click(
            screen.getByRole('button', { name: 'Publish version 3' }),
        );
        await confirmWithReason(user, 'Publish version 3');
        askStepUp('post');
        rerender(<ConsentTextEdit {...saved} />);
        await passStepUp(user);

        expect(lastWrite('post').data).toMatchObject({ version: 'both-1' });
    });
});

describe('a stale answer', () => {
    it('to a save keeps the typed words, says it once and holds the save back until the fresh words are there', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draftText} />);

        await user.type(body('English'), ' My long legal words.');
        await saveEnglish(user);
        expect(keepsPageWhenStale('visit')).toBe(true);

        onPage({ stale_write: STALE });
        rerender(<ConsentTextEdit {...saved} />);
        refuse('visit', { stale_write: STALE });

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getAllByText(STALE)).toHaveLength(1);
        expect(screen.getByText(CHANGED)).toBeInTheDocument();
        expect(body('English')).toHaveValue(
            'Your consults are recorded. My long legal words.',
        );
        expect(save('English')).toBeDisabled();

        await user.click(
            screen.getByRole('button', { name: 'Load the fresh values' }),
        );
        expect(body('English')).toHaveValue(
            'Your consults are recorded and kept.',
        );
        await saveEnglish(user);
        expect(lastWrite('visit').data).toMatchObject({ version: 'en-2' });
    });

    it('to a publish shows the fresh words, and publishes nothing by itself', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draftText} />);

        await user.click(
            screen.getByRole('button', { name: 'Publish version 3' }),
        );
        await confirmWithReason(user, 'Publish version 3');
        onPage({ stale_write: STALE });
        rerender(<ConsentTextEdit {...saved} />);
        refuse('post', { stale_write: STALE });

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(screen.getAllByText(STALE)).toHaveLength(1);
        expect(body('English')).toHaveValue(
            'Your consults are recorded and kept.',
        );
    });
});

describe('the guards of the draft', () => {
    it('purposes someone else changed under a tick hold every save back', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<ConsentTextEdit {...draftText} />);

        await user.click(screen.getByRole('checkbox', { name: 'Offers' }));
        rerender(
            <ConsentTextEdit
                {...draftText}
                purposes={[...draftText.purposes, 'sharing']}
            />,
        );

        expect(screen.getByText(CHANGED)).toBeInTheDocument();
        expect(save('English')).toBeDisabled();
        expect(save('Bangla')).toBeDisabled();
    });

    it('a locked purpose goes along even when the draft itself lost it', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draftText} purposes={['terms']} />);

        await user.type(body('English'), ' More.');
        await saveEnglish(user);

        expect(lastWrite('visit').data).toMatchObject({
            purposes: ['terms', 'privacy', 'recording', 'ai_listening'],
        });
    });

    it('a publish can be finished: the page opens the step-up dialog', async () => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draftText} />);

        await user.click(
            screen.getByRole('button', { name: 'Publish version 3' }),
        );
        await confirmWithReason(user, 'Publish version 3');
        askStepUp('post');

        expectStepUpDialog();
        await passStepUp(user);
        answer('post');
        expect(screen.queryByRole('alertdialog')).toBeNull();
    });
});

describe('what the publish says', () => {
    it.each([
        [
            'the required tick, en',
            'en',
            {},
            'Publish version 3',
            'Every patient must read and accept this text again before they can go on, also those who are signed in now. The version before it is retired. This cannot be undone.',
        ],
        [
            'the required tick, bn',
            'bn',
            {},
            'সংস্করণ 3 প্রকাশ করুন',
            'প্রত্যেক রোগীকে, এখন সাইন ইন করা থাকলেও, এই লেখা আবার পড়ে সম্মতি দিতে হবে; তার আগে তিনি আর এগোতে পারবেন না। আগের সংস্করণ পুরোনো হয়ে যাবে। এটি আর ফেরানো যাবে না।',
        ],
        [
            'the optional tick, en',
            'en',
            { signupTick: 2, required: false },
            'Publish version 3',
            'Patients see this text again the next time the consent page opens for them. They may leave it unticked and go on. The version before it is retired. This cannot be undone.',
        ],
        [
            'the optional tick, bn',
            'bn',
            { signupTick: 2, required: false },
            'সংস্করণ 3 প্রকাশ করুন',
            'রোগীদের জন্য সম্মতির পাতা পরেরবার খুললে তাঁরা এই লেখা আবার দেখবেন। তাঁরা টিক না দিয়েও এগোতে পারবেন। আগের সংস্করণ পুরোনো হয়ে যাবে। এটি আর ফেরানো যাবে না।',
        ],
    ] as const)('%s', async (_name, locale, over, button, words) => {
        const user = userEvent.setup();
        renderKit(<ConsentTextEdit {...draftText} {...over} />, { locale });

        await user.click(screen.getByRole('button', { name: button }));

        expect(
            within(screen.getByRole('alertdialog')).getByText(words),
        ).toBeInTheDocument();
    });
});
