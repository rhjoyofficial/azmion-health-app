// Gallery section of group F (plan-WP-06 component table rows 14 to 17, 20 to 24, 26, 28): every
// field in every state, in the page language (switch at the top of the gallery), and a live form
// that posts to the dev FormRequest so the server's own messages show in Bangla and English.
// Focus is not faked: Tab into any field to see its focus state.
import { Form } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { Calendar } from '@/kit/forms/calendar';
import { Checkbox } from '@/kit/forms/checkbox';
import { DateInput } from '@/kit/forms/date-input';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FileUpload, FileUploadView } from '@/kit/forms/file-upload';
import type { FileUploadState, UploadFn } from '@/kit/forms/file-upload';
import { FormField } from '@/kit/forms/form-field';
import type { FieldControlProps } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import { OtpInput, PinInput } from '@/kit/forms/otp-input';
import type { FieldResult } from '@/kit/forms/parsed-field';
import { PhoneInput } from '@/kit/forms/phone-input';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Stepper } from '@/kit/forms/stepper';
import { Switch } from '@/kit/forms/switch';
import { Tabs } from '@/kit/forms/tabs';
import { TextInput } from '@/kit/forms/text-input';
import { TimeInput } from '@/kit/forms/time-input';
import { useI18n } from '@/kit/i18n/i18n';

const MB = 1024 * 1024;

function Row({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3 border-b border-border-default py-5">
            <h3 className="text-overline text-text-secondary">{title}</h3>
            <div className="flex flex-wrap items-start gap-4">{children}</div>
        </div>
    );
}

/** One field shown four times: Default (empty), Filled, Error, Disabled. */
function FieldStates({
    id,
    label,
    hint,
    error,
    render,
}: {
    id: string;
    label: string;
    hint?: string;
    error: string;
    render: (control: FieldControlProps, filled: boolean) => ReactNode;
}) {
    const states: {
        key: string;
        filled: boolean;
        error?: string;
        disabled?: boolean;
    }[] = [
        { key: 'default', filled: false },
        { key: 'filled', filled: true },
        { key: 'error', filled: true, error },
        { key: 'disabled', filled: false, disabled: true },
    ];

    return (
        <>
            {states.map((state) => (
                <FormField
                    key={state.key}
                    id={`${id}-${state.key}`}
                    label={label}
                    hint={state.error ? undefined : hint}
                    error={state.error}
                    disabled={state.disabled}
                    className="w-60"
                >
                    {(control) => render(control, state.filled)}
                </FormField>
            ))}
        </>
    );
}

/** A field that shows its client hint once the person leaves it. */
function useClientHint<T>() {
    const [result, setResult] = useState<FieldResult<T> | null>(null);
    const [shown, setShown] = useState<string | undefined>();

    return {
        error: shown,
        onValueChange: (next: FieldResult<T>) => {
            setResult(next);

            if (!next.error) {
                setShown(undefined);
            }
        },
        onBlur: () => setShown(result?.error),
    };
}

/** Pretends to upload: progress in five steps, then done (no request leaves the page). */
const fakeUpload: UploadFn = (file, { onProgress, signal }) =>
    new Promise((resolve, reject) => {
        let step = 0;
        const timer = window.setInterval(() => {
            step += 1;
            onProgress(Math.min(file.size, (file.size * step) / 5), file.size);

            if (step >= 5) {
                window.clearInterval(timer);
                resolve();
            }
        }, 400);
        signal.addEventListener('abort', () => {
            window.clearInterval(timer);
            reject(new Error('aborted'));
        });
    });

