// One data request after the review RW8E2: every refusal of the server is said (M2) and an old one
// goes with the next act; whatever the patient reads must be written before it is sent (M3, and a
// changed profile field, the decision after review RW8D1); a birth date that cannot be read stops
// the save (M4); a stale save keeps the note and the words for the patient (L12); an export file
// that cannot be made again offers no button; the id of the person can be copied (H1). Also the
// guards no test saw: M26, M27, M28, M29.
import { router } from '@inertiajs/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    RAFI,
    REQUEST_URL,
    answer,
    correctionRequest,
    keepsPageWhenStale,
    lastWrite,
    refuse,
} from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import type { DataRequestPageProps } from '@/types/admin-pages';
import DataRequest from './show';

// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

type User = ReturnType<typeof userEvent.setup>;

const STALE = 'Someone else changed this in the meantime.';
const CHANGED =
    'This profile was changed by someone else after you opened the form.';
const NOTE = 'Spoke with the mother by phone';
const WORDS = 'Your blood group is corrected';

const next = (user: User, status: string) =>
    user.selectOptions(
        screen.getByRole('combobox', { name: /^Next step/ }),
        status,
    );
const save = () => screen.getByRole('button', { name: 'Save change' });
const outcome = () =>
    screen.getByRole('textbox', { name: /^Outcome for the patient/ });
const note = () => screen.getByRole('textbox', { name: /^Note/ });
const blood = () => screen.getByRole('combobox', { name: /^Blood group/ });
const birthDate = () => screen.getByRole('textbox', { name: /^Birth date/ });
const assign = () => screen.getByRole('button', { name: 'Assign to me' });

function onPage(errors: Record<string, string> = {}) {
    setAdminPage(REQUEST_URL, {
        permissions: ['accounts.data_rights.process'],
        errors,
    });
}

beforeEach(() => {
    vi.clearAllMocks();
    onPage();
});

describe('a refusal of the whole request', () => {
    it.each([
        ['form', 'This request is already closed. Nothing was changed.'],
        ['version', 'Send the form again.'],
        ['assign', 'This request cannot be assigned.'],
    ])('under %s is said on the page', async (field, words) => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await user.click(assign());
        refuse('visit', { [field]: words });

        expect(screen.getByRole('alert')).toHaveTextContent(words);
    });

    it.each(['en', 'bn'] as const)(
        'the asker is locked, or lost the right: words that say what to do, %s',
        async (locale) => {
            const user = userEvent.setup();
            renderKit(<DataRequest {...correctionRequest} />, { locale });

            for (const code of [
                'requester_locked',
                'requester_without_right',
            ]) {
                const words = w(locale, `accounts_errors.${code}`);

                await user.click(
                    screen.getByRole('button', {
                        name: w(locale, 'accounts.admin.request.assign'),
                    }),
                );
                refuse('visit', { form: words });

                expect(screen.getByRole('alert')).toHaveTextContent(words);
            }

            expect(w('en', 'accounts_errors.requester_without_right')).toBe(
                'This request was closed: the person who asked no longer manages this record.',
            );
        },
    );

    it('of a save is said also when it closed the request and took the form away', async () => {
        const words = w('en', 'accounts_errors.requester_without_right');
        const user = userEvent.setup();
        const { rerender } = renderKit(<DataRequest {...correctionRequest} />);

        await next(user, 'in_progress');
        await user.click(save());
        rerender(
            <DataRequest
                {...correctionRequest}
                request={{ ...correctionRequest.request, status: 'refused' }}
                correction={null}
                nextStatuses={[]}
                actions={{
                    ...correctionRequest.actions,
                    update: null,
                    assignToMe: null,
                }}
            />,
        );
        refuse('visit', { form: words });

        expect(screen.getByRole('alert')).toHaveTextContent(words);
    });

    // `request_step_not_open` and `correction_with_refusal` come under `status`: somebody else closed
    // the request meanwhile, so the page that comes back has no form to say it in.
    it.each(['status', 'outcome', 'blood_group'])(
        'about %s is said also when the form is gone',
        async (field) => {
            const words = w('en', 'accounts_errors.request_step_not_open');
            const user = userEvent.setup();
            const { rerender } = renderKit(
                <DataRequest {...correctionRequest} />,
            );

            await next(user, 'in_progress');
            await user.click(save());
            rerender(
                <DataRequest
                    {...correctionRequest}
                    request={{ ...correctionRequest.request, status: 'done' }}
                    correction={null}
                    nextStatuses={[]}
                    actions={{
                        ...correctionRequest.actions,
                        update: null,
                        assignToMe: null,
                    }}
                />,
            );
            refuse('visit', { [field]: words });

            expect(screen.getByRole('alert')).toHaveTextContent(words);
        },
    );

    it('about the next step stands at its field while the form is there, once', async () => {
        const words = w('en', 'accounts_errors.correction_with_refusal');
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await next(user, 'in_progress');
        await user.click(save());
        refuse('visit', { status: words });

        expect(screen.getAllByText(words)).toHaveLength(1);
    });

    it('goes when the next act is sent', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await user.click(assign());
        refuse('visit', { form: 'This request is already closed.' });
        await user.click(assign());

        expect(
            screen.queryByText('This request is already closed.'),
        ).toBeNull();
    });

    it('a refusal of a field stands only at that field', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await next(user, 'done');
        await user.type(outcome(), WORDS);
        await user.click(save());
        refuse('visit', { outcome: 'Write a little more.' });

        expect(screen.getAllByText('Write a little more.')).toHaveLength(1);
        expect(outcome()).toHaveAccessibleDescription(/Write a little more\./);
    });
});

