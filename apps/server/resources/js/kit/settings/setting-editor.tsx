// SettingEditor (plan-WP-09 decision 9): one component, driven by the definition's type. bool a
// switch; int and duration a whole number with the unit its key names; money_taka whole taka; bp a
// percent with two decimals, given back as integer basis points (the server never parses a
// percent); text and enum; text_list ticks limited to `allowed` (two_step.roles_may_disable only
// PAT, FAD, DOC, DUT, AD-32 note); int_list chips; json as a form for each shape the catalogue
// uses (bilingual text, the rate-limit pair or pairs, HH:MM values, the int map from
// `required_keys`), and a JSON text area only for a json key with no form. The browser checks
// nothing a person could rely on: the server checks every value and its words are shown. Only what is
// not a value at all ("ten", "12.5" minutes, an empty box) is refused here, because it cannot be sent.
import { X } from 'lucide-react';
import {
    createContext,
    useContext,
    useEffect,
    useId,
    useImperativeHandle,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { ReactNode, Ref } from 'react';
import { Button } from '@/kit/actions/button';
import { Checkbox } from '@/kit/forms/checkbox';
import { FieldError, FormField } from '@/kit/forms/form-field';
import { MoneyInput } from '@/kit/forms/money-input';
import { Select } from '@/kit/forms/select';
import { Switch } from '@/kit/forms/switch';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { Icon } from '@/kit/icons/icon';
import { applyDigits } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import type { SettingDefinitionProp, SettingValue } from '@/types/admin-pages';
import { bpToPercent, isBilingual, isRatePair, unitOf } from './value-view';

/** The only roles that may turn two-step off for themselves (spec/08 check 10, CR-05). */
export const MAY_DISABLE_TWO_STEP = ['PAT', 'FAD', 'DOC', 'DUT'] as const;

export type JsonShape =
    | 'bilingual'
    | 'rate'
    | 'rates'
    | 'times'
    | 'intmap'
    | 'text';

type Allowed = {
    required_keys?: string[];
    item_min?: number;
    item_max?: number;
};

function allowedObject(allowed: SettingValue): Allowed {
    return typeof allowed === 'object' &&
        allowed !== null &&
        !Array.isArray(allowed)
        ? (allowed as Allowed)
        : {};
}

function allowedList(allowed: SettingValue): string[] {
    return Array.isArray(allowed) ? allowed.map((item) => String(item)) : [];
}

function isObject(
    value: SettingValue | undefined,
): value is { [key: string]: SettingValue } {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/** Which form a json definition gets (decision 9). */
export function jsonShape(
    definition: SettingDefinitionProp,
    value: SettingValue | undefined,
): JsonShape {
    const sample = value ?? definition.default;
    const keys = allowedObject(definition.allowed).required_keys ?? [];

    if ([...keys].sort().join(',') === 'bn,en' || isBilingual(sample)) {
        return 'bilingual';
    }

    if (isRatePair(sample)) {
        return 'rate';
    }

    if (
        isObject(sample) &&
        Object.keys(sample).length > 0 &&
        Object.values(sample).every((item) => isRatePair(item))
    ) {
        return 'rates';
    }

    if (keys.length > 0 && isObject(sample)) {
        const items = keys.map((key) => sample[key]);

        if (
            items.every(
                (item) =>
                    typeof item === 'string' && /^\d{2}:\d{2}$/.test(item),
            )
        ) {
            return 'times';
        }

        if (items.every((item) => typeof item === 'number')) {
            return 'intmap';
        }
    }

    return 'text';
}

/** Which boxes hold something that is not a value, and whether the person asked to go on with it. */
const Unreadable = createContext<{
    note: (box: string, is: boolean) => void;
    isAsked: boolean;
}>({ note: () => {}, isAsked: false });

/** Says that a box holds something that is not a value. True when its words are to be shown. */
function useUnreadable(is: boolean): boolean {
    const { note, isAsked } = useContext(Unreadable);
    const box = useId();

    useEffect(() => {
        note(box, is);

        return () => note(box, false);
    }, [note, box, is]);

    return is && isAsked;
}

function parseWhole(text: string): number | null {
    const clean = applyDigits(text, 'latin').trim();

    return /^-?\d{1,12}$/.test(clean) ? Number(clean) : null;
}

function parsePercent(text: string): number | null {
    const clean = applyDigits(text, 'latin').trim();

    if (!/^\d{1,3}(\.\d{1,2})?$/.test(clean)) {
        return null;
    }

    return Math.round(Number(clean) * 100);
}

/** A number typed as text; the parent gets the parsed number only when the text reads as one. */
function NumberText({
    label,
    value,
    onValue,
    toText = (n) => String(n),
    parse = parseWhole,
    refusal,
    error,
    disabled,
    inputMode = 'numeric',
}: {
    label: string;
    value: number | null;
    onValue: (value: number) => void;
    toText?: (value: number) => string;
    parse?: (text: string) => number | null;
    /** The words for a text that is no number of this kind, when it is not a whole number that is asked for. */
    refusal?: string;
    error?: string;
    disabled?: boolean;
    inputMode?: 'numeric' | 'decimal';
}) {
    const { t } = useI18n();
    const [text, setText] = useState(value === null ? '' : toText(value));
    const [seen, setSeen] = useState(value);
    // A setting without a value may stay without one.
    const isRefused = useUnreadable(
        parse(text) === null && !(value === null && text.trim() === ''),
    );

    // The parent moved the value (prefill, reset): show it unless the box already means it.
    if (value !== seen) {
        setSeen(value);

        if (parse(text) !== value) {
            setText(value === null ? '' : toText(value));
        }
    }

    return (
        <FormField
            label={label}
            error={
                isRefused
                    ? (refusal ?? t('admin_settings.error.whole_number'))
                    : error
            }
            disabled={disabled}
        >
            {(control) => (
                <TextInput
                    {...control}
                    inputMode={inputMode}
                    value={text}
                    disabled={disabled}
                    onChange={(event) => {
                        const typed = event.target.value;
                        setText(typed);
                        const parsed = parse(typed);

                        if (parsed !== null) {
                            onValue(parsed);
                        }
                    }}
                />
            )}
        </FormField>
    );
}

function Group({
    legend,
    error,
    children,
}: {
    legend: string;
    error?: string;
    children: ReactNode;
}) {
    const errorId = useId();

    return (
        <fieldset
            className="flex min-w-0 flex-col gap-3"
            aria-describedby={error ? errorId : undefined}
        >
            <legend className="mb-2 text-label text-text-primary">
                {legend}
            </legend>
            {children}
            {error ? <FieldError id={errorId}>{error}</FieldError> : null}
        </fieldset>
    );
}

function JsonText({
    label,
    value,
    onChange,
    error,
    disabled,
}: {
    label: string;
    value: SettingValue;
    onChange: (value: SettingValue) => void;
    error?: string;
    disabled?: boolean;
}) {
    const { t } = useI18n();
    const [text, setText] = useState(JSON.stringify(value, null, 2));
    const [invalid, setInvalid] = useState(false);
    useUnreadable(invalid);

    return (
        <FormField
            label={label}
            error={invalid ? t('admin_settings.json.invalid') : error}
            disabled={disabled}
        >
            {(control) => (
                <Textarea
                    {...control}
                    rows={6}
                    className="font-mono"
                    value={text}
                    disabled={disabled}
                    onChange={(event) => {
                        setText(event.target.value);

                        try {
                            onChange(
                                JSON.parse(event.target.value) as SettingValue,
                            );
                            setInvalid(false);
                        } catch {
                            setInvalid(true);
                        }
                    }}
                />
            )}
        </FormField>
    );
}

function IntList({
    legend,
    value,
    onChange,
    error,
    disabled,
}: {
    legend: string;
    value: number[];
    onChange: (value: SettingValue) => void;
    error?: string;
    disabled?: boolean;
}) {
    const { t } = useI18n();
    const [adding, setAdding] = useState('');
    const [isRefused, setIsRefused] = useState(false);
    const isLeftOut = useUnreadable(adding.trim() !== '');
    const isWhole = parseWhole(adding) !== null;
    const add = () => {
        const parsed = parseWhole(adding);

        if (parsed === null) {
            setIsRefused(true);

            return;
        }

        onChange([...value, parsed]);
        setAdding('');
    };

    return (
        <Group legend={legend} error={error}>
            <ul className="flex flex-wrap gap-2">
                {value.map((item, index) => (
                    <li
                        key={`${item}-${index}`}
                        className="inline-flex items-center gap-1 rounded-md bg-surface-sunken py-1 pr-1 pl-3 text-label text-text-primary"
                    >
                        {item}
                        <Button
                            variant="ghost"
                            size="sm"
                            disabled={disabled}
                            aria-label={t('admin_settings.list.remove', {
                                item,
                            })}
                            onClick={() =>
                                onChange(value.filter((_, at) => at !== index))
                            }
                        >
                            <Icon icon={X} size="sm" />
                        </Button>
                    </li>
                ))}
            </ul>
            <div className="flex flex-wrap items-end gap-2">
                <FormField
                    label={t('admin_settings.list.add_label')}
                    error={
                        (isRefused || isLeftOut) && !isWhole
                            ? t('admin_settings.error.whole_number')
                            : isLeftOut
                              ? t('admin_settings.list.not_added')
                              : undefined
                    }
                    disabled={disabled}
                    className="min-w-0 flex-1"
                >
                    {(control) => (
                        <TextInput
                            {...control}
                            inputMode="numeric"
                            value={adding}
                            disabled={disabled}
                            onChange={(event) => {
                                setAdding(event.target.value);
                                setIsRefused(false);
                            }}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    add();
                                }
                            }}
                        />
                    )}
                </FormField>
                <Button variant="secondary" disabled={disabled} onClick={add}>
                    {t('admin_settings.list.add')}
                </Button>
            </div>
        </Group>
    );
}

