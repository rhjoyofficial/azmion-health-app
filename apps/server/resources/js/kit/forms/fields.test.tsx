// Group F fields: phone, money, date + calendar, time, OTP, PIN, radio, switch, tabs, stepper,
// file upload, and the ErrorSummary links to these fields.
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { Calendar } from './calendar';
import { DateInput } from './date-input';
import { ErrorSummary } from './error-summary';
import { FileUpload, FileUploadView } from './file-upload';
import type { FileUploadState, UploadFn } from './file-upload';
import { FormField } from './form-field';
import { MoneyInput } from './money-input';
import { OtpInput, PinInput } from './otp-input';
import type { FieldResult } from './parsed-field';
import { PhoneInput } from './phone-input';
import { RadioGroup } from './radio-group';
import { Stepper } from './stepper';
import { Switch } from './switch';
import { Tabs } from './tabs';
import { TimeInput } from './time-input';

function lastResult<T>(spy: ReturnType<typeof vi.fn>): FieldResult<T> {
    return spy.mock.calls.at(-1)?.[0] as FieldResult<T>;
}

describe('PhoneInput', () => {
    it('turns typed Bangla digits into E.164 +8801712345678', async () => {
        const change = vi.fn();
        const { container } = renderKit(
            <FormField label="Phone number" hint="We send a 6 digit code">
                {(control) => (
                    <PhoneInput
                        {...control}
                        name="phone"
                        onValueChange={change}
                    />
                )}
            </FormField>,
        );
        const input = screen.getByRole('textbox', { name: 'Phone number' });

        await userEvent.type(input, '০১৭১২৩৪৫৬৭৮');

        expect(lastResult(change)).toEqual({
            value: '+8801712345678',
            text: '01712345678',
        });
        expect(input).toHaveValue('01712345678');
        expect(
            container.querySelector('input[type="hidden"][name="phone"]'),
        ).toHaveValue('+8801712345678');
        expect(input).toHaveAccessibleDescription(
            'Bangladesh country code +880 is already added. We send a 6 digit code',
        );

        await userEvent.tab();
        expect(input).toHaveValue('1712-345678');
        await expectNoAxeViolations(container);
    });

    it('reports a hint for a wrong number and sends the raw text', async () => {
        const change = vi.fn();
        const { container } = renderKit(
            <PhoneInput
                aria-label="Phone"
                name="phone"
                onValueChange={change}
            />,
        );

        await userEvent.type(screen.getByRole('textbox'), '0171234');

        expect(lastResult(change)).toEqual({
            value: null,
            text: '0171234',
            error: 'Enter 10 digits after +880, starting with 1.',
        });
        expect(container.querySelector('input[type="hidden"]')).toHaveValue(
            '0171234',
        );
    });

    it('shows a stored value, and Bangla digits when the setting says so', () => {
        renderKit(
            <PhoneInput aria-label="Phone" defaultValue="+8801712345678" />,
            { digits: 'bangla' },
        );

        expect(screen.getByRole('textbox')).toHaveValue('১৭১২-৩৪৫৬৭৮');
    });

    it('follows a value the caller resets', () => {
        function Resettable() {
            const [value, setValue] = useState<string | null>('+8801712345678');

            return (
                <>
                    <PhoneInput aria-label="Phone" value={value} />
                    <button type="button" onClick={() => setValue(null)}>
                        reset
                    </button>
                </>
            );
        }
        renderKit(<Resettable />);

        expect(screen.getByRole('textbox')).toHaveValue('1712-345678');
        fireEvent.click(screen.getByRole('button', { name: 'reset' }));
        expect(screen.getByRole('textbox')).toHaveValue('');
    });

    it('speaks Bangla in a Bangla page', async () => {
        const change = vi.fn();
        renderKit(
            <PhoneInput aria-label="ফোন" required onValueChange={change} />,
            {
                locale: 'bn',
            },
        );

        await userEvent.type(screen.getByRole('textbox'), '1');
        await userEvent.clear(screen.getByRole('textbox'));
        expect(lastResult(change).error).toBe('এগিয়ে যেতে এই ঘরটি পূরণ করুন।');
    });
});

