// The words the rule data screens share: the kind's title and line, the version status chip,
// a cell value as text, and a column name in the page's language.
import type { BadgeTone } from '@/kit/display/badge';
import type { StatusStyle } from '@/kit/display/status-badge';
import type { Translate } from '@/kit/i18n/i18n';
import type {
    Bilingual,
    RuleSetKindProp,
    RuleSetStatusProp,
} from '@/types/admin-pages';

const statusTones: Record<RuleSetStatusProp, BadgeTone> = {
    draft: 'neutral',
    in_review: 'info',
    active: 'success',
    retired: 'neutral',
};

/** The status chip of a version: Draft, In review, Active, Retired. */
export function statusMap(t: Translate): Record<string, StatusStyle> {
    return Object.fromEntries(
        (Object.keys(statusTones) as RuleSetStatusProp[]).map((status) => [
            status,
            {
                tone: statusTones[status],
                label: t(`admin_rules.status.${status}`),
            },
        ]),
    );
}

export function kindTitle(t: Translate, kind: RuleSetKindProp): string {
    return t(`admin_rules.kind.${kind}.title`);
}

export function kindLine(t: Translate, kind: RuleSetKindProp): string {
    return t(`admin_rules.kind.${kind}.line`);
}

/** A column name of a diff: the kind's word (group C's admin_rules.column.*), else the key. */
export function columnWord(
    t: Translate,
    kind: RuleSetKindProp,
    key: string,
): string {
    const wordKey = `admin_rules.column.${kind}.${key}`;
    const word = t(wordKey);

    return word === wordKey ? key : word;
}

export function bilingual(label: Bilingual, locale: 'bn' | 'en'): string {
    return label[locale] || label.en;
}

/** One cell as text: Yes / No for a bool, "None" for an empty cell. */
export function cellText(
    t: Translate,
    value: string | number | boolean | null | undefined,
): string {
    if (value === null || value === undefined || value === '') {
        return t('admin_common.none');
    }

    if (typeof value === 'boolean') {
        return value ? t('admin_common.yes') : t('admin_common.no');
    }

    return String(value);
}