function JsonEditor({
    definition,
    value,
    onChange,
    error,
    disabled,
}: SettingEditorProps) {
    const { t } = useI18n();
    const legend = t('admin_settings.editor.value');
    const shape = jsonShape(definition, value);
    const current = value ?? definition.default;
    const keys = allowedObject(definition.allowed).required_keys ?? [];

    switch (shape) {
        case 'bilingual': {
            const text = isBilingual(current) ? current : { bn: '', en: '' };

            return (
                <Group legend={legend} error={error}>
                    {(['bn', 'en'] as const).map((locale) => (
                        <FormField
                            key={locale}
                            label={t(`admin_settings.json.${locale}`)}
                            disabled={disabled}
                        >
                            {(control) => (
                                <Textarea
                                    {...control}
                                    rows={3}
                                    value={text[locale]}
                                    disabled={disabled}
                                    onChange={(event) =>
                                        onChange({
                                            ...text,
                                            [locale]: event.target.value,
                                        })
                                    }
                                />
                            )}
                        </FormField>
                    ))}
                </Group>
            );
        }
        case 'rate': {
            const pair = isRatePair(current) ? current : [0, 0];

            return (
                <Group legend={legend} error={error}>
                    <RatePair
                        pair={pair}
                        onChange={onChange}
                        disabled={disabled}
                    />
                </Group>
            );
        }
        case 'rates': {
            const pairs = isObject(current) ? current : {};

            return (
                <Group legend={legend} error={error}>
                    {Object.entries(pairs).map(([name, pair]) => (
                        <fieldset key={name} className="flex flex-col gap-3">
                            <legend className="mb-1 font-mono text-small text-text-secondary">
                                {name}
                            </legend>
                            <RatePair
                                pair={isRatePair(pair) ? pair : [0, 0]}
                                disabled={disabled}
                                onChange={(next) =>
                                    onChange({ ...pairs, [name]: next })
                                }
                            />
                        </fieldset>
                    ))}
                </Group>
            );
        }
        case 'times': {
            const times = isObject(current) ? current : {};

            return (
                <Group legend={legend} error={error}>
                    {keys.map((key) => (
                        <FormField key={key} label={key} disabled={disabled}>
                            {(control) => (
                                <TextInput
                                    {...control}
                                    inputMode="numeric"
                                    placeholder="HH:MM"
                                    value={
                                        typeof times[key] === 'string'
                                            ? times[key]
                                            : ''
                                    }
                                    disabled={disabled}
                                    onChange={(event) =>
                                        onChange({
                                            ...times,
                                            [key]: event.target.value,
                                        })
                                    }
                                />
                            )}
                        </FormField>
                    ))}
                </Group>
            );
        }
        case 'intmap': {
            const map = isObject(current) ? current : {};

            return (
                <Group legend={legend} error={error}>
                    {keys.map((key) => (
                        <NumberText
                            key={key}
                            label={key}
                            value={
                                typeof map[key] === 'number' ? map[key] : null
                            }
                            disabled={disabled}
                            onValue={(n) => onChange({ ...map, [key]: n })}
                        />
                    ))}
                </Group>
            );
        }
        default:
            return (
                <JsonText
                    label={t('admin_settings.json.text')}
                    value={current}
                    onChange={onChange}
                    error={error}
                    disabled={disabled}
                />
            );
    }
}

