// DC-02, the application form (plan-WP-11 decisions 8 to 18): five steps, each saved by itself; the
// server's words on the field; an upload that carries the document it belongs to; the last step.
import { router } from '@inertiajs/react';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { formProps, nidPictures } from '@/kit/test/doctor-own-fixtures';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { ApplicationFormPageProps } from '@/types/doctors-pages';
import ApplicationForm from './form';

type Options = {
    onStart?: () => void;
    onSuccess?: () => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
    onHttpException?: (response: {
        status: number;
        headers: Record<string, string>;
        data?: unknown;
    }) => boolean | void;
    headers?: Record<string, string>;
    forceFormData?: boolean;
};

const post = vi.fn();
const put = vi.fn();
const remove = vi.fn();

beforeEach(() => {
    vi.clearAllMocks();
    Object.assign(router, { post, put, delete: remove });
    setPageProps({});
});

const show = (
    values: Partial<ApplicationFormPageProps> = {},
    locale: 'en' | 'bn' = 'en',
) => renderKit(<ApplicationForm {...formProps} {...values} />, { locale });

const optionsOf = (call: unknown[] | undefined) =>
    (call ?? []).at(-1) as Options;

/** The answer of the server to the newest call. */
function answer(call: typeof post, errors?: Record<string, string>) {
    const options = optionsOf(call.mock.lastCall);
    act(() => {
        options.onStart?.();

        if (errors) {
            options.onError?.(errors);
        } else {
            options.onSuccess?.();
        }

        options.onFinish?.();
    });
}

const card = (name: string) => screen.getByRole('region', { name });

async function openStep(user: ReturnType<typeof userEvent.setup>, n: number) {
    const save = () =>
        screen.getByRole('button', { name: /^(Save and continue|Continue)$/ });

    for (let step = 1; step < n; step++) {
        await user.click(save());

        if (step <= 3) {
            answer(put);
        }
    }
}

describe.each(['en', 'bn'] as const)('the form, %s', (locale) => {
    it('has no axe violation on any step and no key without words', async () => {
        const { container } = show({}, locale);

        for (const step of container.querySelectorAll<HTMLElement>(
            '[hidden]:not(input)',
        )) {
            step.hidden = false;
        }

        await expectNoAxeViolations(container);
        expect(container.textContent).not.toMatch(/doctors\.[a-z]/);
    });
});

describe('the steps', () => {
    it('saves the first one as typed and goes on once the server said yes', async () => {
        const user = userEvent.setup();
        show();
        const name = screen.getByRole('textbox', { name: /Full name/ });
        await user.clear(name);
        await user.type(name, ' Sample Rahima ');
        await user.click(screen.getByRole('checkbox', { name: 'Hindi' }));
        await user.click(
            screen.getByRole('button', { name: 'Save and continue' }),
        );

        expect(put).toHaveBeenCalledWith(
            '/console/application/profile',
            {
                name: 'Sample Rahima',
                title: 'Dr.',
                sex: 'female',
                languages: ['bn', 'en', 'hi'],
                bio_bn: '',
                bio_en: '',
                contact_phone: '+8801712345678',
                bmdc_number: 'SAMPLE-771',
            },
            expect.anything(),
        );
        expect(card('About you')).toBeVisible();
        answer(put);
        expect(card('Degrees')).toBeVisible();
        expect(screen.getByRole('heading', { name: 'Degrees' })).toHaveFocus();
    });

    it('stays, with the words on the field and what was typed, when the server says no', async () => {
        const user = userEvent.setup();
        show();
        const bmdc = screen.getByRole('textbox', { name: /BMDC/ });
        await user.clear(bmdc);
        await user.type(bmdc, 'x');
        await user.click(
            screen.getByRole('button', { name: 'Save and continue' }),
        );
        answer(put, { bmdc_number: 'Check the number.' });

        expect(bmdc).toHaveValue('x');
        expect(bmdc).toHaveAttribute('aria-invalid', 'true');
        expect(screen.getByRole('alert')).toHaveFocus();
        expect(card('About you')).toBeVisible();
    });

    it('keeps what was typed and not saved while another step is open', async () => {
        const user = userEvent.setup();
        show();
        await openStep(user, 2);
        const institute = screen.getByRole('textbox', { name: /Institute/ });
        await user.clear(institute);
        await user.type(institute, 'DMC');
        await user.click(screen.getByRole('button', { name: 'Back' }));
        await user.click(
            screen.getByRole('button', { name: 'Save and continue' }),
        );
        answer(put);

        expect(screen.getByRole('textbox', { name: /Institute/ })).toHaveValue(
            'DMC',
        );
    });

    it('sends the degrees as a whole, without an empty row, Bangla digits as Latin ones', async () => {
        const user = userEvent.setup();
        show();
        await openStep(user, 2);
        await user.click(screen.getByRole('button', { name: 'Add a degree' }));
        await user.click(screen.getByRole('button', { name: 'Add a degree' }));
        expect(
            screen.queryByRole('button', { name: 'Add a degree' }),
        ).not.toBeInTheDocument();
        const second = screen.getByRole('group', { name: 'Degree 2' });
        await user.type(
            within(second).getByRole('textbox', { name: /^Degree/ }),
            'FCPS',
        );
        await user.type(
            within(second).getByRole('textbox', { name: /Year/ }),
            '২০১৫',
        );
        await user.click(
            screen.getByRole('button', { name: 'Save and continue' }),
        );

        expect(put.mock.lastCall?.slice(0, 2)).toEqual([
            '/console/application/qualifications',
            {
                qualifications: [
                    { degree: 'MBBS', institute: 'SBMC', year: '2010' },
                    { degree: 'FCPS', institute: null, year: '2015' },
                ],
            },
        ]);
        answer(put, { 'qualifications.1.year': 'Write a year.' });
        expect(
            within(screen.getByRole('group', { name: 'Degree 2' })).getByRole(
                'textbox',
                { name: /Year/ },
            ),
        ).toHaveAttribute('aria-invalid', 'true');
    });

    it('stops at the largest number of specialities and asks for the main one', async () => {
        const user = userEvent.setup();
        show();
        await openStep(user, 3);
        await user.click(screen.getByRole('checkbox', { name: 'Paediatrics' }));
        expect(
            screen.getByRole('checkbox', { name: 'Dermatology' }),
        ).toBeDisabled();
        await user.click(screen.getByRole('radio', { name: /Paediatrics/ }));
        await user.click(
            screen.getByRole('button', { name: 'Save and continue' }),
        );

        expect(put.mock.lastCall?.slice(0, 2)).toEqual([
            '/console/application/specialities',
            { specialities: ['spec-1', 'spec-2'], primary: 'spec-2' },
        ]);
    });
});

