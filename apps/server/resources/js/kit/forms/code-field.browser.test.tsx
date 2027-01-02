// A code or PIN typed over a refused one, with the real caret of a real browser on a phone of 360 px (finding 41 of the walk, 2 Jan
// 2027): wherever the finger lands in the full field, what is typed is what is sent. And the sign-in itself, code and PIN.
import { router } from '@inertiajs/react';
import { act, useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { page, userEvent } from 'vite-plus/test/browser/context';
import { SecondStepScreen, SignInScreen } from '@/kit/auth/code-step';
import { renderKitPage } from '@/kit/test/browser-pages';
import { playVisit } from '@/kit/test/visit-events';
import type { SignInPageProps } from '@/types/auth-pages';
import { OtpInput, PinInput } from './otp-input';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

type Problem = SignInPageProps['problem'];

const box = () =>
    document.querySelector<HTMLInputElement>('input[data-input-otp]')!;

beforeEach(async () => {
    vi.clearAllMocks();
    await page.viewport(360, 640);
});

describe.each([
    ['OtpInput', OtpInput],
    ['PinInput', PinInput],
] as const)('%s on a phone', (_name, Field) => {
    function Full() {
        const [value, setValue] = useState('999992');

        return (
            <>
                <label htmlFor="code">Code</label>
                <Field id="code" length={6} value={value} onChange={setValue} />
                <input aria-label="Message" defaultValue="Code: 274913" />
            </>
        );
    }

    it.each([0.02, 0.3, 0.6, 0.98])(
        'a tap at %s of its width, twice, then six digits',
        async (part) => {
            await renderKitPage(<Full />);
            const { width, height } = box().getBoundingClientRect();
            const position = { x: width * part, y: height / 2 };

            // The second tap finds the cursor there already, and puts it on one digit.
            await userEvent.click(box(), { position });
            await userEvent.click(box(), { position });
            await userEvent.keyboard('274913');

            expect(box().value).toBe('274913');
        },
    );

    it('a code pasted over the old one', async () => {
        await renderKitPage(<Full />);
        const message = page.getByLabelText('Message');
        await userEvent.click(message);
        await userEvent.keyboard('{ControlOrMeta>}a{/ControlOrMeta}');
        await userEvent.copy();

        await userEvent.click(box());
        await userEvent.paste();

        expect(box().value).toBe('274913');
    });

    it('one digit taken back with the backspace key', async () => {
        await renderKitPage(<Full />);
        await userEvent.click(box());
        await userEvent.keyboard('{Backspace}7');

        expect(box().value).toBe('999997');
    });
});

describe.each(['bn', 'en'] as const)(
    'the sign-in of a patient, %s',
    (locale) => {
        const signIn = (problem: Problem) => (
            <SignInScreen
                surface="patient_web"
                step="code"
                phoneMasked="*******678"
                codeLength={6}
                resendAfterSeconds={0}
                codeValidMinutes={5}
                devMessagesUrl={null}
                accounts={null}
                notice={null}
                problem={problem}
                actions={{
                    sendCode: '/c',
                    verifyCode: '/v',
                    changeNumber: '/n',
                    chooseAccount: null,
                    forgotPin: '/f',
                }}
            />
        );
        const pin = (problem: Problem) => (
            <SecondStepScreen
                surface="patient_web"
                method="pin"
                recoveryAllowed={false}
                phoneMasked="*******678"
                state="ready"
                problem={problem}
                actions={{ submit: '/s', forgotPin: null, cancel: '/x' }}
            />
        );

        it.each([
            ['the code', signIn, 'code_invalid', '', { code: '274913' }],
            ['the PIN', pin, 'pin_invalid', '{Enter}', { pin: '274913' }],
        ] as const)(
            '%s: wrong, refused, typed again',
            async (_what, ui, code, send, sent) => {
                let show: (problem: Problem) => void = () => undefined;
                function Page() {
                    const [problem, setProblem] = useState<Problem>(null);
                    show = setProblem;

                    return ui(problem);
                }
                await renderKitPage(<Page />, { locale });
                await userEvent.click(box());
                await userEvent.keyboard(`999992${send}`);
                expect(post).toHaveBeenCalledTimes(1);

                const problem = { code, minutes: null, triesLeft: 3 };
                await act(async () =>
                    playVisit({
                        props: { problem },
                        inBetween: () => show(problem),
                    }),
                );
                await vi.waitFor(() => expect(box().value).toBe(''));
                expect(document.activeElement).toBe(box());

                await userEvent.click(box());
                await userEvent.keyboard(`274913${send}`);
                expect(post).toHaveBeenCalledTimes(2);
                expect(post.mock.calls[1]?.[1]).toEqual(sent);
            },
        );
    },
);
