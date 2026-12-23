// PA-98 "I lost my old number" (guest page, plan-WP-08 decision 37): three steps on one page.
// The new number is proven first (number, then the 6-digit code), then the form asks the old number,
// name, birth date and one photo, sent as multipart. The answer is one sentence for everyone.
// Every POST goes to the URL from the props; the code and the numbers are kept in no store, URL or
// title. Each step in both languages and both looks.
import { router } from '@inertiajs/react';
import { act, fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { looks, useLooks, wear } from '@/kit/test/accounts';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import type { LostNumberPageProps } from '@/types/accounts-pages';
import LostNumber from './lost-number';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const props: LostNumberPageProps = {
    step: 'number',
    newPhoneMasked: null,
    codeLength: 6,
    resendAfterSeconds: 0,
    maxUploadMb: 10,
    evidenceKinds: ['nid_photo', 'birth_certificate'],
    problem: null,
    devMessagesUrl: null,
    actions: {
        sendCode: '/app/lost-number/code',
        verifyCode: '/app/lost-number/verify',
        submit: '/app/lost-number',
        changeNumber: '/app/lost-number/restart',
        signIn: '/app/sign-in',
    },
};

const atCode = { step: 'code', newPhoneMasked: '*******678' } as const;
const atForm = { step: 'form', newPhoneMasked: '*******678' } as const;
const atDone = { step: 'done', newPhoneMasked: '*******678' } as const;

function photo(name = 'nid.jpg', type = 'image/jpeg'): File {
    return new File(['x'], name, { type });
}

function pickInto(container: HTMLElement, file: File) {
    const input = container.querySelector('input[type="file"]');

    if (!input) {
        throw new Error('no file input');
    }

    fireEvent.change(input, { target: { files: [file] } });
}

/** Types the new number on the number step and moves the same page to the code step. */
async function proveNumber() {
    const user = userEvent.setup();
    const view = renderKit(<LostNumber {...props} />);

    await user.type(
        screen.getByRole('textbox', { name: /Your new number/ }),
        '01712345678',
    );
    await user.click(screen.getByRole('button', { name: 'Send code' }));
    view.rerender(<LostNumber {...props} {...atCode} />);

    return { user, view };
}

/** The step the Stepper marks as current ("Step 2 of 3: Code"). */
function currentStep(): Element | null {
    return document.querySelector('[aria-current="step"]');
}

function numberField(container: HTMLElement): HTMLInputElement {
    const field = container.querySelector<HTMLInputElement>('#phone');

    if (!field) {
        throw new Error('no number field');
    }

    return field;
}

useLooks();

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps({});
});

describe.each(looks)('lost number, %s, %s', (locale, theme) => {
    it.each(['number', 'code', 'form', 'done'] as const)(
        '%s step: one h1, no axe violation',
        async (step) => {
            wear(theme);

            const { container } = renderKit(
                <LostNumber
                    {...props}
                    step={step}
                    newPhoneMasked={step === 'number' ? null : '*******678'}
                />,
                { locale },
            );

            expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(
                1,
            );
            await expectNoAxeViolations(container);
        },
    );

    it('the code step after the number was sent: the code boxes, no axe violation', async () => {
        wear(theme);

        const user = userEvent.setup();
        const view = renderKit(<LostNumber {...props} />, { locale });
        const field = numberField(view.container);

        await user.type(field, '01712345678');

        if (!field.form) {
            throw new Error('the number field is in no form');
        }

        fireEvent.submit(field.form);
        view.rerender(<LostNumber {...props} {...atCode} />);

        expect(view.container.querySelector('#code')).not.toBeNull();
        await expectNoAxeViolations(view.container);
    });
});