function RatePair({
    pair,
    onChange,
    disabled,
}: {
    pair: number[];
    onChange: (value: SettingValue) => void;
    disabled?: boolean;
}) {
    const { t } = useI18n();

    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <NumberText
                label={t('admin_settings.json.requests')}
                value={pair[0] ?? null}
                disabled={disabled}
                onValue={(n) => onChange([n, pair[1] ?? 0])}
            />
            <NumberText
                label={t('admin_settings.json.minutes')}
                value={pair[1] ?? null}
                disabled={disabled}
                onValue={(n) => onChange([pair[0] ?? 0, n])}
            />
        </div>
    );
}

/** Whole taka. The words of the money field itself, when it has some. */
function MoneyValue({
    label,
    value,
    onChange,
    error,
    disabled,
}: {
    label: string;
    value: number | null;
    onChange: (value: SettingValue) => void;
    error?: string;
    disabled?: boolean;
}) {
    const { t } = useI18n();
    const [wrong, setWrong] = useState<string | null>(null);
    const [seen, setSeen] = useState(value);

    // The parent moved the value (another target, reset): the box shows that one.
    if (value !== seen) {
        setSeen(value);
        setWrong(null);
    }

    const isRefused = useUnreadable(wrong !== null);

    return (
        <FormField
            label={label}
            error={isRefused && wrong !== null ? wrong : error}
            disabled={disabled}
        >
            {(control) => (
                <MoneyInput
                    {...control}
                    value={value}
                    disabled={disabled}
                    onValueChange={(result) => {
                        if (result.value === null) {
                            setWrong(
                                result.error ??
                                    t('admin_settings.error.whole_number'),
                            );
                        } else {
                            setWrong(null);
                            onChange(result.value);
                        }
                    }}
                />
            )}
        </FormField>
    );
}

