import { fireEvent, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { Checkbox } from './checkbox';
import type { CheckedState } from './checkbox';
import { ErrorSummary } from './error-summary';
import { FilterChip } from './filter-chip';
import { FieldError, FormField } from './form-field';
import { SegmentedControl } from './segmented-control';
import { Select } from './select';
import { TextInput } from './text-input';
import { Textarea } from './textarea';

describe('FormField + TextInput', () => {
    it('wires label, hint, error, required to the input', async () => {
        const { container } = renderKit(
            <FormField
                label="Full name"
                hint="As on your NID"
                error="Enter your name"
                required
            >
                {(control) => <TextInput {...control} />}
            </FormField>,
        );
        const input = screen.getByRole('textbox', { name: /Full name/ });

        expect(input).toBeRequired();
        expect(input).toHaveAttribute('aria-invalid', 'true');
        expect(input).toHaveAccessibleDescription(
            'As on your NID Error: Enter your name',
        );
        await expectNoAxeViolations(container);
    });

    it('a clean field has no aria-invalid and no description', () => {
        renderKit(
            <FormField label="City">
                {(control) => <TextInput {...control} />}
            </FormField>,
        );
        const input = screen.getByRole('textbox', { name: 'City' });

        expect(input).not.toHaveAttribute('aria-invalid');
        expect(input).not.toHaveAttribute('aria-describedby');
    });

    it('search inputs are search boxes', () => {
        renderKit(
            <FormField label="Search doctors">
                {(control) => <TextInput type="search" {...control} />}
            </FormField>,
        );

        expect(
            screen.getByRole('searchbox', { name: 'Search doctors' }),
        ).toBeInTheDocument();
    });

    it('marks optional fields in the page language', () => {
        renderKit(
            <FormField label="ইমেইল" optional>
                {(control) => <TextInput {...control} />}
            </FormField>,
            { locale: 'bn' },
        );

        expect(screen.getByText('(ঐচ্ছিক)')).toBeInTheDocument();
    });
});

describe('FieldError', () => {
    it('turns digits Bangla only when the digits setting says so', () => {
        const { unmount } = renderKit(
            <FieldError>At most 11 digits</FieldError>,
            { digits: 'bangla' },
        );
        expect(screen.getByText('At most ১১ digits')).toBeInTheDocument();
        unmount();

        renderKit(<FieldError>At most 11 digits</FieldError>);
        expect(screen.getByText('At most 11 digits')).toBeInTheDocument();
    });

    it('renders nothing without a message', () => {
        const { container } = renderKit(<FieldError />);

        expect(container).toBeEmptyDOMElement();
    });
});

describe('ErrorSummary', () => {
    it('lists errors as links to their fields', () => {
        renderKit(
            <ErrorSummary
                errors={{
                    phone: 'Enter a phone number',
                    name: 'Enter your name',
                    city: undefined,
                }}
                fieldIds={{ phone: 'phone-input' }}
            />,
        );
        const summary = screen.getByRole('alert');

        expect(summary).toHaveTextContent('There are 2 problems on this page');
        expect(
            screen.getByRole('link', { name: 'Enter a phone number' }),
        ).toHaveAttribute('href', '#phone-input');
        expect(
            screen.getByRole('link', { name: 'Enter your name' }),
        ).toHaveAttribute('href', '#name');
    });

    // Round 1 bug 3: a page that opens with errors (the gallery sample) must not jump to them.
    it('does not take focus on the first render of a page', () => {
        renderKit(<ErrorSummary errors={{ name: 'Enter your name' }} />);

        expect(screen.getByRole('alert')).not.toHaveFocus();
        expect(document.body).toHaveFocus();
    });

    it('takes focus when a submit brings errors, and again on the next submit', () => {
        const view = renderKit(<ErrorSummary errors={{}} focusKey={0} />);

        view.rerender(
            <ErrorSummary errors={{ name: 'Enter your name' }} focusKey={1} />,
        );
        const summary = screen.getByRole('alert');
        expect(summary).toHaveFocus();

        summary.blur();
        view.rerender(
            <ErrorSummary errors={{ name: 'Enter your name' }} focusKey={2} />,
        );
        expect(summary).toHaveFocus();
    });

    it('uses the singular in English and nothing when there is no error', () => {
        const { unmount } = renderKit(<ErrorSummary errors={{ a: 'Wrong' }} />);
        expect(screen.getByRole('alert')).toHaveTextContent(
            'There is 1 problem on this page',
        );
        unmount();

        const { container } = renderKit(<ErrorSummary errors={{}} />);
        expect(container).toBeEmptyDOMElement();
    });
});

describe('Select', () => {
    const options = [
        { value: 'dhaka', label: 'Dhaka' },
        { value: 'barishal', label: 'Barishal' },
        { value: 'sylhet', label: 'Sylhet', disabled: true },
    ];

    it('starts on the placeholder and changes', async () => {
        const change = vi.fn();
        const { container } = renderKit(
            <FormField label="Division">
                {(control) => (
                    <Select
                        {...control}
                        options={options}
                        onChange={(event) => change(event.target.value)}
                    />
                )}
            </FormField>,
        );
        const select = screen.getByRole('combobox', { name: 'Division' });

        expect(select).toHaveValue('');
        expect(
            screen.getByRole('option', { name: 'Choose one' }),
        ).toBeDisabled();
        await userEvent.selectOptions(select, 'barishal');
        expect(change).toHaveBeenCalledWith('barishal');
        expect(screen.getByRole('option', { name: 'Sylhet' })).toBeDisabled();
        await expectNoAxeViolations(container);
    });
});

describe('Textarea', () => {
    it('counts characters for screen readers and shows the limit', async () => {
        renderKit(
            <FormField label="Notes" hint="Short notes">
                {(control) => <Textarea {...control} maxLength={10} />}
            </FormField>,
        );
        const box = screen.getByRole('textbox', { name: 'Notes' });

        await userEvent.type(box, 'abc');
        expect(screen.getByText('3 of 10 characters')).toBeInTheDocument();
        expect(box).toHaveAccessibleDescription(
            'Short notes 3 of 10 characters',
        );
    });

    it('follows a controlled value', () => {
        renderKit(
            <Textarea
                aria-label="Reason"
                maxLength={500}
                value="12345"
                onChange={() => undefined}
            />,
            { digits: 'bangla' },
        );

        expect(screen.getByText('৫ / ৫০০')).toBeInTheDocument();
    });
});

describe('Checkbox', () => {
    function Controlled({ start }: { start: CheckedState }) {
        const [checked, setChecked] = useState<CheckedState>(start);

        return (
            <Checkbox
                label="Select all"
                checked={checked}
                onCheckedChange={setChecked}
            />
        );
    }

    it('toggles by click on the label and by Space', async () => {
        renderKit(<Controlled start={false} />);
        const box = screen.getByRole('checkbox', { name: 'Select all' });

        await userEvent.click(screen.getByText('Select all'));
        expect(box).toBeChecked();
        box.focus();
        await userEvent.keyboard(' ');
        expect(box).not.toBeChecked();
    });

    it('shows mixed', () => {
        renderKit(<Controlled start="indeterminate" />);

        expect(screen.getByRole('checkbox')).toHaveAttribute(
            'aria-checked',
            'mixed',
        );
    });

    it('error and disabled states', async () => {
        const { container } = renderKit(
            <div>
                <Checkbox label="I agree" error="You must agree" />
                <Checkbox label="Locked" disabled />
            </div>,
        );

        expect(
            screen.getByRole('checkbox', { name: 'I agree' }),
        ).toHaveAttribute('aria-invalid', 'true');
        expect(
            screen.getByRole('checkbox', { name: 'I agree' }),
        ).toHaveAccessibleDescription('Error: You must agree');
        expect(screen.getByRole('checkbox', { name: 'Locked' })).toBeDisabled();
        await expectNoAxeViolations(container);
    });
});

describe('FilterChip', () => {
    it('is a toggle button with a count', async () => {
        function Chip() {
            const [on, setOn] = useState(false);

            return (
                <FilterChip selected={on} onSelectedChange={setOn} count={12}>
                    Unpaid
                </FilterChip>
            );
        }
        const { container } = renderKit(<Chip />, { digits: 'bangla' });
        const chip = screen.getByRole('button', { name: /Unpaid/ });

        expect(chip).toHaveAttribute('aria-pressed', 'false');
        expect(chip).toHaveTextContent('১২');
        await userEvent.click(chip);
        expect(chip).toHaveAttribute('aria-pressed', 'true');
        await expectNoAxeViolations(container);
    });
});

describe('SegmentedControl', () => {
    it('is a radio group moved with the arrow keys', async () => {
        const change = vi.fn();
        function Control() {
            const [value, setValue] = useState<'day' | 'week' | 'month'>('day');

            return (
                <SegmentedControl
                    label="Range"
                    value={value}
                    onChange={(next) => {
                        change(next);
                        setValue(next);
                    }}
                    options={[
                        { value: 'day', label: 'Day' },
                        { value: 'week', label: 'Week' },
                        { value: 'month', label: 'Month', disabled: true },
                    ]}
                />
            );
        }
        const { container } = renderKit(<Control />);

        expect(
            screen.getByRole('radiogroup', { name: 'Range' }),
        ).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: 'Day' })).toBeChecked();
        await userEvent.click(screen.getByRole('radio', { name: 'Week' }));
        expect(change).toHaveBeenLastCalledWith('week');
        expect(screen.getByRole('radio', { name: 'Week' })).toBeChecked();
        fireEvent.keyDown(screen.getByRole('radio', { name: 'Week' }), {
            key: 'ArrowLeft',
        });
        expect(screen.getByRole('radio', { name: 'Month' })).toBeDisabled();
        await expectNoAxeViolations(container);
    });
});