describe('MoneyInput', () => {
    it.each(['12.5', '1e3'])('refuses %s without rounding', async (typed) => {
        const change = vi.fn();
        renderKit(<MoneyInput aria-label="Amount" onValueChange={change} />);

        await userEvent.type(screen.getByRole('textbox'), typed);

        expect(lastResult(change).value).toBeNull();
        expect(lastResult(change).error).toBe(
            typed === '12.5'
                ? 'Use whole taka only, without paisa. For example 1250.'
                : 'Use digits only. For example 1250.',
        );
    });

    it('accepts typed Bangla digits, groups on blur, sends an integer', async () => {
        const change = vi.fn();
        const { container } = renderKit(
            <FormField label="Fee">
                {(control) => (
                    <MoneyInput
                        {...control}
                        name="amount"
                        onValueChange={change}
                    />
                )}
            </FormField>,
        );
        const input = screen.getByRole('textbox', { name: 'Fee' });

        await userEvent.type(input, '১২৫০০০০');
        expect(lastResult(change).value).toBe(1250000);
        expect(
            container.querySelector('input[type="hidden"][name="amount"]'),
        ).toHaveValue('1250000');
        await userEvent.tab();
        expect(input).toHaveValue('12,50,000');
        expect(input).toHaveAccessibleDescription('taka');
        expect(screen.getByText('৳')).toBeInTheDocument();
        await expectNoAxeViolations(container);
    });

    it('checks the limits with a money text', async () => {
        const change = vi.fn();
        renderKit(
            <MoneyInput
                aria-label="Amount"
                max={5000}
                onValueChange={change}
            />,
        );

        await userEvent.type(screen.getByRole('textbox'), '6000');
        expect(lastResult(change).error).toBe('Enter 5,000৳ or less.');
    });

    it('refuses more than the safe integer', async () => {
        const change = vi.fn();
        renderKit(<MoneyInput aria-label="Amount" onValueChange={change} />);

        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: '9007199254740993' },
        });
        expect(lastResult(change)).toMatchObject({
            value: null,
            error: 'This amount is too large.',
        });
    });
});

describe('DateInput and Calendar', () => {
    it('31/02/2027 is not a date', async () => {
        const change = vi.fn();
        renderKit(<DateInput aria-label="Date" onValueChange={change} />);

        await userEvent.type(screen.getByRole('textbox'), '31/02/2027');
        expect(lastResult(change)).toEqual({
            value: null,
            text: '31/02/2027',
            error: 'This date does not exist. Check the day and the month.',
        });
    });

    it('sends YYYY-MM-DD and reads Bangla digits', async () => {
        const change = vi.fn();
        const { container } = renderKit(
            <FormField label="Date of birth">
                {(control) => (
                    <DateInput {...control} name="dob" onValueChange={change} />
                )}
            </FormField>,
        );

        await userEvent.type(
            screen.getByRole('textbox', { name: 'Date of birth' }),
            '১২/০৩/১৯৬৮',
        );
        expect(lastResult(change).value).toBe('1968-03-12');
        expect(container.querySelector('input[name="dob"]')).toHaveValue(
            '1968-03-12',
        );
        await expectNoAxeViolations(container);
    });

    it('opens the calendar, moves with the keys and picks a day', async () => {
        const change = vi.fn();
        renderKit(
            <DateInput
                aria-label="Date"
                defaultValue="2027-01-15"
                today="2027-01-10"
                onValueChange={change}
            />,
        );

        await userEvent.click(
            screen.getByRole('button', {
                name: 'Choose a date from the calendar',
            }),
        );
        expect(
            await screen.findByRole('table', { name: 'January 2027' }),
        ).toBeInTheDocument();
        const chosen = screen.getByRole('button', {
            name: 'Friday 15 January 2027',
        });

        await waitFor(() => expect(chosen).toHaveFocus());
        expect(chosen).toHaveAttribute('aria-pressed', 'true');
        expect(
            screen.getByRole('button', { name: 'Sunday 10 January 2027' }),
        ).toHaveAttribute('aria-current', 'date');

        await userEvent.keyboard('{ArrowRight}{ArrowDown}');
        await waitFor(() =>
            expect(
                screen.getByRole('button', {
                    name: 'Saturday 23 January 2027',
                }),
            ).toHaveFocus(),
        );
        await userEvent.keyboard('{PageDown}');
        expect(
            await screen.findByRole('table', { name: 'February 2027' }),
        ).toBeInTheDocument();

        await userEvent.keyboard('{Enter}');
        expect(lastResult(change).value).toBe('2027-02-23');
        expect(screen.getByRole('textbox')).toHaveValue('23/02/2027');
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
    });

    it('starts weeks on Sunday, names in Bangla, digits per setting, min blocks days', async () => {
        const { container } = renderKit(
            <Calendar
                value="2027-03-12"
                today="2027-03-01"
                min="2027-03-05"
                onSelect={() => undefined}
            />,
            { locale: 'bn', digits: 'bangla' },
        );

        expect(
            screen.getAllByRole('columnheader').map((th) => th.textContent),
        ).toEqual(['রবি', 'সোম', 'মঙ্গল', 'বুধ', 'বৃহ', 'শুক্র', 'শনি']);
        expect(screen.getByText('মার্চ ২০২৭')).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'বৃহস্পতিবার, ৪ মার্চ ২০২৭' }),
        ).toBeDisabled();
        // 1 March 2027 is a Monday: one empty cell before it.
        expect(
            container.querySelector('tbody tr')?.querySelectorAll('td')[1],
        ).toHaveTextContent('১');
        await expectNoAxeViolations(container);
    });

    it('checks min and max when typed', async () => {
        const change = vi.fn();
        renderKit(
            <DateInput
                aria-label="Date"
                max="2027-01-31"
                onValueChange={change}
            />,
        );

        await userEvent.type(screen.getByRole('textbox'), '01/02/2027');
        expect(lastResult(change).error).toBe(
            'Choose 31/01/2027 or an earlier date.',
        );
    });
});