export type SettingEditorHandle = {
    /** False when a box holds something that is not a value: it says so then, and has the focus. */
    isReadable: () => boolean;
};

export type SettingEditorProps = {
    definition: SettingDefinitionProp;
    value: SettingValue;
    onChange: (value: SettingValue) => void;
    /** The server's words for this value (422 `value`). */
    error?: string;
    disabled?: boolean;
};

export function SettingEditor({
    ref,
    ...props
}: SettingEditorProps & { ref?: Ref<SettingEditorHandle> }) {
    const fields = useRef<HTMLDivElement>(null);
    const wrong = useRef(new Set<string>());
    const [isAsked, setIsAsked] = useState(false);
    /** Counts the refusals: each one brings the focus. */
    const [refusals, setRefusals] = useState(0);

    const unreadable = useMemo(
        () => ({
            isAsked,
            note: (box: string, is: boolean) => {
                if (is) {
                    wrong.current.add(box);
                } else {
                    wrong.current.delete(box);
                }
            },
        }),
        [isAsked],
    );

    useImperativeHandle(ref, () => ({
        isReadable: () => {
            const isFine = wrong.current.size === 0;

            setIsAsked(!isFine);

            if (!isFine) {
                setRefusals((count) => count + 1);
            }

            return isFine;
        },
    }));

    useEffect(() => {
        if (refusals > 0) {
            fields.current
                ?.querySelector<HTMLElement>('[aria-invalid="true"]')
                ?.focus();
        }
    }, [refusals]);

    return (
        <Unreadable value={unreadable}>
            <div ref={fields}>
                <ValueEditor {...props} />
            </div>
        </Unreadable>
    );
}