describe('what the patient reads', () => {
    it.each([
        ['waiting_patient', 'Write your question for the patient.'],
        ['done', 'Write the outcome for the patient.'],
        ['refused', 'Write the outcome for the patient.'],
    ])('a step to %s without it is not sent', async (status, words) => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await next(user, status);
        await user.type(note(), 'Which year were you born?');
        await user.click(save());

        expect(visit).not.toHaveBeenCalled();
        expect(outcome()).toHaveAccessibleDescription(
            new RegExp(words.replaceAll('.', '\\.')),
        );
    });

    it('starting the work needs none', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await next(user, 'in_progress');
        await user.click(save());

        expect(visit).toHaveBeenCalledTimes(1);
    });

    it('a changed profile field needs it, whatever the step', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await next(user, 'in_progress');
        await user.selectOptions(blood(), 'O+');
        await user.click(save());
        expect(visit).not.toHaveBeenCalled();

        await user.type(outcome(), WORDS);
        await user.click(save());
        expect(lastWrite('visit').data).toMatchObject({
            status: 'in_progress',
            outcome: WORDS,
            blood_group: 'O+',
        });
    });

    it.each([
        [
            'en',
            'Write your question below. The patient reads it.',
            /Only staff see this\./,
        ],
        ['bn', 'নিচে আপনার প্রশ্ন লিখুন। রোগী এটি পড়বেন।', /এটি শুধু স্টাফ দেখেন।/],
    ] as const)(
        'the hints lead the question into the right box, %s',
        async (locale, question, staffOnly) => {
            const user = userEvent.setup();
            renderKit(<DataRequest {...correctionRequest} />, { locale });

            await user.selectOptions(
                screen.getByRole('combobox', {
                    name: new RegExp(
                        `^${w(locale, 'accounts.admin.request.next')}`,
                    ),
                }),
                'waiting_patient',
            );

            expect(screen.getByText(question)).toBeInTheDocument();
            expect(
                screen.getByRole('textbox', {
                    name: new RegExp(
                        `^${w(locale, 'accounts.admin.request.note')}`,
                    ),
                }),
            ).toHaveAccessibleDescription(staffOnly);
        },
    );
});