describe('the documents', () => {
    const pick = (input: Element | null | undefined, file: File) =>
        fireEvent.change(input as HTMLInputElement, {
            target: { files: [file] },
        });
    const inputsOf = (region: HTMLElement) => [
        ...region.querySelectorAll('input[type=file]'),
    ];

    it('says until when a PDF opens, and gives a picture no such time', async () => {
        const user = userEvent.setup();
        show();
        await openStep(user, 4);
        const region = card('Documents');

        expect(region).toHaveTextContent(
            'You can open this file until 16/01/2027 12:00 pm.',
        );
        expect(
            within(region).getByRole('link', { name: /degree\.pdf/ }),
        ).toHaveAttribute(
            'href',
            '/console/files/credential/file-1?signature=aa',
        );
        expect(region.textContent?.match(/You can open/g)).toHaveLength(1);
        expect(region).toHaveTextContent('BMDC registration');
    });

    it('sends a new document with its type, number and day', async () => {
        const user = userEvent.setup();
        show();
        await openStep(user, 4);
        const adding = card('Add a document');
        await user.selectOptions(
            within(adding).getByRole('combobox'),
            'bmdc_registration',
        );
        await user.type(
            within(adding).getByRole('textbox', { name: /Number/ }),
            'SAMPLE-771',
        );
        await user.type(
            within(adding).getByRole('textbox', { name: /Date of issue/ }),
            '01/06/2010',
        );
        const file = new File(['%PDF-1.7'], 'a.pdf', {
            type: 'application/pdf',
        });
        pick(inputsOf(adding)[0], file);

        await waitFor(() => expect(post).toHaveBeenCalledOnce());
        expect(post.mock.lastCall?.slice(0, 2)).toEqual([
            '/console/application/credentials',
            {
                type: 'bmdc_registration',
                number: 'SAMPLE-771',
                issued_on: '2010-06-01',
                files: [file],
            },
        ]);
        expect(optionsOf(post.mock.lastCall).forceFormData).toBe(true);
    });

    it('never asks for the number of an NID and shows why a file was refused', async () => {
        const user = userEvent.setup();
        show();
        await openStep(user, 4);
        const adding = card('Add a document');
        await user.selectOptions(within(adding).getByRole('combobox'), 'nid');
        expect(
            within(adding).queryByRole('textbox', { name: /Number/ }),
        ).not.toBeInTheDocument();
        pick(
            inputsOf(adding)[0],
            new File(['%PDF-1.7'], 'a.pdf', { type: 'application/pdf' }),
        );
        await waitFor(() => expect(post).toHaveBeenCalledOnce());
        answer(post, { files: 'This PDF is locked.' });

        await waitFor(() =>
            expect(adding).toHaveTextContent('This PDF is locked.'),
        );
    });

    it('adds the next photo to the document it belongs to, up to four', async () => {
        const user = userEvent.setup();
        const picture = nidPictures.files[0];
        const { rerender } = show({ credentials: [nidPictures] });
        await openStep(user, 4);
        const file = new File(['x'], 'back.jpg', { type: 'image/jpeg' });
        pick(inputsOf(card('Documents'))[0], file);

        await waitFor(() => expect(post).toHaveBeenCalledOnce());
        expect(post.mock.lastCall?.[1]).toEqual({
            type: 'nid',
            credential_id: 'cred-2',
            files: [file],
        });

        rerender(
            <ApplicationForm
                {...formProps}
                credentials={[
                    { ...nidPictures, files: Array(4).fill(picture) },
                ]}
            />,
        );
        expect(card('Documents')).not.toHaveTextContent('next photo');
    });

    it('asks before it takes a document out', async () => {
        const user = userEvent.setup();
        show();
        await openStep(user, 4);
        await user.click(
            screen.getByRole('button', { name: 'Remove National ID' }),
        );
        expect(remove).not.toHaveBeenCalled();
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Remove',
            }),
        );

        expect(remove.mock.lastCall?.[0]).toBe(
            '/console/application/credentials/cred-2',
        );
    });
});

