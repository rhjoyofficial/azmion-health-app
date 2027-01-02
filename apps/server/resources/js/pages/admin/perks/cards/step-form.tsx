// A new step, and the two names of one that is there. The key stands in papers and in the feed of the shop: it is
// written once.
import { useState } from 'react';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import type { useAdminRun } from '@/kit/layouts/admin-page';
import type {
    PerkPurpose,
    StepKind,
    StepMeasure,
    StepRow,
} from '@/types/perks-pages';
import { PerkSheet, PurposeField, WholeField, wholeOf } from '../parts';
import type { Fields } from '../parts';

type Run = ReturnType<typeof useAdminRun>['run'];
type Names = { name_bn: string; name_en: string };

const KEY = /^[a-z][a-z0-9_]{2,39}$/;

function NameFields({
    names,
    errors,
    onChange,
}: {
    names: Names;
    errors: Record<string, string>;
    onChange: (names: Names) => void;
}) {
    const { t } = useI18n();

    return (['name_bn', 'name_en'] as const).map((name) => (
        <FormField
            key={name}
            label={t(`perks_admin.field.${name}`)}
            error={errors[name]}
            required
        >
            {(control) => (
                <TextInput
                    {...control}
                    lang={name === 'name_bn' ? 'bn' : 'en'}
                    maxLength={60}
                    autoComplete="off"
                    value={names[name]}
                    onChange={(event) =>
                        onChange({ ...names, [name]: event.target.value })
                    }
                />
            )}
        </FormField>
    ));
}

function emptyNames(names: Names, words: string): Record<string, string> {
    return Object.fromEntries(
        Object.entries(names)
            .filter(([, value]) => value.trim() === '')
            .map(([name]) => [name, words]),
    );
}

const trimmed = (names: Names): Names => ({
    name_bn: names.name_bn.trim(),
    name_en: names.name_en.trim(),
});

export function NamesOfStep({
    row,
    run,
    onClose,
}: {
    row: StepRow;
    run: Run;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [names, setNames] = useState<Names>({
        name_bn: row.nameBn,
        name_en: row.nameEn,
    });

    return (
        <PerkSheet
            title={t('perks_admin.press.names')}
            description={t('perks_admin.steps.names_body')}
            submitLabel={t('perks_admin.save')}
            url={row.namesUrl ?? ''}
            run={run}
            read={() => {
                const wrong = emptyNames(names, t('perks_admin.wrong.name'));

                return Object.keys(wrong).length > 0
                    ? { wrong }
                    : { data: trimmed(names) };
            }}
            onClose={onClose}
        >
            {(errors) => (
                <NameFields names={names} errors={errors} onChange={setNames} />
            )}
        </PerkSheet>
    );
}

export function NewStep({
    kind,
    url,
    run,
    onClose,
}: {
    kind: StepKind;
    url: string;
    run: Run;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [names, setNames] = useState<Names>({ name_bn: '', name_en: '' });
    const [key, setKey] = useState('');
    const [percent, setPercent] = useState('');
    const [most, setMost] = useState('');
    const [measure, setMeasure] = useState<StepMeasure>('spend_taka');
    const [threshold, setThreshold] = useState('');
    const [appliesTo, setAppliesTo] = useState<PerkPurpose[]>(['booking']);

    const read = (): { data: Fields } | { wrong: Record<string, string> } => {
        const wrong = emptyNames(names, t('perks_admin.wrong.name'));
        const part = wholeOf(percent, 1, 100);
        const taka = wholeOf(most, 1, 100000);
        const from = wholeOf(threshold, 1, 100000000);

        if (!KEY.test(key)) {
            wrong.key = t('perks_admin.wrong.key');
        }

        if (part === null || Number.isNaN(part)) {
            wrong.discount_bp = t('perks_admin.wrong.percent');
        }

        if (taka !== null && Number.isNaN(taka)) {
            wrong.max_discount_taka = t('perks_admin.wrong.whole');
        }

        if (kind === 'loyalty' && (from === null || Number.isNaN(from))) {
            wrong.threshold = t('perks_admin.wrong.whole');
        }

        if (appliesTo.length === 0) {
            wrong.applies_to = t('perks_admin.wrong.applies_to');
        }

        return Object.keys(wrong).length > 0
            ? { wrong }
            : {
                  data: {
                      ...trimmed(names),
                      key,
                      discount_bp: (part ?? 0) * 100,
                      max_discount_taka: taka,
                      applies_to: appliesTo,
                      ...(kind === 'loyalty'
                          ? { measure, threshold: from }
                          : {}),
                  },
              };
    };

    return (
        <PerkSheet
            title={t(`perks_admin.steps.new_${kind}`)}
            description={t('perks_admin.steps.new_body')}
            submitLabel={t('perks_admin.save')}
            url={url}
            run={run}
            read={read}
            onClose={onClose}
        >
            {(errors) => (
                <>
                    <NameFields
                        names={names}
                        errors={errors}
                        onChange={setNames}
                    />
                    <FormField
                        label={t('perks_admin.field.key')}
                        hint={t(`perks_admin.hint.key_${kind}`)}
                        error={errors.key}
                        required
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                lang="en"
                                maxLength={40}
                                autoComplete="off"
                                value={key}
                                onChange={(event) => setKey(event.target.value)}
                            />
                        )}
                    </FormField>
                    <WholeField
                        label={t('perks_admin.field.percent')}
                        value={percent}
                        onChange={setPercent}
                        error={errors.discount_bp}
                        required
                    />
                    <WholeField
                        label={t('perks_admin.field.max_discount')}
                        hint={t('perks_admin.hint.max_discount')}
                        value={most}
                        onChange={setMost}
                        error={errors.max_discount_taka}
                    />
                    {kind === 'loyalty' ? (
                        <>
                            <RadioGroup
                                label={t('perks_admin.field.measure')}
                                name="measure"
                                value={measure}
                                onChange={setMeasure}
                                options={(
                                    ['spend_taka', 'paid_consults'] as const
                                ).map((one) => ({
                                    value: one,
                                    label: t(`perks_admin.measure.${one}`),
                                }))}
                            />
                            <WholeField
                                label={t(
                                    `perks_admin.field.threshold_${measure}`,
                                )}
                                value={threshold}
                                onChange={setThreshold}
                                error={errors.threshold}
                                required
                            />
                        </>
                    ) : null}
                    <PurposeField
                        value={appliesTo}
                        onChange={setAppliesTo}
                        error={errors.applies_to}
                    />
                </>
            )}
        </PerkSheet>
    );
}
