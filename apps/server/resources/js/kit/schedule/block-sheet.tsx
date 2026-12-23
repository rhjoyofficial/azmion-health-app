// BlockSheet: the form of one working block: new (for one or more days at once) or changed. It changes the plan on the
// page only; the plan is saved as a whole. Mount it with a new `key` for each block.
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Sheet } from '@/kit/feedback/sheet';
import { FilterChip } from '@/kit/forms/filter-chip';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TimeInput } from '@/kit/forms/time-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { SpecialityChoice, Weekday } from '@/types/doctors-pages';
import { ModeField } from './mode-field';
import {
    DAY_END,
    MINUTE_CHOICES,
    WEEK,
    blockProblem,
    weekdayName,
} from './plan';
import type { BlockDraft } from './plan';

export function BlockSheet({
    block,
    isNew,
    others,
    specialities,
    onDone,
    onRemove,
    onClose,
}: {
    /** The block to change, or the day and the first values of a new one. */
    block: BlockDraft;
    isNew: boolean;
    /** The rest of the plan, without this block. */
    others: BlockDraft[];
    specialities: SpecialityChoice[];
    /** One block for each chosen day. */
    onDone: (blocks: BlockDraft[]) => void;
    onRemove: () => void;
    onClose: () => void;
}) {
    const { t, locale } = useI18n();
    const formId = useId();
    const [days, setDays] = useState<Weekday[]>([block.weekday]);
    const [start, setStart] = useState<string | null>(
        isNew ? null : block.start,
    );
    const [end, setEnd] = useState<string | null>(isNew ? null : block.end);
    const [slotMinutes, setSlotMinutes] = useState(block.slotMinutes);
    const [modes, setModes] = useState(block.modes);
    const [specialityId, setSpecialityId] = useState(block.specialityId);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const submit = () => {
        const found: Record<string, string> = {};

        if (start === null) {
            found.start = t('schedule.error.no_time');
        }

        if (end === null) {
            found.end = t('schedule.error.no_time');
        }

        if (days.length === 0) {
            found.days = t('schedule.error.no_day');
        }

        if (start === null || end === null || days.length === 0) {
            setErrors(found);

            return;
        }

        const made = days.map((weekday) => ({
            weekday,
            start,
            end,
            slotMinutes,
            modes,
            specialityId,
        }));

        for (const one of made) {
            const problem = blockProblem(one, others);

            if (problem) {
                const words = t(problem.key, problem.values);
                setErrors({
                    // With more than one day the words say which day it is.
                    [problem.field]:
                        problem.key === 'schedule.error.blocks_overlap' &&
                        made.length > 1
                            ? `${weekdayName(t, one.weekday)}: ${words}`
                            : words,
                });

                return;
            }
        }

        onDone(made);
    };

    return (
        <Sheet
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            title={
                isNew
                    ? t('schedule.block.add_title')
                    : t('schedule.block.edit_title', {
                          day: weekdayName(t, block.weekday),
                      })
            }
            description={t('schedule.block.description')}
            footer={
                // Outside the part that scrolls, so a phone shows it at once.
                <div className="flex flex-col gap-2">
                    <Button type="submit" form={formId} block>
                        {isNew
                            ? t('schedule.block.add')
                            : t('schedule.block.change')}
                    </Button>
                    <Button variant="ghost" block onClick={onClose}>
                        {t('common.actions.cancel')}
                    </Button>
                </div>
            }
        >
            <form
                id={formId}
                noValidate
                className="flex flex-col gap-4 px-4 py-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    // The sheet is a portal: without this the form of the page would hear it too.
                    event.stopPropagation();
                    submit();
                }}
            >
                {isNew ? (
                    <fieldset className="flex flex-col gap-2">
                        <legend className="mb-2 text-label text-text-primary">
                            {t('schedule.block.days')}
                        </legend>
                        <div className="flex flex-wrap gap-2">
                            {WEEK.map((weekday) => (
                                <FilterChip
                                    key={weekday}
                                    selected={days.includes(weekday)}
                                    onSelectedChange={(selected) =>
                                        setDays(
                                            WEEK.filter((one) =>
                                                one === weekday
                                                    ? selected
                                                    : days.includes(one),
                                            ),
                                        )
                                    }
                                >
                                    {weekdayName(t, weekday)}
                                </FilterChip>
                            ))}
                        </div>
                        <FieldError>{errors.days}</FieldError>
                    </fieldset>
                ) : null}
                <FormField
                    label={t('schedule.field.start')}
                    error={errors.start}
                    required
                >
                    {(control) => (
                        <TimeInput
                            {...control}
                            defaultValue={start}
                            onValueChange={({ value }) => setStart(value)}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('schedule.field.end')}
                    hint={t('schedule.block.end_hint')}
                    error={errors.end}
                    required
                >
                    {(control) => (
                        <TimeInput
                            {...control}
                            defaultValue={end === DAY_END ? '00:00' : end}
                            onValueChange={({ value }) =>
                                // Midnight at the end of a block is the end of that day.
                                setEnd(value === '00:00' ? DAY_END : value)
                            }
                        />
                    )}
                </FormField>
                <FormField label={t('schedule.field.minutes')} required>
                    {(control) => (
                        <Select
                            {...control}
                            placeholder={false}
                            value={String(slotMinutes)}
                            onChange={(event) =>
                                setSlotMinutes(Number(event.target.value))
                            }
                            options={MINUTE_CHOICES.map((n) => ({
                                value: String(n),
                                label: t('schedule.block.minutes', { n }),
                            }))}
                        />
                    )}
                </FormField>
                <ModeField
                    modes={modes}
                    onChange={setModes}
                    error={errors.modes}
                />
                {specialities.length > 1 ? (
                    <FormField label={t('schedule.field.speciality')}>
                        {(control) => (
                            <Select
                                {...control}
                                placeholder={false}
                                value={specialityId ?? ''}
                                onChange={(event) =>
                                    setSpecialityId(event.target.value || null)
                                }
                                options={[
                                    {
                                        value: '',
                                        label: t('schedule.block.primary', {
                                            name:
                                                specialities[0]?.name[locale] ??
                                                '',
                                        }),
                                    },
                                    ...specialities.map((one) => ({
                                        value: one.id,
                                        label: one.name[locale],
                                    })),
                                ]}
                            />
                        )}
                    </FormField>
                ) : null}
                {isNew ? null : (
                    <Button variant="secondary" block onClick={onRemove}>
                        {t('schedule.block.remove')}
                    </Button>
                )}
            </form>
        </Sheet>
    );
}