describe('the last step', () => {
    it('names what is missing and leads there', async () => {
        const user = userEvent.setup();
        show();
        await openStep(user, 5);
        const region = card('Check and send');
        expect(region).toHaveTextContent(
            'Add this document: BMDC registration.',
        );
        await user.click(
            within(region).getByRole('button', { name: 'Open: Documents' }),
        );

        expect(card('Documents')).toBeVisible();
    });

    it('sends the tick, the version and a new key for every press', async () => {
        const user = userEvent.setup();
        show({ missingDocuments: [] });
        await openStep(user, 5);
        await user.click(
            screen.getByRole('button', { name: 'Send application' }),
        );
        const first = post.mock.lastCall;
        answer(post, { consent: 'Tick the box.' });
        await user.click(screen.getByRole('checkbox', { name: /I agree/ }));
        await user.click(
            screen.getByRole('button', { name: 'Send application' }),
        );
        const second = post.mock.lastCall;
        const key = (call: unknown[] | undefined) =>
            optionsOf(call).headers?.['Idempotency-Key'];

        expect(first?.[1]).toEqual({ consent: false, consent_version: 1 });
        expect(second?.slice(0, 2)).toEqual([
            '/console/application/submit',
            { consent: true, consent_version: 1 },
        ]);
        expect(key(first)).toMatch(/^[0-9a-f-]{36}$/);
        expect(key(second)).not.toBe(key(first));
    });

    it('sends the same key again while no answer has come, and a new one after an answer', async () => {
        const user = userEvent.setup();
        show({ missingDocuments: [] });
        await openStep(user, 5);
        await user.click(screen.getByRole('checkbox', { name: /I agree/ }));
        const send = async () => {
            await user.click(
                screen.getByRole('button', { name: 'Send application' }),
            );

            return optionsOf(post.mock.lastCall).headers?.['Idempotency-Key'];
        };
        const first = await send();
        // The line broke: the visit is over without an answer.
        act(() => optionsOf(post.mock.lastCall).onFinish?.());
        const second = await send();
        answer(post, { form: 'Not now.' });
        const third = await send();

        expect(second).toBe(first);
        expect(third).not.toBe(first);
    });

    it('opens the page as it is now when the server answers with an answer it had kept', async () => {
        const user = userEvent.setup();
        const visit = vi.fn();
        Object.assign(router, { visit });
        show({ missingDocuments: [] });
        await openStep(user, 5);
        await user.click(screen.getByRole('checkbox', { name: /I agree/ }));
        await user.click(
            screen.getByRole('button', { name: 'Send application' }),
        );
        const { onHttpException } = optionsOf(post.mock.lastCall);

        expect(
            onHttpException?.({
                status: 303,
                headers: { 'idempotent-replayed': 'true' },
            }),
        ).toBe(false);
        act(() => optionsOf(post.mock.lastCall).onFinish?.());
        expect(visit).toHaveBeenCalledWith(
            window.location.pathname,
            expect.anything(),
        );
        expect(onHttpException?.({ status: 500, headers: {} })).not.toBe(false);
    });

    it('keeps the key until the page that must tell has come, and after a page that was open too long', async () => {
        const user = userEvent.setup();
        const visit = vi.fn();
        Object.assign(router, { visit });
        show({ missingDocuments: [] });
        await openStep(user, 5);
        await user.click(screen.getByRole('checkbox', { name: /I agree/ }));
        const send = async () => {
            await user.click(
                screen.getByRole('button', { name: 'Send application' }),
            );

            return optionsOf(post.mock.lastCall).headers?.['Idempotency-Key'];
        };
        const first = await send();
        answer(post, { expired: '' });
        const second = await send();
        // The kept answer came, the page after it did not.
        act(() => {
            const options = optionsOf(post.mock.lastCall);
            options.onHttpException?.({
                status: 303,
                headers: { 'Idempotent-Replayed': 'true' },
            });
            options.onFinish?.();
        });
        const third = await send();
        const opened = visit.mock.lastCall![1] as {
            onSuccess: (page: { component: string }) => void;
        };
        act(() => opened.onSuccess({ component: 'test' }));
        const fourth = await send();

        expect(second).toBe(first);
        expect(third).toBe(first);
        expect(fourth).not.toBe(first);
    });

    it('takes a new key when the words changed, though no answer has come', async () => {
        const user = userEvent.setup();
        show({ missingDocuments: [] });
        await openStep(user, 5);
        const send = async () => {
            await user.click(
                screen.getByRole('button', { name: 'Send application' }),
            );
            const { headers } = optionsOf(post.mock.lastCall);
            // The line broke.
            act(() => optionsOf(post.mock.lastCall).onFinish?.());

            return headers?.['Idempotency-Key'];
        };
        const first = await send();
        await user.click(screen.getByRole('checkbox', { name: /I agree/ }));
        const ticked = await send();

        expect(ticked).not.toBe(first);
        expect(await send()).toBe(ticked);
    });

    it('is not stuck when the server knows the key with other words', async () => {
        const user = userEvent.setup();
        const visit = vi.fn();
        Object.assign(router, { visit });
        show({ missingDocuments: [] });
        await openStep(user, 5);
        await user.click(screen.getByRole('checkbox', { name: /I agree/ }));
        await user.click(
            screen.getByRole('button', { name: 'Send application' }),
        );
        const first = optionsOf(post.mock.lastCall);
        act(() => {
            // No raw answer on the screen: the page is opened as it is now.
            expect(
                first.onHttpException?.({
                    status: 409,
                    headers: {},
                    data: { code: 'idempotency_key_reused' },
                }),
            ).toBe(false);
            first.onFinish?.();
        });
        const opened = visit.mock.lastCall![1] as {
            onSuccess: (page: { component: string }) => void;
        };
        act(() => opened.onSuccess({ component: 'test' }));
        expect(screen.getByText(/^This did not go through\./)).toBeVisible();

        await user.click(
            screen.getByRole('button', { name: 'Send application' }),
        );
        expect(
            optionsOf(post.mock.lastCall).headers?.['Idempotency-Key'],
        ).not.toBe(first.headers?.['Idempotency-Key']);
    });

    it('starts a newer text without the tick', async () => {
        const user = userEvent.setup();
        const { rerender } = show({ missingDocuments: [] });
        await openStep(user, 5);
        await user.click(screen.getByRole('checkbox', { name: /I agree/ }));
        rerender(
            <ApplicationForm
                {...formProps}
                missingDocuments={[]}
                consent={{ ...formProps.consent, version: 2 }}
            />,
        );

        expect(
            screen.getByRole('checkbox', { name: /I agree/ }),
        ).not.toBeChecked();
    });

    it('shows the fee offers only when there is a page for them', async () => {
        const user = userEvent.setup();
        const { rerender } = show();
        await openStep(user, 5);
        expect(
            screen.queryByRole('link', { name: 'Open fee offers' }),
        ).not.toBeInTheDocument();
        rerender(
            <ApplicationForm
                {...formProps}
                actions={{
                    ...formProps.actions,
                    feeOffers: '/console/fee-offers',
                }}
            />,
        );
        expect(
            screen.getByRole('link', { name: 'Open fee offers' }),
        ).toHaveAttribute('href', '/console/fee-offers');
    });
});

it('shows what the reviewer asked for and the day an untouched draft goes', () => {
    show({
        status: 'changes_requested',
        reviewerMessage: 'Please send the back side.',
    });

    expect(screen.getByText('Please send the back side.')).toBeVisible();
    expect(screen.getByText(/erased on 14\/02\/2027/)).toBeVisible();
});
