// What somebody types is what is sent (finding 41 of the walk, 2 Jan 2027): a wrong code stood in the field, the right one was typed
// over it, and only its last digit arrived. In a PIN nobody can see that, the dots look alike.
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { playVisit } from '@/kit/test/visit-events';
import { FormField } from './form-field';
import { OtpInput, PinInput } from './otp-input';

const fields = [
    ['OtpInput', OtpInput],
    ['PinInput', PinInput],
] as const;

describe.each(fields)('%s: typing into a full field', (_name, Field) => {
    function Full({ onComplete }: { onComplete?: (value: string) => void }) {
        const [value, setValue] = useState('999992');

        return (
            <>
                <label htmlFor="code">Code</label>
                <Field
                    id="code"
                    length={6}
                    value={value}
                    onChange={setValue}
                    onComplete={onComplete}
                />
                <button type="button">Away</button>
            </>
        );
    }
    const field = () => screen.getByLabelText('Code');

    it.each([
        ['another first digit', '174913'],
        // The browser reports no change when a digit takes the place of the same digit.
        ['the digit that stood last', '274913'],
    ])('begins anew: %s', async (_what, typed) => {
        const user = userEvent.setup();
        const onComplete = vi.fn();
        renderKit(<Full onComplete={onComplete} />);

        await user.click(field());
        await user.keyboard(typed);

        expect(field()).toHaveValue(typed);
        expect(onComplete.mock.calls).toEqual([[typed]]);
    });

    it('begins anew also when the focus never left', async () => {
        const user = userEvent.setup();
        renderKit(<Full />);

        await user.click(field());
        await user.keyboard('111111');
        await user.keyboard('274913');

        expect(field()).toHaveValue('274913');
    });

    it('begins anew with Bangla digits', async () => {
        const user = userEvent.setup();
        renderKit(<Full />);

        await user.click(field());
        await user.keyboard('২৭৪৯১৩');

        expect(field()).toHaveValue('274913');
    });

    it('takes a code that is pasted over the old one, whole', async () => {
        const user = userEvent.setup();
        renderKit(<Full />);

        await user.click(field());
        await user.paste('Your code is 274913');

        expect(field()).toHaveValue('274913');
    });

    it('takes a code that the phone fills in at once over the old one', async () => {
        renderKit(<Full />);
        act(() => field().focus());

        act(() => {
            field().dispatchEvent(
                new InputEvent('beforeinput', {
                    inputType: 'insertText',
                    data: '274913',
                    bubbles: true,
                    cancelable: true,
                }),
            );
        });

        expect(field()).toHaveValue('274913');
    });

    it('keeps what stands there when words without a digit are pasted or typed', async () => {
        const user = userEvent.setup();
        renderKit(<Full />);

        await user.click(field());
        await user.keyboard('a');

        expect(field()).toHaveValue('999992');
    });

    it('still takes back the last digit with the backspace key', async () => {
        const user = userEvent.setup();
        renderKit(<Full />);

        await user.click(field());
        await user.keyboard('{Backspace}');
        expect(field()).toHaveValue('99999');

        await user.keyboard('7');
        expect(field()).toHaveValue('999997');
    });
});

/** A form as the sign-in has it: the server's word comes as `error`, the form sends what stands in the field. */
function Asking({
    Field,
    error,
    nameError,
    onSend,
}: {
    Field: typeof OtpInput | typeof PinInput;
    error?: string;
    nameError?: string;
    onSend: (value: string) => string | undefined;
}) {
    const [value, setValue] = useState('');
    const [own, setOwn] = useState<string>();

    return (
        <form
            noValidate
            onSubmit={(event) => {
                event.preventDefault();
                setOwn(onSend(value));
            }}
        >
            <FormField id="name" label="Name" error={nameError}>
                {(control) => <input {...control} />}
            </FormField>
            <FormField id="code" label="Code" error={own ?? error}>
                {(control) => (
                    <Field
                        {...control}
                        length={6}
                        value={value}
                        onChange={setValue}
                    />
                )}
            </FormField>
            <button type="submit">Send</button>
        </form>
    );
}