describe('the correction of the profile', () => {
    it('a birth date that cannot be read stops the save and says so at the field', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await user.type(birthDate(), '31/02/2015');
        await next(user, 'done');
        await user.type(outcome(), 'Your birth date is corrected');
        await user.click(save());

        expect(visit).not.toHaveBeenCalled();
        expect(birthDate()).toHaveAccessibleDescription(/date/i);

        await user.clear(birthDate());
        await user.type(birthDate(), '28/02/2015');
        await user.click(save());
        expect(lastWrite('visit').data).toMatchObject({
            birth_date: '2015-02-28',
        });
    });

    it('an unreadable text that was taken away again holds nothing back', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await user.type(birthDate(), '31/02');
        await user.clear(birthDate());
        await next(user, 'done');
        await user.type(outcome(), WORDS);
        await user.click(save());

        expect(visit).toHaveBeenCalledTimes(1);
        expect(lastWrite('visit').data).not.toHaveProperty('birth_date');
    });

    it('an empty name is not sent', async () => {
        const user = userEvent.setup();
        renderKit(<DataRequest {...correctionRequest} />);

        await user.clear(screen.getByRole('textbox', { name: /^Name/ }));
        await next(user, 'done');
        await user.type(outcome(), WORDS);
        await user.click(save());

        expect(visit).not.toHaveBeenCalled();
        expect(
            screen.getByRole('textbox', { name: /^Name/ }),
        ).toHaveAccessibleDescription(/Type the name\./);
    });
});

describe('a stale save', () => {
    const fresh: DataRequestPageProps = {
        ...correctionRequest,
        correction: {
            ...correctionRequest.correction!,
            version: 'v-8',
            name: 'Rafi Ahmed Khan',
        },
    };

    it('keeps the note and the words for the patient, says it, and waits for the fresh profile', async () => {
        const user = userEvent.setup();
        const { rerender } = renderKit(<DataRequest {...correctionRequest} />);

        await user.selectOptions(blood(), 'O+');
        await next(user, 'done');
        await user.type(note(), NOTE);
        await user.type(outcome(), WORDS);
        await user.click(save());
        expect(lastWrite('visit').data).toMatchObject({ version: 'v-7' });
        expect(keepsPageWhenStale('visit')).toBe(true);

        onPage({ stale_write: STALE });
        rerender(<DataRequest {...fresh} />);
        refuse('visit', { stale_write: STALE });

        expect(screen.getAllByText(STALE)).toHaveLength(1);
        expect(screen.getByText(CHANGED)).toBeInTheDocument();
        expect(note()).toHaveValue(NOTE);
        expect(outcome()).toHaveValue(WORDS);
        expect(save()).toBeDisabled();

        await user.click(
            screen.getByRole('button', { name: 'Load the fresh values' }),
        );
        await user.selectOptions(blood(), 'O+');
        await user.click(save());

        expect(lastWrite('visit').data).toMatchObject({
            version: 'v-8',
            name: 'Rafi Ahmed Khan',
            blood_group: 'O+',
            note: NOTE,
            outcome: WORDS,
        });
    });
});

it('after a save that went through the step, the note and the outcome are empty', async () => {
    const user = userEvent.setup();
    renderKit(<DataRequest {...correctionRequest} />);

    await next(user, 'waiting_patient');
    await user.type(note(), NOTE);
    await user.type(outcome(), 'Which year were you born?');
    await user.click(save());
    answer('visit', { ...correctionRequest });

    expect(screen.getByRole('combobox', { name: /^Next step/ })).toHaveValue(
        '',
    );
    expect(note()).toHaveValue('');
    expect(outcome()).toHaveValue('');
});

it('a file the server cannot make again offers no button', () => {
    renderKit(
        <DataRequest
            {...correctionRequest}
            correction={null}
            request={{
                ...correctionRequest.request,
                type: 'export',
                export: { status: 'failed', expiresAt: null },
            }}
        />,
    );

    expect(screen.getByText('File could not be made')).toBeInTheDocument();
    expect(
        screen.queryByRole('button', { name: 'Make the file again' }),
    ).toBeNull();
});

it('shows the id of the person with its copy button', () => {
    renderKit(<DataRequest {...correctionRequest} />);

    expect(screen.getByText(RAFI)).toBeInTheDocument();
    expect(
        screen.getByRole('button', { name: 'Copy the ID of Rafi Ahmed' }),
    ).toBeInTheDocument();
});

it('a status this page does not know yet breaks nothing (L13)', () => {
    renderKit(
        <DataRequest
            {...correctionRequest}
            request={{
                ...correctionRequest.request,
                status: 'a_word_of_tomorrow' as never,
            }}
        />,
    );

    expect(screen.getByText('Other status')).toBeInTheDocument();
});