function LiveForm() {
    const { t } = useI18n();
    const [submits, setSubmits] = useState(0);
    const ids = {
        name: 'demo-name',
        phone: 'demo-phone',
        amount: 'demo-amount',
        date_of_birth: 'demo-dob',
        appointment_time: 'demo-time',
        consent: 'demo-consent',
    };

    return (
        <Form
            action="/dev/ui-kit/validate"
            method="post"
            options={{ preserveScroll: true }}
            onError={() => setSubmits((n) => n + 1)}
            className="flex w-full max-w-xl flex-col gap-4"
            noValidate
        >
            {({ errors, processing, recentlySuccessful }) => (
                <>
                    <ErrorSummary
                        errors={errors as Record<string, string | undefined>}
                        fieldIds={ids}
                        focusKey={submits}
                    />
                    {recentlySuccessful ? (
                        <p
                            role="status"
                            className="text-body text-text-success"
                        >
                            {t('forms.sample.accepted')}
                        </p>
                    ) : null}
                    <FormField
                        id={ids.name}
                        label={t('forms.attribute.name')}
                        error={errors.name}
                        required
                    >
                        {(control) => <TextInput {...control} name="name" />}
                    </FormField>
                    <FormField
                        id={ids.phone}
                        label={t('forms.attribute.phone')}
                        hint={t('forms.sample.phone_hint')}
                        error={errors.phone}
                        required
                    >
                        {(control) => <PhoneInput {...control} name="phone" />}
                    </FormField>
                    <FormField
                        id={ids.amount}
                        label={t('forms.attribute.amount')}
                        error={errors.amount}
                        required
                    >
                        {(control) => <MoneyInput {...control} name="amount" />}
                    </FormField>
                    <FormField
                        id={ids.date_of_birth}
                        label={t('forms.attribute.date_of_birth')}
                        error={errors.date_of_birth}
                        required
                    >
                        {(control) => (
                            <DateInput {...control} name="date_of_birth" />
                        )}
                    </FormField>
                    <FormField
                        id={ids.appointment_time}
                        label={t('forms.attribute.appointment_time')}
                        error={errors.appointment_time}
                        optional
                    >
                        {(control) => (
                            <TimeInput {...control} name="appointment_time" />
                        )}
                    </FormField>
                    <RadioGroup
                        label={t('forms.attribute.visit_type')}
                        name="visit_type"
                        error={errors.visit_type}
                        required
                        orientation="horizontal"
                        options={[
                            {
                                value: 'video',
                                label: t('forms.sample.visit_video'),
                            },
                            {
                                value: 'audio',
                                label: t('forms.sample.visit_audio'),
                            },
                            {
                                value: 'chat',
                                label: t('forms.sample.visit_chat'),
                            },
                        ]}
                    />
                    <Checkbox
                        id={ids.consent}
                        name="consent"
                        value="1"
                        label={t('forms.sample.consent')}
                        error={errors.consent}
                    />
                    <div>
                        <Button type="submit" loading={processing}>
                            {t('forms.sample.submit')}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

export default function FormsSection() {
    const { t } = useI18n();
    const phone = useClientHint<string>();
    const money = useClientHint<number>();
    const date = useClientHint<string>();
    const time = useClientHint<string>();
    const [otp, setOtp] = useState('');
    const [pin, setPin] = useState('');
    const [visit, setVisit] = useState<'video' | 'audio' | 'chat'>('video');
    const [lowData, setLowData] = useState(false);
    const [day, setDay] = useState<string | null>(null);
    const steps = [
        t('forms.sample.step_doctor'),
        t('forms.sample.step_time'),
        t('forms.sample.step_details'),
        t('forms.sample.step_pay'),
    ];
    const visitOptions = [
        { value: 'video' as const, label: t('forms.sample.visit_video') },
        { value: 'audio' as const, label: t('forms.sample.visit_audio') },
        {
            value: 'chat' as const,
            label: t('forms.sample.visit_chat'),
            disabled: true,
        },
    ];
    const resend = t('forms.code.resend_in', { time: '0:45' });
    const uploadStates: FileUploadState[] = [
        { kind: 'idle' },
        { kind: 'reducing', fileName: 'blood-report.jpg' },
        {
            kind: 'uploading',
            fileName: 'cbc-report-05-12-2026.pdf',
            loaded: 1.1 * MB,
            total: 1.8 * MB,
        },
        {
            kind: 'preview',
            fileName: 'blood-report.jpg',
            originalBytes: 4.2 * MB,
            reducedBytes: 620 * 1024,
        },
        {
            kind: 'done',
            fileName: 'cbc-report-05-12-2026.pdf',
            bytes: 1.8 * MB,
        },
        {
            kind: 'error',
            fileName: 'cbc-report-05-12-2026.pdf',
            message: t('forms.file.failed'),
            canRetry: true,
        },
    ];

    return (
        <div className="flex flex-col">
            <Row title="PhoneInput: default, filled, error, disabled; try it">
                <FieldStates
                    id="g-phone"
                    label={t('forms.attribute.phone')}
                    hint={t('forms.sample.phone_hint')}
                    error={t('forms.phone.invalid')}
                    render={(control, filled) => (
                        <PhoneInput
                            {...control}
                            defaultValue={filled ? '+8801712345678' : null}
                        />
                    )}
                />
                <FormField
                    label={t('forms.attribute.phone')}
                    hint={t('forms.sample.phone_hint')}
                    error={phone.error}
                    className="w-60"
                >
                    {(control) => (
                        <PhoneInput
                            {...control}
                            onValueChange={phone.onValueChange}
                            onBlur={phone.onBlur}
                        />
                    )}
                </FormField>
            </Row>
            <Row title="MoneyInput: default, filled, error, disabled; try it">
                <FieldStates
                    id="g-money"
                    label={t('forms.attribute.amount')}
                    error={t('forms.money.not_whole')}
                    render={(control, filled) => (
                        <MoneyInput
                            {...control}
                            defaultValue={filled ? 1250000 : null}
                        />
                    )}
                />
                <FormField
                    label={t('forms.attribute.amount')}
                    error={money.error}
                    className="w-60"
                >
                    {(control) => (
                        <MoneyInput
                            {...control}
                            max={1000000}
                            onValueChange={money.onValueChange}
                            onBlur={money.onBlur}
                        />
                    )}
                </FormField>
            </Row>
            <Row title="DateInput + calendar: default, filled, error, disabled; try it">
                <FieldStates
                    id="g-date"
                    label={t('forms.attribute.date_of_birth')}
                    error={t('forms.date.format')}
                    render={(control, filled) => (
                        <DateInput
                            {...control}
                            defaultValue={filled ? '1968-03-12' : null}
                        />
                    )}
                />
                <FormField
                    label={t('forms.attribute.date_of_birth')}
                    error={date.error}
                    className="w-60"
                >
                    {(control) => (
                        <DateInput
                            {...control}
                            onValueChange={date.onValueChange}
                            onBlur={date.onBlur}
                        />
                    )}
                </FormField>
                <div className="rounded-lg border border-border-default">
                    <Calendar value={day} onSelect={setDay} />
                </div>
            </Row>
            <Row title="TimeInput: default, filled, error, disabled; try it">
                <FieldStates
                    id="g-time"
                    label={t('forms.attribute.appointment_time')}
                    error={t('forms.time.invalid')}
                    render={(control, filled) => (
                        <TimeInput
                            {...control}
                            defaultValue={filled ? '19:30' : null}
                        />
                    )}
                />
                <FormField
                    label={t('forms.attribute.appointment_time')}
                    error={time.error}
                    className="w-60"
                >
                    {(control) => (
                        <TimeInput
                            {...control}
                            onValueChange={time.onValueChange}
                            onBlur={time.onBlur}
                        />
                    )}
                </FormField>
            </Row>
            <Row title="OtpInput: empty, typing, filled, error; try it">
                <FormField label="OTP" hint={resend}>
                    {(control) => (
                        <OtpInput
                            {...control}
                            value=""
                            onChange={() => undefined}
                        />
                    )}
                </FormField>
                <FormField label="OTP" hint={resend}>
                    {(control) => (
                        <OtpInput
                            {...control}
                            value="381"
                            onChange={() => undefined}
                        />
                    )}
                </FormField>
                <FormField label="OTP" hint={t('forms.code.checking')}>
                    {(control) => (
                        <OtpInput
                            {...control}
                            value="381946"
                            onChange={() => undefined}
                        />
                    )}
                </FormField>
                <FormField
                    label="OTP"
                    error={t('forms.code.wrong', { count: 2 })}
                >
                    {(control) => (
                        <OtpInput
                            {...control}
                            value="381946"
                            onChange={() => undefined}
                        />
                    )}
                </FormField>
                <FormField label="OTP" hint={resend}>
                    {(control) => (
                        <OtpInput {...control} value={otp} onChange={setOtp} />
                    )}
                </FormField>
            </Row>
            <Row title="PinInput: empty, partial, full, error; try it">
                {['', '12', '1234'].map((value) => (
                    <FormField
                        key={value || 'empty'}
                        label="PIN"
                        hint={t('forms.pin.hint', { count: 4 })}
                    >
                        {(control) => (
                            <PinInput
                                {...control}
                                value={value}
                                onChange={() => undefined}
                            />
                        )}
                    </FormField>
                ))}
                <FormField label="PIN" error={t('forms.pin.wrong')}>
                    {(control) => (
                        <PinInput
                            {...control}
                            value="1234"
                            onChange={() => undefined}
                        />
                    )}
                </FormField>
                <FormField label="PIN" hint={t('forms.pin.hint', { count: 6 })}>
                    {(control) => (
                        <PinInput
                            {...control}
                            length={6}
                            value={pin}
                            onChange={setPin}
                        />
                    )}
                </FormField>
            </Row>
            <Row title="FileUpload: idle, reducing, uploading, compress preview, done, error, disabled; try it">
                {uploadStates.map((state) => (
                    <FileUploadView
                        key={state.kind}
                        state={state}
                        className="w-72"
                        onCancel={() => undefined}
                        onConfirm={() => undefined}
                        onUseOriginal={() => undefined}
                        onRemove={() => undefined}
                        onRetry={() => undefined}
                    />
                ))}
                <FileUploadView
                    state={{ kind: 'idle' }}
                    disabled
                    className="w-72"
                />
                <FileUpload upload={fakeUpload} className="w-72" />
            </Row>
            <Row title="RadioGroup: live, disabled, error">
                <RadioGroup
                    label={t('forms.attribute.visit_type')}
                    value={visit}
                    onChange={setVisit}
                    options={visitOptions}
                />
                <RadioGroup
                    label={t('forms.attribute.visit_type')}
                    defaultValue="video"
                    disabled
                    options={visitOptions}
                />
                <RadioGroup
                    label={t('forms.attribute.visit_type')}
                    error={t('forms.required')}
                    required
                    options={visitOptions}
                />
            </Row>
            <Row title="Switch: off, on, disabled off, disabled on">
                <div className="flex w-72 flex-col">
                    <Switch
                        label={t('forms.sample.low_data')}
                        hint={t('forms.sample.low_data_hint')}
                        checked={lowData}
                        onCheckedChange={setLowData}
                    />
                    <Switch label={t('forms.sample.low_data')} defaultChecked />
                    <Switch label={t('forms.sample.low_data')} disabled />
                    <Switch
                        label={t('forms.sample.low_data')}
                        disabled
                        defaultChecked
                    />
                </div>
            </Row>
            <Row title="Tabs with count: default, selected, focus, disabled">
                <Tabs
                    label={t('forms.sample.tabs')}
                    className="w-full max-w-xl"
                    tabs={[
                        {
                            value: 'upcoming',
                            label: t('forms.sample.tab_upcoming'),
                            count: 3,
                            content: (
                                <p className="text-body">
                                    {t('forms.sample.tab_upcoming')}
                                </p>
                            ),
                        },
                        {
                            value: 'past',
                            label: t('forms.sample.tab_past'),
                            count: 12,
                            content: (
                                <p className="text-body">
                                    {t('forms.sample.tab_past')}
                                </p>
                            ),
                        },
                        {
                            value: 'cancelled',
                            label: t('forms.sample.tab_cancelled'),
                            count: 0,
                            disabled: true,
                            content: null,
                        },
                    ]}
                />
            </Row>
            <Row title="Stepper: steps 1 to 4">
                {[1, 2, 3, 4].map((current) => (
                    <Stepper
                        key={current}
                        label={t('forms.sample.booking')}
                        steps={steps}
                        current={current}
                        className="w-64"
                    />
                ))}
            </Row>
            <Row title="Live server validation (POST /dev/ui-kit/validate)">
                <LiveForm />
            </Row>
        </div>
    );
}