describe.each(fields)('%s: after a refusal', (_name, Field) => {
    const field = () => screen.getByLabelText('Code', { selector: 'input' });
    const send = () => screen.getByRole('button', { name: 'Send' });

    it('is empty, has the cursor, keeps the message and takes the next code whole', async () => {
        const user = userEvent.setup();
        const onSend = vi.fn(() => undefined);
        const { rerender } = renderKit(
            <Asking Field={Field} onSend={onSend} />,
        );
        const refuse = () =>
            act(() =>
                playVisit({
                    props: { errors: { code: 'This code is wrong' } },
                    inBetween: () =>
                        rerender(
                            <Asking
                                Field={Field}
                                onSend={onSend}
                                error="This code is wrong"
                            />,
                        ),
                }),
            );

        // Refused twice with the same words: the second time nothing on the page changes but the answer.
        for (const typed of ['000000', '999999']) {
            await user.click(field());
            await user.keyboard(typed);
            await user.click(send());
            expect(onSend).toHaveBeenLastCalledWith(typed);

            refuse();
            expect(field()).toHaveValue('');
            expect(field()).toHaveFocus();
            expect(field()).toHaveAccessibleDescription(/This code is wrong/);
        }

        await user.keyboard('274913');
        await user.click(send());
        expect(onSend).toHaveBeenLastCalledWith('274913');
    });

    it('says the message again when the cursor was there all the time', async () => {
        const user = userEvent.setup();
        const onSend = vi.fn(() => undefined);
        const view = renderKit(<Asking Field={Field} onSend={onSend} />);
        await user.click(field());
        await user.keyboard('000000{Enter}');

        act(() =>
            playVisit({
                props: { errors: { code: 'This code is wrong' } },
                inBetween: () =>
                    view.rerender(
                        <Asking
                            Field={Field}
                            onSend={onSend}
                            error="This code is wrong"
                        />,
                    ),
            }),
        );

        expect(field()).toHaveFocus();
        const said = view.container.querySelector('[aria-live="assertive"]');
        expect(said).toHaveTextContent('This code is wrong');
    });

    it('is emptied when the page itself says no before anything is sent', async () => {
        const user = userEvent.setup();
        const onSend = vi.fn(() => 'Too easy');
        renderKit(<Asking Field={Field} onSend={onSend} />);

        for (const typed of ['111111', '222222']) {
            await user.click(field());
            await user.keyboard(typed);
            await user.click(send());

            await vi.waitFor(() => expect(field()).toHaveValue(''));
            expect(field()).toHaveFocus();
            expect(field()).toHaveAccessibleDescription(/Too easy/);
        }
    });

    it('is emptied when the page comes back with a problem that is not of a field', async () => {
        const user = userEvent.setup();
        renderKit(<Asking Field={Field} onSend={() => undefined} />);
        await user.click(field());
        await user.keyboard('000000');
        await user.click(send());

        act(() => playVisit({ props: { problem: { code: 'code_expired' } } }));

        expect(field()).toHaveValue('');
        expect(field()).toHaveFocus();
    });

    it('keeps a code that is not whole yet: it is only to be finished', async () => {
        const user = userEvent.setup();
        renderKit(<Asking Field={Field} onSend={() => 'Six digits'} />);
        await user.click(field());
        await user.keyboard('2749');
        await user.click(send());

        await vi.waitFor(() => expect(field()).toHaveFocus());
        expect(field()).toHaveValue('2749');
        await user.keyboard('13');
        expect(field()).toHaveValue('274913');
    });

    it('leaves the cursor alone when a field before it is wrong too', async () => {
        const user = userEvent.setup();
        renderKit(
            <Asking
                Field={Field}
                onSend={() => 'Too easy'}
                nameError="Type your name"
            />,
        );
        await user.click(field());
        await user.keyboard('111111');
        await user.click(send());

        await vi.waitFor(() => expect(field()).toHaveValue(''));
        expect(send()).toHaveFocus();
    });

    it.each([
        [
            'asks for the second step first',
            { props: { problem: { code: 'step_up_required' } } },
        ],
        ['had no answer', { props: null }],
        ['was only a look at the page', { method: 'get' }],
    ])('keeps its code when the visit %s', async (_what, visit) => {
        const user = userEvent.setup();
        renderKit(<Asking Field={Field} onSend={() => undefined} />);
        await user.click(field());
        await user.keyboard('274913');

        act(() => playVisit(visit));

        expect(field()).toHaveValue('274913');
    });
});
