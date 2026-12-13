// FilterBar 51:1062: search (debounced 300 ms), select filters, single-choice chips, Clear.
// It only reports values; DataTable turns them into `filter[name]=value` (empty = no filter).
// `children` takes extra controls (a date range from the forms group, "More filters").
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { FilterChip } from '@/kit/forms/filter-chip';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

export type FilterOption = { value: string; label: string };

export type FilterDef =
    | { kind: 'search'; name: string; label: string; placeholder?: string }
    | { kind: 'select'; name: string; label: string; options: FilterOption[] }
    | { kind: 'chips'; name: string; label: string; options: FilterOption[] };

export const SEARCH_DELAY_MS = 300;

function SearchFilter({
    def,
    value,
    onChange,
}: {
    def: Extract<FilterDef, { kind: 'search' }>;
    value: string;
    onChange: (value: string) => void;
}) {
    const [text, setText] = useState(value);
    const [shown, setShown] = useState(value);
    const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);

    // The URL changed from outside (Clear, back button): show the new value.
    if (shown !== value) {
        setShown(value);
        setText(value);
    }

    useEffect(() => () => clearTimeout(timer.current), []);

    return (
        <TextInput
            type="search"
            aria-label={def.label}
            placeholder={def.placeholder ?? def.label}
            value={text}
            onChange={(event) => {
                const next = event.target.value;
                setText(next);
                clearTimeout(timer.current);
                timer.current = setTimeout(() => {
                    if (next.trim() !== value.trim()) {
                        onChange(next);
                    }
                }, SEARCH_DELAY_MS);
            }}
            className="rounded-full"
        />
    );
}

export function FilterBar({
    filters,
    values,
    onChange,
    onClear,
    children,
    className,
}: {
    filters: FilterDef[];
    values: Record<string, string>;
    onChange: (name: string, value: string | null) => void;
    onClear: () => void;
    children?: ReactNode;
    className?: string;
}) {
    const { t } = useI18n();
    const active = filters.some((def) => (values[def.name] ?? '') !== '');

    return (
        <div
            role="group"
            aria-label={t('data.filters.label')}
            className={cn('flex flex-wrap items-center gap-2', className)}
        >
            {filters.map((def) => {
                const value = values[def.name] ?? '';

                switch (def.kind) {
                    case 'search':
                        return (
                            <div
                                key={def.name}
                                className="min-w-56 flex-1 sm:max-w-80"
                            >
                                <SearchFilter
                                    def={def}
                                    value={value}
                                    onChange={(next) =>
                                        onChange(def.name, next)
                                    }
                                />
                            </div>
                        );
                    case 'select':
                        return (
                            <div key={def.name} className="w-auto">
                                <Select
                                    aria-label={def.label}
                                    placeholder={false}
                                    value={value}
                                    onChange={(event) =>
                                        onChange(def.name, event.target.value)
                                    }
                                    options={[
                                        {
                                            value: '',
                                            label: t('data.filters.all', {
                                                label: def.label,
                                            }),
                                        },
                                        ...def.options,
                                    ]}
                                />
                            </div>
                        );
                    case 'chips':
                        return (
                            <div
                                key={def.name}
                                role="group"
                                aria-label={def.label}
                                className="flex flex-wrap gap-2"
                            >
                                {def.options.map((option) => (
                                    <FilterChip
                                        key={option.value}
                                        selected={value === option.value}
                                        onSelectedChange={(selected) =>
                                            onChange(
                                                def.name,
                                                selected ? option.value : null,
                                            )
                                        }
                                    >
                                        {option.label}
                                    </FilterChip>
                                ))}
                            </div>
                        );
                }
            })}
            {children}
            {active ? (
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={onClear}
                    className="ml-auto"
                >
                    {t('common.actions.clear')}
                </Button>
            ) : null}
        </div>
    );
}