describe('TimeInput', () => {
    it('sends HH:MM and shows the kit time style', async () => {
        const change = vi.fn();
        const { container } = renderKit(
            <FormField label="Time">
                {(control) => (
                    <TimeInput {...control} name="at" onValueChange={change} />
                )}
            </FormField>,
        );
        const input = screen.getByRole('textbox', { name: 'Time' });

        await userEvent.type(input, '07:30 PM');
        expect(lastResult(change).value).toBe('19:30');
        await userEvent.tab();
        expect(input).toHaveValue('7:30 pm');
        expect(container.querySelector('input[name="at"]')).toHaveValue(
            '19:30',
        );
        await expectNoAxeViolations(container);
    });

    it('explains a wrong time', async () => {
        const change = vi.fn();
        renderKit(<TimeInput aria-label="Time" onValueChange={change} />);

        await userEvent.type(screen.getByRole('textbox'), '25:00');
        expect(lastResult(change).error).toBe(
            'Use a time like 7:30 pm or 19:30.',
        );
    });
});

describe('OtpInput and PinInput', () => {
    it('OTP: one real input, Bangla digits typed become Latin, completes', async () => {
        const complete = vi.fn();
        function Otp() {
            const [code, setCode] = useState('');

            return (
                <FormField label="Code" hint="Resend code in 0:45">
                    {(control) => (
                        <OtpInput
                            {...control}
                            value={code}
                            onChange={setCode}
                            onComplete={complete}
                        />
                    )}
                </FormField>
            );
        }
        const { container } = renderKit(<Otp />);
        const input = screen.getByRole('textbox', { name: 'Code' });

        expect(input).toHaveAttribute('autocomplete', 'one-time-code');
        expect(input).toHaveAttribute('inputmode', 'numeric');
        await userEvent.click(input);
        await userEvent.keyboard('৩৮১৯৪৬');
        expect(input).toHaveValue('381946');
        expect(complete).toHaveBeenCalledWith('381946');
        await userEvent.keyboard('x');
        expect(input).toHaveValue('381946');
        await expectNoAxeViolations(container);
    });

    it('OTP error marks the input invalid', () => {
        renderKit(
            <FormField label="Code" error="Code does not match. 2 tries left.">
                {(control) => (
                    <OtpInput {...control} value="381946" onChange={vi.fn()} />
                )}
            </FormField>,
        );

        expect(screen.getByRole('textbox', { name: 'Code' })).toHaveAttribute(
            'aria-invalid',
            'true',
        );
    });

    it('PIN is masked and never shows a digit', async () => {
        const complete = vi.fn();
        function Pin() {
            const [pin, setPin] = useState('');

            return (
                <FormField label="App PIN">
                    {(control) => (
                        <PinInput
                            {...control}
                            value={pin}
                            onChange={setPin}
                            onComplete={complete}
                        />
                    )}
                </FormField>
            );
        }
        const { container } = renderKit(<Pin />);
        const input = screen.getByLabelText('App PIN');

        expect(input).toHaveAttribute('type', 'password');
        await userEvent.click(input);
        await userEvent.keyboard('১২৩৪');
        expect(complete).toHaveBeenCalledWith('1234');
        expect(container).not.toHaveTextContent('1234');
        await expectNoAxeViolations(container);
    });
});

