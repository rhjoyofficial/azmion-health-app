// What the AI wrote for the doctor (plan-WP-20 decisions 5 and 12): the mark, the practice sentence, the source
// of each line, and one plain sentence for each state without a brief.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { VisitAi } from '@/types/booking-pages';
import { AiPart } from './ai-part';
import { onePatient } from '../samples';

// oxlint-disable-next-line typescript/unbound-method
const reload = vi.mocked(router.reload);
const brief = onePatient.ai as VisitAi;
const without: VisitAi = { ...brief, lines: [], voice: [], practice: false };

beforeEach(() => {
    vi.clearAllMocks();
});

function show(ai: VisitAi, locale: 'bn' | 'en' = 'en') {
    return renderKit(<AiPart ai={ai} questions={onePatient.questions} />, {
        locale,
    });
}

describe('the part of the AI', () => {
    it.each(['en', 'bn'] as const)(
        'marks practice text as practice text, in %s',
        (locale) => {
            show(brief, locale);

            expect(screen.getByText(w(locale, 'ai.practice'))).toBeVisible();
            expect(screen.getByText(w(locale, 'ai.label'))).toBeVisible();
        },
    );

    it('leaves the practice sentence away for a real AI and keeps the mark', () => {
        show({ ...brief, practice: false });

        expect(screen.queryByText(w('en', 'ai.practice'))).toBeNull();
        expect(screen.getByText(w('en', 'ai.label'))).toBeVisible();
    });

    it('names the source of each line, and says when there is none', () => {
        show(brief);

        expect(screen.getByText('From: What is wrong?')).toBeVisible();
        expect(screen.getByText('From: the recording')).toBeVisible();
        expect(screen.getByText(w('en', 'ai.source.none'))).toBeVisible();
        expect(screen.getByText(w('en', 'ai.sure.low'))).toBeVisible();
    });

    it.each([
        ['making', 'ai.brief.making'],
        ['off', 'ai.brief.off'],
        ['unavailable', 'ai.brief.unavailable'],
        ['nothing', 'ai.brief.nothing'],
    ] as const)('says how it stands: %s', (state, word) => {
        show({ ...without, state });

        expect(screen.getByRole('status')).toHaveTextContent(w('en', word));
        expect(screen.queryByRole('list')).toBeNull();
        expect(screen.queryByText(w('en', 'ai.label'))).toBeNull();
    });

    it('says when it comes', () => {
        show({ ...without, state: 'later', minutesBefore: 60 }, 'bn');

        expect(screen.getByRole('status')).toHaveTextContent(' 60 ');
    });

    it('shows the old brief with a sentence when the form has changed, and looks again on a press', async () => {
        show({ ...brief, changed: true });

        expect(screen.getByRole('status')).toHaveTextContent(
            w('en', 'ai.brief.changed'),
        );
        expect(screen.getByText('From: What is wrong?')).toBeVisible();
        await userEvent.click(
            screen.getByRole('button', {
                name: w('en', 'ai.brief.look_again'),
            }),
        );
        expect(reload).toHaveBeenCalledWith({ only: ['ai'] });
    });
});
