// An answer that got lost is a doubt, not a failure: "It did not work" invites a second payment. No title may claim more than we know.
import { screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { LostLine } from './lost-line';

const claims =
    /did not work|has failed|did not reach|did not go through|কাজটি হয়নি|পৌঁছায়নি/i;

describe.each(['bn', 'en'] as const)(
    'an answer that got lost, %s',
    (locale) => {
        it.each(
            (
                [
                    'payment',
                    'let_go',
                    'recording',
                    'typed_words',
                    'try_again',
                ] as const
            ).flatMap((what) =>
                (['line', 'server'] as const).map(
                    (lost) => [what, lost] as const,
                ),
            ),
        )(
            '%s, %s: says that we do not know, as a doubt and not as an error',
            async (what, lost) => {
                const { container } = renderKit(
                    <LostLine lost={lost} what={what} />,
                    { locale },
                );

                expect(screen.queryByRole('alert')).toBeNull();
                const box = screen.getByRole('status');
                expect(box).toHaveAttribute('data-tone', 'warning');
                expect(box).toHaveTextContent(
                    w(locale, `booking_steps.doubt.${what}`),
                );
                expect(box).toHaveTextContent(
                    w(
                        locale,
                        `booking_steps.${lost === 'line' ? 'lost' : 'failed'}.${what}`,
                    ),
                );
                expect(box).not.toHaveTextContent(claims);
                await expectNoAxeViolations(container);
            },
        );

        it('a page that did not open is known not to have opened', () => {
            renderKit(<LostLine lost="server" what="next_page" />, { locale });

            const box = screen.getByRole('alert');
            expect(box).toHaveTextContent(
                w(locale, 'booking_steps.failed.title'),
            );
            expect(box).toHaveTextContent(
                w(locale, 'booking_steps.failed.try_again'),
            );
        });

        // What is said when a write got no answer, on the other pages of the patient and of the office.
        it.each([
            'booking_mine.lost.title',
            'booking_mine.lost.failed',
            'booking_find.times.failed',
            'booking_find.times.failed_line',
            'booking_find.start.failed_server',
            'booking_find.start.failed_line',
            'booking_find.emergency.safe_failed',
            'booking_office.server_failed',
            'booking_office.line_dead',
            'money_office.server_failed',
            'money_office.line_dead',
            'feedback.failed.change',
        ])('%s claims nothing', (key) => {
            expect(w(locale, key)).not.toMatch(claims);
        });
    },
);