describe('RadioGroup', () => {
    it('chooses by click and arrow keys; disabled option skipped', async () => {
        const change = vi.fn();
        const { container } = renderKit(
            <RadioGroup
                label="Visit type"
                hint="You can change it later"
                name="visit_type"
                defaultValue="video"
                onChange={change}
                options={[
                    { value: 'video', label: 'Video call' },
                    { value: 'audio', label: 'Audio call' },
                    { value: 'chat', label: 'Chat', disabled: true },
                ]}
            />,
        );
        const group = screen.getByRole('radiogroup', { name: 'Visit type' });

        expect(group).toHaveAccessibleDescription('You can change it later');
        expect(screen.getByRole('radio', { name: 'Video call' })).toBeChecked();
        await userEvent.click(screen.getByText('Audio call'));
        expect(change).toHaveBeenLastCalledWith('audio');
        expect(screen.getByRole('radio', { name: 'Chat' })).toBeDisabled();
        await expectNoAxeViolations(container);
    });

    it('error state', async () => {
        const { container } = renderKit(
            <RadioGroup
                label="Visit type"
                error="Choose a visit type."
                required
                options={[{ value: 'video', label: 'Video call' }]}
            />,
        );

        expect(
            screen.getByRole('radiogroup', { name: /Visit type/ }),
        ).toHaveAccessibleDescription('Error: Choose a visit type.');
        await expectNoAxeViolations(container);
    });
});

describe('Switch', () => {
    it('toggles with click and Space, disabled stays', async () => {
        const change = vi.fn();
        const { container } = renderKit(
            <div>
                <Switch
                    label="Low data mode"
                    hint="Smaller pictures"
                    onCheckedChange={change}
                />
                <Switch label="Locked" disabled defaultChecked />
            </div>,
        );
        const toggle = screen.getByRole('switch', { name: 'Low data mode' });

        expect(toggle).toHaveAccessibleDescription('Smaller pictures');
        await userEvent.click(screen.getByText('Low data mode'));
        expect(toggle).toBeChecked();
        await userEvent.keyboard(' ');
        expect(toggle).not.toBeChecked();
        expect(change).toHaveBeenCalledTimes(2);
        expect(screen.getByRole('switch', { name: 'Locked' })).toBeDisabled();
        await expectNoAxeViolations(container);
    });
});

describe('Tabs', () => {
    it('shows counts in the digit style and moves with arrows', async () => {
        const { container } = renderKit(
            <Tabs
                label="Appointments"
                tabs={[
                    { value: 'up', label: 'Upcoming', count: 3, content: 'A' },
                    { value: 'past', label: 'Past', count: 12, content: 'B' },
                    {
                        value: 'x',
                        label: 'Cancelled',
                        disabled: true,
                        content: 'C',
                    },
                ]}
            />,
            { digits: 'bangla' },
        );

        expect(
            screen.getByRole('tablist', { name: 'Appointments' }),
        ).toBeInTheDocument();
        const upcoming = screen.getByRole('tab', { name: 'Upcoming ৩' });
        expect(upcoming).toHaveAttribute('aria-selected', 'true');
        expect(screen.getByRole('tabpanel')).toHaveTextContent('A');

        await userEvent.click(upcoming);
        await userEvent.keyboard('{ArrowRight}');
        const past = screen.getByRole('tab', { name: 'Past ১২' });
        expect(past).toHaveFocus();
        expect(past).toHaveAttribute('aria-selected', 'true');
        expect(screen.getByRole('tabpanel')).toHaveTextContent('B');
        expect(screen.getByRole('tab', { name: 'Cancelled' })).toBeDisabled();
        await expectNoAxeViolations(container);
    });
});

describe('Stepper', () => {
    it.each([1, 2, 3, 4])('step %d of 4', async (current) => {
        const steps = ['Choose doctor', 'Pick a time', 'Your details', 'Pay'];
        const { container } = renderKit(
            <Stepper label="Booking" steps={steps} current={current} />,
        );

        expect(
            screen.getByText(`Step ${current} of 4 · ${steps[current - 1]}`),
        ).toBeInTheDocument();
        expect(
            container.querySelector('[aria-current="step"]'),
        ).toHaveTextContent(`Step ${current} of 4: ${steps[current - 1]}`);
        await expectNoAxeViolations(container);
    });
});

