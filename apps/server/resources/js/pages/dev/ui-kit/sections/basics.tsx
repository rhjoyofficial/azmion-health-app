// Gallery section of the lead's wave-1 atoms (plan-WP-06 group L).
import {
    HeartPulse,
    Plus,
    Siren,
    Sparkles,
    Stethoscope,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { IconButton } from '@/kit/actions/icon-button';
import { Badge } from '@/kit/display/badge';
import type { BadgeTone } from '@/kit/display/badge';
import { DutyStatusSwitch } from '@/kit/doctors/duty-status-switch';
import { Skeleton } from '@/kit/feedback/skeleton';
import { Progress, Spinner } from '@/kit/feedback/spinner';
import { StateBlock } from '@/kit/feedback/state-block';
import { Checkbox } from '@/kit/forms/checkbox';
import type { CheckedState } from '@/kit/forms/checkbox';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FilterChip } from '@/kit/forms/filter-chip';
import { FormField } from '@/kit/forms/form-field';
import { SegmentedControl } from '@/kit/forms/segmented-control';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { Icon } from '@/kit/icons/icon';
import { ThemeToggle } from '@/kit/theme/theme-toggle';

const tones: BadgeTone[] = [
    'neutral',
    'primary',
    'success',
    'warning',
    'danger',
    'info',
    'ai',
    'perk',
    'sample',
    'assisted',
    'follow-up',
];

function Row({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3 border-b border-border-default py-5">
            <h3 className="text-overline text-text-secondary">{title}</h3>
            <div className="flex flex-wrap items-start gap-3">{children}</div>
        </div>
    );
}

export default function BasicsSection() {
    const format = useFormat();
    const [chip, setChip] = useState(true);
    const [range, setRange] = useState<'day' | 'week' | 'month'>('week');
    const [all, setAll] = useState<CheckedState>('indeterminate');

    return (
        <div className="flex flex-col">
            <Row title="Format">
                <span className="text-body">{format.money(1250000)}</span>
                <span className="text-body">{format.number(1234567)}</span>
                <span className="text-body">
                    {format.dateTime('2027-01-15T14:05:00Z')}
                </span>
            </Row>
            <Row title="Icon">
                <Icon icon={Stethoscope} tone="default" />
                <Icon icon={HeartPulse} tone="primary" />
                <Icon icon={Siren} size="sm" />
            </Row>
            <Row title="Button">
                {(
                    ['primary', 'secondary', 'ghost', 'danger', 'ai'] as const
                ).map((variant) => (
                    <Button key={variant} variant={variant} icon={Plus}>
                        {variant}
                    </Button>
                ))}
                <Button disabled>disabled</Button>
                <Button loading>loading</Button>
            </Row>
            <Row title="Button small">
                {(
                    ['primary', 'secondary', 'ghost', 'danger', 'ai'] as const
                ).map((variant) => (
                    <Button key={variant} variant={variant} size="sm">
                        {variant}
                    </Button>
                ))}
                <Button size="sm" disabled>
                    disabled
                </Button>
            </Row>
            <Row title="IconButton">
                <IconButton icon={Plus} label="Add" variant="filled" />
                <IconButton icon={Sparkles} label="Ask AI" variant="tonal" />
                <IconButton icon={HeartPulse} label="Vitals" variant="ghost" />
                <IconButton icon={Trash2} label="Delete" variant="danger" />
                <IconButton
                    icon={Plus}
                    label="Add (disabled)"
                    variant="filled"
                    disabled
                />
            </Row>
            <Row title="Badge">
                {tones.map((tone) => (
                    <Badge key={tone} tone={tone}>
                        {tone}
                    </Badge>
                ))}
            </Row>
            <Row title="Spinner and Progress">
                <Spinner />
                <Spinner size="lg" />
                <Progress value={40} className="max-w-60" />
                <Progress className="max-w-60" />
            </Row>
            <Row title="Skeleton">
                <Skeleton variant="row" className="w-72" />
                <Skeleton variant="card" className="w-72" />
                <Skeleton variant="text" className="w-72" />
            </Row>
            <Row title="StateBlock">
                <StateBlock
                    kind="empty"
                    action={<Button size="sm">Add</Button>}
                    className="w-80"
                />
                <StateBlock kind="loading" className="w-80" />
                <StateBlock
                    kind="error"
                    onRetry={() => undefined}
                    className="w-80"
                />
                <StateBlock
                    kind="partial"
                    reason="ai_unavailable"
                    className="w-80"
                />
                <StateBlock kind="offline" className="w-80" />
            </Row>
            <Row title="Checkbox">
                <Checkbox label="Off" />
                <Checkbox label="On" defaultChecked />
                <Checkbox
                    label="Mixed"
                    checked={all}
                    onCheckedChange={setAll}
                />
                <Checkbox label="Disabled" disabled />
                <Checkbox label="Error" error="You must agree" />
            </Row>
            <Row title="Fields">
                <ErrorSummary
                    errors={{ name: 'Enter your name' }}
                    className="w-full"
                />
                <FormField
                    label="Full name"
                    hint="As on your NID"
                    required
                    className="w-72"
                >
                    {(control) => <TextInput {...control} />}
                </FormField>
                <FormField
                    label="Full name"
                    error="Enter your name"
                    required
                    className="w-72"
                    id="name"
                >
                    {(control) => <TextInput {...control} defaultValue="" />}
                </FormField>
                <FormField label="Search" className="w-72">
                    {(control) => <TextInput type="search" {...control} />}
                </FormField>
                <FormField label="Disabled" disabled className="w-72">
                    {(control) => (
                        <TextInput {...control} defaultValue="Rahim" />
                    )}
                </FormField>
                <FormField label="Division" className="w-72">
                    {(control) => (
                        <Select
                            {...control}
                            options={[
                                { value: 'dhaka', label: 'Dhaka' },
                                { value: 'barishal', label: 'Barishal' },
                            ]}
                        />
                    )}
                </FormField>
                <FormField label="Notes" optional className="w-72">
                    {(control) => <Textarea {...control} maxLength={200} />}
                </FormField>
            </Row>
            <Row title="FilterChip and SegmentedControl">
                <FilterChip
                    selected={chip}
                    onSelectedChange={setChip}
                    count={12}
                >
                    Unpaid
                </FilterChip>
                <FilterChip
                    selected={false}
                    onSelectedChange={() => undefined}
                    disabled
                >
                    Disabled
                </FilterChip>
                <SegmentedControl
                    label="Range"
                    value={range}
                    onChange={setRange}
                    options={[
                        { value: 'day', label: 'Day' },
                        { value: 'week', label: 'Week' },
                        { value: 'month', label: 'Month' },
                    ]}
                />
                <ThemeToggle />
            </Row>
            <Row title="DutyStatusSwitch: off, on duty, with a patient, no shift, suspended, registration ended">
                {(
                    [
                        ['off', null],
                        ['available', null],
                        ['busy', 'in_consult'],
                        [null, 'not_on_shift'],
                        [null, 'suspended'],
                        ['off', 'registration_ended'],
                    ] as const
                ).map(([availability, blockedBy]) => (
                    <DutyStatusSwitch
                        key={`${availability}-${blockedBy}`}
                        duty={{
                            isOnShift: availability !== null,
                            shiftEndsAt:
                                availability === null
                                    ? null
                                    : '2027-01-15T18:00:00+06:00',
                            availability,
                            blockedBy,
                            setUrl: blockedBy === null ? '#' : null,
                        }}
                    />
                ))}
            </Row>
        </div>
    );
}