describe('lost number, the number step', () => {
    it('names the page and asks for the NEW number', () => {
        renderKit(<LostNumber {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(
            'I lost my old number',
        );
        expect(
            screen.getByRole('textbox', { name: /Your new number/ }),
        ).toBeVisible();
        expect(
            screen.getByRole('group', { name: 'I lost my old number' }),
        ).toBeInTheDocument();
        expect(currentStep()).toHaveTextContent('Step 1 of 3: New number');
    });

    it('sends the new number to the URL from the props', async () => {
        const user = userEvent.setup();
        renderKit(<LostNumber {...props} />);

        await user.type(
            screen.getByRole('textbox', { name: /Your new number/ }),
            '01712345678',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/app/lost-number/code',
            { phone: '+8801712345678' },
            expect.any(Object),
        );
    });

    it('sends nothing for a number that is not a mobile number, and says so at the field', async () => {
        const user = userEvent.setup();
        renderKit(<LostNumber {...props} />);

        await user.type(
            screen.getByRole('textbox', { name: /Your new number/ }),
            '0171',
        );
        await user.click(screen.getByRole('button', { name: 'Send code' }));

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByRole('textbox', { name: /Your new number/ }),
        ).toHaveAttribute('aria-invalid', 'true');
    });

    it('shows the refusal of the number as the server sent it', () => {
        setPageProps({
            errors: {
                phone: 'This number cannot be used for a move. Contact support.',
            },
        });
        renderKit(<LostNumber {...props} />);

        expect(
            screen.getAllByText(
                'This number cannot be used for a move. Contact support.',
            ).length,
        ).toBeGreaterThan(0);
        expect(
            screen.getByRole('textbox', { name: /Your new number/ }),
        ).toHaveAttribute('aria-invalid', 'true');
    });

    it('shows a page problem with its minutes', () => {
        renderKit(
            <LostNumber
                {...props}
                problem={{ code: 'too_many_attempts', minutes: 5 }}
            />,
        );

        expect(
            screen.getByText('Too many tries. Try again in 5 minutes.'),
        ).toBeVisible();
    });

    it('saving: the button is busy while the request runs', async () => {
        const user = userEvent.setup();
        renderKit(<LostNumber {...props} />);

        await user.type(
            screen.getByRole('textbox', { name: /Your new number/ }),
            '01712345678',
        );
        const button = screen.getByRole('button', { name: 'Send code' });
        await user.click(button);

        const options = post.mock.calls[0]?.[2];
        act(() => {
            options?.onStart?.({} as never);
        });

        expect(button).toHaveAttribute('aria-busy', 'true');
        await user.click(button);
        expect(post).toHaveBeenCalledTimes(1);
    });
});

describe('lost number, the code step', () => {
    it('says where the code went, with the masked number only', async () => {
        await proveNumber();

        const status = screen.getByText(/We sent a code to/);

        expect(status).toHaveTextContent('*******678');
        expect(status.closest('[role="status"]')).not.toBeNull();
        expect(screen.queryByText(/01712345678/)).toBeNull();
        expect(currentStep()).toHaveTextContent('Step 2 of 3: Code');
    });

    it('sends the number and the code together', async () => {
        const { user } = await proveNumber();

        post.mockClear();
        await user.type(
            screen.getByRole('textbox', { name: /Enter the 6-digit code/ }),
            '135790',
        );

        expect(post).toHaveBeenCalledWith(
            '/app/lost-number/verify',
            { phone: '+8801712345678', code: '135790' },
            expect.any(Object),
        );
    });

    it('shows a wrong code at the boxes', async () => {
        const { view } = await proveNumber();

        setPageProps({
            errors: { code: 'This code is wrong or has expired.' },
        });
        view.rerender(<LostNumber {...props} {...atCode} />);

        expect(
            screen.getAllByText('This code is wrong or has expired.').length,
        ).toBeGreaterThan(0);
    });

    it('shows a wrong code of the code check at the boxes, with the tries left', async () => {
        const { view } = await proveNumber();

        view.rerender(
            <LostNumber
                {...props}
                {...atCode}
                problem={{ code: 'code_invalid', triesLeft: 2 }}
            />,
        );

        expect(
            screen.getByRole('textbox', { name: /Enter the 6-digit code/ }),
        ).toHaveAttribute('aria-invalid', 'true');
        expect(screen.getAllByText(/2 tries left/).length).toBeGreaterThan(0);
    });

    it('"Resend code" asks for a new code for the same number', async () => {
        const { user } = await proveNumber();

        post.mockClear();
        await user.click(screen.getByRole('button', { name: 'Resend code' }));

        expect(post).toHaveBeenCalledWith(
            '/app/lost-number/code',
            { phone: '+8801712345678' },
            expect.any(Object),
        );
    });

    it('"Change number" goes back to the number step through the URL from the props', async () => {
        const { user } = await proveNumber();

        post.mockClear();
        await user.click(screen.getByRole('button', { name: 'Change number' }));

        expect(post).toHaveBeenCalledWith(
            '/app/lost-number/restart',
            {},
            expect.any(Object),
        );
    });

    it('shows the message log link on a developer PC only', async () => {
        const { view } = await proveNumber();

        expect(
            screen.queryByRole('link', { name: /Open the message log/ }),
        ).toBeNull();
        view.rerender(
            <LostNumber
                {...props}
                {...atCode}
                devMessagesUrl="/dev/messages"
            />,
        );
        expect(
            screen.getByRole('link', { name: /Open the message log/ }),
        ).toHaveAttribute('href', '/dev/messages');
    });

    it('opened without the typed number (a reload): asks for the number again, sends no code check', async () => {
        const user = userEvent.setup();
        renderKit(<LostNumber {...props} {...atCode} />);

        expect(
            screen.queryByRole('textbox', { name: /Enter the 6-digit code/ }),
        ).toBeNull();
        expect(
            screen.getByText('Type your new number again to get a code.'),
        ).toBeVisible();
        await user.click(screen.getByRole('button', { name: 'Change number' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post).toHaveBeenCalledWith(
            '/app/lost-number/restart',
            {},
            expect.any(Object),
        );
    });

    it('keeps the number and the code out of the title, the URL and every store', async () => {
        const title = document.title;
        const { user } = await proveNumber();

        await user.type(
            screen.getByRole('textbox', { name: /Enter the 6-digit code/ }),
            '135790',
        );

        const kept = JSON.stringify([
            Object.entries(window.localStorage),
            Object.entries(window.sessionStorage),
            document.cookie,
            window.location.href,
        ]);

        expect(document.title).toBe(title);
        expect(kept).not.toContain('135790');
        expect(kept).not.toContain('1712345678');
    });
});

describe('lost number, the form step', () => {
    async function fill(container: HTMLElement) {
        const user = userEvent.setup();

        await user.type(
            screen.getByRole('textbox', { name: /Your old number/ }),
            '01812345678',
        );
        await user.type(
            screen.getByRole('textbox', { name: /Full name/ }),
            ' Rahima Begum ',
        );
        await user.type(
            screen.getByRole('textbox', { name: /Date of birth/ }),
            '15/01/1990',
        );
        await user.click(
            screen.getByRole('radio', { name: 'National ID card (NID)' }),
        );
        pickInto(container, photo());
        await screen.findByText(/Uploaded/);

        return user;
    }

    it('shows the proven number masked and is step 3 of 3', () => {
        renderKit(<LostNumber {...props} {...atForm} />);

        expect(screen.getByText('*******678')).toBeVisible();
        expect(currentStep()).toHaveTextContent('Step 3 of 3: Your details');
    });

    it('takes JPEG and PNG photos only', async () => {
        const { container } = renderKit(<LostNumber {...props} {...atForm} />);

        expect(container.querySelector('input[type="file"]')).toHaveAttribute(
            'accept',
            'image/jpeg,image/png',
        );
        expect(
            screen.getByText(
                'JPG or PNG photo, up to 10 MB. A PDF cannot be used.',
            ),
        ).toBeVisible();

        pickInto(container, photo('nid.pdf', 'application/pdf'));

        expect(
            await screen.findByText(/This file type cannot be added/),
        ).toBeVisible();
    });

    it('sends old number, name, birth date as DD/MM/YYYY, the kind and the photo as multipart', async () => {
        const { container } = renderKit(<LostNumber {...props} {...atForm} />);
        const user = await fill(container);

        expect(
            screen.getByText(
                'The photo is ready. Press "Send request" to send it.',
            ),
        ).toBeVisible();
        await user.click(screen.getByRole('button', { name: 'Send request' }));

        expect(post).toHaveBeenCalledTimes(1);

        const [url, data, options] = post.mock.calls[0] ?? [];
        const sent = data as Record<string, unknown>;

        expect(url).toBe('/app/lost-number');
        expect(new Set(Object.keys(sent))).toEqual(
            new Set([
                'old_phone',
                'name',
                'birth_date',
                'evidence_kind',
                'evidence',
            ]),
        );
        expect(sent.old_phone).toBe('+8801812345678');
        expect(sent.name).toBe('Rahima Begum');
        expect(sent.birth_date).toBe('15/01/1990');
        expect(sent.evidence_kind).toBe('nid_photo');
        expect(sent.evidence).toBeInstanceOf(File);
        expect((sent.evidence as File).name).toBe('nid.jpg');
        expect(options).toEqual(
            expect.objectContaining({ forceFormData: true }),
        );
    });

    it('with one kind of photo offered it is chosen already', async () => {
        const { container } = renderKit(
            <LostNumber
                {...props}
                {...atForm}
                evidenceKinds={['birth_certificate']}
            />,
        );

        expect(
            screen.getByRole('radio', { name: 'Birth certificate' }),
        ).toBeChecked();
        expect(
            screen.queryByRole('radio', { name: 'National ID card (NID)' }),
        ).toBeNull();
        pickInto(container, photo('birth.png', 'image/png'));
        await screen.findByText(/Uploaded/);
    });

    it('an empty form sends nothing and lists what is missing', async () => {
        const user = userEvent.setup();
        renderKit(<LostNumber {...props} {...atForm} />);

        await user.click(screen.getByRole('button', { name: 'Send request' }));

        expect(post).not.toHaveBeenCalled();

        const summary = screen.getByRole('alert', {
            name: 'There are 5 problems on this page',
        });

        expect(summary).toHaveFocus();
        expect(summary).toHaveTextContent('Type your name.');
        expect(summary).toHaveTextContent('Type your date of birth.');
        expect(summary).toHaveTextContent('Choose one.');
        expect(summary).toHaveTextContent(
            'Add a photo of the NID or the birth certificate.',
        );
    });

    it('a removed photo is not sent', async () => {
        const { container } = renderKit(<LostNumber {...props} {...atForm} />);
        const user = await fill(container);

        await user.click(
            screen.getByRole('button', { name: /Remove nid.jpg/ }),
        );
        await user.click(screen.getByRole('button', { name: 'Send request' }));

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getAllByText(
                'Add a photo of the NID or the birth certificate.',
            ).length,
        ).toBeGreaterThan(0);
    });

    // A refused photo starts the page over at step 1: the words stay, a link to nowhere does not.
    it('links a refusal only to a field of the step on the screen', () => {
        setPageProps({
            errors: {
                evidence: 'Send a JPEG or PNG photo. A PDF cannot be used.',
            },
        });

        const view = renderKit(<LostNumber {...props} {...atForm} />);

        expect(
            screen.getByRole('link', {
                name: 'Send a JPEG or PNG photo. A PDF cannot be used.',
            }),
        ).toHaveAttribute('href', '#evidence');
        view.unmount();

        renderKit(<LostNumber {...props} />);

        expect(
            screen.getByText('Send a JPEG or PNG photo. A PDF cannot be used.'),
        ).toBeVisible();
        expect(
            screen.queryByRole('link', {
                name: 'Send a JPEG or PNG photo. A PDF cannot be used.',
            }),
        ).toBeNull();
    });

    // The single-use ticket is spent, so the server starts over: the page says why.
    it.each([
        [
            'en',
            'Your request was not sent. Start again: type your new number and we will send a new code.',
        ],
        [
            'bn',
            'আপনার অনুরোধ পাঠানো হয়নি। আবার শুরু করুন: আপনার নতুন নম্বরটি লিখুন, আমরা নতুন একটি কোড পাঠাব।',
        ],
    ] as const)(
        'after a refused photo the number step says why it is back, %s',
        (locale, words) => {
            const fresh = renderKit(<LostNumber {...props} />, { locale });

            expect(screen.queryByText(words)).toBeNull();
            fresh.unmount();

            setPageProps({
                errors: {
                    evidence: 'Send a JPEG or PNG photo. A PDF cannot be used.',
                },
            });
            renderKit(<LostNumber {...props} />, { locale });

            expect(screen.getByText(words)).toBeVisible();
        },
    );

    it.each([
        ['en', 'We check every request. It takes at least one day.'],
        ['bn', 'আমরা প্রতিটি অনুরোধ যাচাই করি। এতে অন্তত এক দিন লাগে।'],
    ] as const)(
        'after sending: says that it takes at least a day, %s',
        (locale, words) => {
            renderKit(<LostNumber {...props} step="done" />, { locale });

            expect(screen.getByText(words)).toBeVisible();
        },
    );

    it('shows the refusals of the server at their fields and for the whole form', () => {
        setPageProps({
            errors: {
                evidence: 'Send a JPEG or PNG photo. A PDF cannot be used.',
                form: 'This number cannot be used for a move. Contact support.',
            },
        });
        renderKit(<LostNumber {...props} {...atForm} />);

        expect(
            screen.getAllByText(
                'Send a JPEG or PNG photo. A PDF cannot be used.',
            ).length,
        ).toBeGreaterThan(0);

        const refusal = screen
            .getAllByText(
                'This number cannot be used for a move. Contact support.',
            )
            .map((node) => node.closest('[role="alert"]'))
            .filter(Boolean);

        expect(refusal.length).toBeGreaterThan(0);
    });

    it('saving: the button is busy while the request runs', async () => {
        const { container } = renderKit(<LostNumber {...props} {...atForm} />);
        const user = await fill(container);

        const button = screen.getByRole('button', { name: 'Send request' });
        await user.click(button);

        const options = post.mock.calls[0]?.[2];
        act(() => {
            options?.onStart?.({} as never);
        });

        expect(button).toHaveAttribute('aria-busy', 'true');
        await user.click(button);
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('keeps the old number out of the title, the URL and every store', async () => {
        const title = document.title;
        const { container } = renderKit(<LostNumber {...props} {...atForm} />);

        await fill(container);

        const kept = JSON.stringify([
            Object.entries(window.localStorage),
            Object.entries(window.sessionStorage),
            document.cookie,
            window.location.href,
        ]);

        expect(document.title).toBe(title);
        expect(kept).not.toContain('1812345678');
    });
});

describe('lost number, the done step', () => {
    it('gives the one answer and the way to sign in, with no form left', () => {
        renderKit(<LostNumber {...props} {...atDone} />);

        const answer = screen.getByText(
            'Request received. Support will contact you on the new number.',
        );

        expect(answer.closest('[role="status"]')).not.toBeNull();
        expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute(
            'href',
            '/app/sign-in',
        );
        expect(
            within(screen.getByRole('main')).queryByRole('textbox'),
        ).toBeNull();
        expect(
            screen.queryByRole('group', { name: 'I lost my old number' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Send request' }),
        ).toBeNull();
    });
});