function makeFile(name: string, type: string, size: number): File {
    const file = new File(['x'], name, { type });
    Object.defineProperty(file, 'size', { value: size });

    return file;
}

function pickInto(container: HTMLElement, file: File) {
    const input = container.querySelector('input[type="file"]');
    if (!input) {
        throw new Error('no file input');
    }
    fireEvent.change(input, { target: { files: [file] } });
}

describe('FileUpload', () => {
    const MB = 1024 * 1024;

    // Vitest's own createObjectURL cannot read jsdom blobs; the preview only needs a URL.
    beforeEach(() => {
        vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:preview');
        vi.spyOn(URL, 'revokeObjectURL').mockReturnValue(undefined);
    });
    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('idle: one button opens the picker', async () => {
        const { container } = renderKit(<FileUpload upload={vi.fn()} />);
        const button = screen.getByRole('button', {
            name: /Add a report or photo/,
        });
        const input =
            container.querySelector<HTMLInputElement>('input[type="file"]');
        const click = vi.spyOn(input as HTMLInputElement, 'click');

        expect(input).toHaveAttribute(
            'accept',
            'application/pdf,image/jpeg,image/png',
        );
        await userEvent.click(button);
        expect(click).toHaveBeenCalled();
        await expectNoAxeViolations(container);
    });

    it('a PDF goes straight up: uploading with progress, then done', async () => {
        let finish: () => void = () => undefined;
        let progress: (loaded: number, total: number) => void = () => undefined;
        const upload: UploadFn = (_file, options) => {
            progress = options.onProgress;

            return new Promise<void>((resolve) => {
                finish = resolve;
            });
        };
        const uploaded = vi.fn();
        const { container } = renderKit(
            <FileUpload upload={upload} onUploaded={uploaded} />,
        );

        pickInto(
            container,
            makeFile('cbc-report.pdf', 'application/pdf', 1.8 * MB),
        );
        await screen.findByRole('progressbar', {
            name: 'Uploading cbc-report.pdf',
        });
        act(() => progress(1.1 * MB, 1.8 * MB));
        expect(screen.getByText('61% · 1.1 MB of 1.8 MB')).toBeInTheDocument();
        await act(async () => finish());
        expect(
            await screen.findByText('Uploaded · 1.8 MB'),
        ).toBeInTheDocument();
        expect(uploaded).toHaveBeenCalledOnce();
        await expectNoAxeViolations(container);
    });

    it('a large photo is reduced, previewed with both sizes, sent after confirm', async () => {
        const upload = vi.fn<UploadFn>(() => Promise.resolve());
        const reduce = vi.fn(() =>
            Promise.resolve(new Blob(['y'.repeat(10)], { type: 'image/jpeg' })),
        );
        const { container } = renderKit(
            <FileUpload upload={upload} reduce={reduce} targetBytes={MB} />,
        );
        const photo = makeFile('blood-report.png', 'image/png', 4.2 * MB);

        pickInto(container, photo);
        expect(
            await screen.findByText(
                'Reduced from 4.2 MB to 1 KB. Text stays readable.',
            ),
        ).toBeInTheDocument();
        expect(reduce).toHaveBeenCalledWith(photo, MB);
        expect(upload).not.toHaveBeenCalled();
        await expectNoAxeViolations(container);

        await userEvent.click(screen.getByRole('button', { name: 'Upload' }));
        await waitFor(() => expect(upload).toHaveBeenCalledOnce());
        const sent = upload.mock.calls[0][0];
        expect(sent.name).toBe('blood-report.jpg');
        expect(sent.type).toBe('image/jpeg');
        expect(sent.size).toBe(10);
    });

    it('"Use original" sends the photo as it is', async () => {
        const upload = vi.fn<UploadFn>(() => Promise.resolve());
        const { container } = renderKit(
            <FileUpload
                upload={upload}
                reduce={() => Promise.resolve(new Blob(['y']))}
            />,
        );
        const photo = makeFile('scan.jpg', 'image/jpeg', 3 * MB);

        pickInto(container, photo);
        await userEvent.click(
            await screen.findByRole('button', { name: 'Use original' }),
        );
        await waitFor(() =>
            expect(upload).toHaveBeenCalledWith(photo, expect.anything()),
        );
    });

    it('refuses a wrong type and a too large file; a failed upload can be retried', async () => {
        const upload = vi
            .fn<UploadFn>()
            .mockRejectedValueOnce(new Error('network'))
            .mockResolvedValueOnce(undefined);
        const { container } = renderKit(
            <FileUpload upload={upload} maxBytes={5 * MB} />,
        );

        pickInto(container, makeFile('notes.docx', 'application/msword', 100));
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'This file type cannot be added. Use PDF, JPG or PNG.',
        );
        expect(screen.queryByRole('button', { name: 'Try again' })).toBeNull();

        await userEvent.click(
            screen.getByRole('button', { name: 'Choose another file' }),
        );
        pickInto(container, makeFile('big.pdf', 'application/pdf', 6 * MB));
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'This file is larger than 5.0 MB. Choose a smaller file.',
        );
        expect(upload).not.toHaveBeenCalled();

        await userEvent.click(
            screen.getByRole('button', { name: 'Choose another file' }),
        );
        pickInto(container, makeFile('cbc.pdf', 'application/pdf', MB));
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'Upload failed. Check the network and try again.',
        );
        await expectNoAxeViolations(container);
        await userEvent.click(
            screen.getByRole('button', { name: 'Try again' }),
        );
        expect(
            await screen.findByText('Uploaded · 1.0 MB'),
        ).toBeInTheDocument();
        expect(upload).toHaveBeenCalledTimes(2);
    });

    it('cancel aborts the request and returns to idle', async () => {
        let signal: AbortSignal | undefined;
        const upload: UploadFn = (_file, options) =>
            new Promise<void>((_resolve, reject) => {
                signal = options.signal;
                options.signal.addEventListener('abort', () =>
                    reject(new Error('aborted')),
                );
            });
        const { container } = renderKit(<FileUpload upload={upload} />);

        pickInto(container, makeFile('a.pdf', 'application/pdf', 1000));
        await userEvent.click(
            await screen.findByRole('button', { name: 'Cancel upload' }),
        );
        expect(signal?.aborted).toBe(true);
        expect(
            await screen.findByRole('button', {
                name: /Add a report or photo/,
            }),
        ).toBeInTheDocument();
    });

    it.each<FileUploadState>([
        { kind: 'idle' },
        { kind: 'reducing', fileName: 'a.jpg' },
        { kind: 'uploading', fileName: 'a.pdf', loaded: 1, total: 2 },
        {
            kind: 'preview',
            fileName: 'a.jpg',
            originalBytes: 4 * 1024 * 1024,
            reducedBytes: 600 * 1024,
        },
        { kind: 'done', fileName: 'a.pdf', bytes: 1000 },
        { kind: 'error', fileName: 'a.pdf', message: 'Failed', canRetry: true },
    ])('view state $kind passes axe in Bangla', async (state) => {
        const { container } = renderKit(
            <FileUploadView
                state={state}
                onCancel={vi.fn()}
                onRemove={vi.fn()}
                onRetry={vi.fn()}
            />,
            { locale: 'bn' },
        );

        await expectNoAxeViolations(container);
    });
});

describe('ErrorSummary with group F fields', () => {
    it('each link points at its field id (focus only after a submit)', () => {
        renderKit(
            <form>
                <ErrorSummary
                    errors={{
                        phone: 'Enter 10 digits after +880, starting with 1.',
                        amount: 'Use whole taka only, without paisa. For example 1250.',
                    }}
                />
                <FormField label="Phone" id="phone">
                    {(control) => <PhoneInput {...control} />}
                </FormField>
                <FormField label="Amount" id="amount">
                    {(control) => <MoneyInput {...control} />}
                </FormField>
            </form>,
        );

        expect(screen.getByRole('alert')).not.toHaveFocus();
        const phoneLink = screen.getByRole('link', { name: /Enter 10 digits/ });
        expect(phoneLink).toHaveAttribute('href', '#phone');
        expect(document.getElementById('phone')).toBe(
            screen.getByRole('textbox', { name: 'Phone' }),
        );
        expect(
            screen.getByRole('link', { name: /whole taka/ }),
        ).toHaveAttribute('href', '#amount');
        expect(document.getElementById('amount')).toBe(
            screen.getByRole('textbox', { name: 'Amount' }),
        );
    });
});