function ValueEditor(props: SettingEditorProps) {
    const { definition, value, onChange, error, disabled } = props;
    const { t } = useI18n();
    const plainLabel = t('admin_settings.editor.value');

    switch (definition.type) {
        case 'bool':
            return (
                <div className="flex flex-col gap-1">
                    <Switch
                        label={plainLabel}
                        checked={value === true}
                        disabled={disabled}
                        onCheckedChange={(checked) => onChange(checked)}
                    />
                    {error ? (
                        <FieldError id={`${definition.key}-error`}>
                            {error}
                        </FieldError>
                    ) : null}
                </div>
            );
        case 'int':
        case 'duration': {
            const unit = unitOf(definition.key);

            return (
                <NumberText
                    label={
                        unit
                            ? t('admin_settings.editor.value_unit', {
                                  unit: t(`admin_settings.unit_name.${unit}`),
                              })
                            : plainLabel
                    }
                    value={typeof value === 'number' ? value : null}
                    onValue={onChange}
                    error={error}
                    disabled={disabled}
                />
            );
        }
        case 'bp':
            return (
                <NumberText
                    label={t('admin_settings.editor.value_unit', {
                        unit: t('admin_settings.unit_name.percent'),
                    })}
                    value={typeof value === 'number' ? value : null}
                    onValue={onChange}
                    toText={bpToPercent}
                    parse={parsePercent}
                    refusal={t('admin_settings.error.percent')}
                    inputMode="decimal"
                    error={error}
                    disabled={disabled}
                />
            );
        case 'money_taka':
            return (
                <MoneyValue
                    label={t('admin_settings.editor.value_unit', {
                        unit: t('admin_settings.unit_name.taka'),
                    })}
                    value={typeof value === 'number' ? value : null}
                    onChange={onChange}
                    error={error}
                    disabled={disabled}
                />
            );
        case 'enum':
            return (
                <FormField label={plainLabel} error={error} disabled={disabled}>
                    {(control) => (
                        <Select
                            {...control}
                            value={typeof value === 'string' ? value : ''}
                            disabled={disabled}
                            options={allowedList(definition.allowed).map(
                                (item) => ({
                                    value: item,
                                    label: item,
                                }),
                            )}
                            onChange={(event) => onChange(event.target.value)}
                        />
                    )}
                </FormField>
            );
        case 'text_list': {
            const offered =
                definition.key === 'two_step.roles_may_disable'
                    ? allowedList(definition.allowed).filter((item) =>
                          (MAY_DISABLE_TWO_STEP as readonly string[]).includes(
                              item,
                          ),
                      )
                    : allowedList(definition.allowed);
            const chosen = Array.isArray(value) ? value.map(String) : [];
            const labelOf = (item: string) =>
                (MAY_DISABLE_TWO_STEP as readonly string[]).includes(item)
                    ? t(`admin_settings.role.${item}`)
                    : item;

            if (offered.length === 0) {
                return (
                    <JsonText
                        label={t('admin_settings.json.text')}
                        value={value}
                        onChange={onChange}
                        error={error}
                        disabled={disabled}
                    />
                );
            }

            return (
                <Group legend={plainLabel} error={error}>
                    {offered.map((item) => (
                        <Checkbox
                            key={item}
                            label={labelOf(item)}
                            checked={chosen.includes(item)}
                            disabled={disabled}
                            onCheckedChange={(checked) =>
                                onChange(
                                    offered.filter((option) =>
                                        option === item
                                            ? checked === true
                                            : chosen.includes(option),
                                    ),
                                )
                            }
                        />
                    ))}
                </Group>
            );
        }
        case 'int_list':
            return (
                <IntList
                    legend={plainLabel}
                    value={
                        Array.isArray(value)
                            ? value.filter(
                                  (item): item is number =>
                                      typeof item === 'number',
                              )
                            : []
                    }
                    onChange={onChange}
                    error={error}
                    disabled={disabled}
                />
            );
        case 'json':
            return <JsonEditor {...props} />;
        case 'file':
            return null;
        default:
            return (
                <FormField label={plainLabel} error={error} disabled={disabled}>
                    {(control) => (
                        <TextInput
                            {...control}
                            value={typeof value === 'string' ? value : ''}
                            disabled={disabled}
                            onChange={(event) => onChange(event.target.value)}
                        />
                    )}
                </FormField>
            );
    }
}
