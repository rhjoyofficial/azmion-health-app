// How a paper looks in every list: the icon of its kind in a tinted circle, its title, and one line
// "kind · day · pages". The kinds a person may choose come first in a filter and are the choices of
// an upload (plan-WP-18 decision 17); the other two are written by a consultation or a lab.
import {
    ClipboardPlus,
    File,
    FileText,
    FlaskConical,
    Image,
    Pill,
    Stethoscope,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { UploadKind, VaultItemKind } from '@/types/vault-pages';

export const uploadKinds: readonly UploadKind[] = [
    'report',
    'image',
    'prescription',
    'discharge',
    'other',
];

const icons: Record<VaultItemKind, LucideIcon> = {
    report: FileText,
    image: Image,
    prescription: Pill,
    consult_note: Stethoscope,
    lab_result: FlaskConical,
    discharge: ClipboardPlus,
    other: File,
};

export function PaperIcon({ kind }: { kind: VaultItemKind }) {
    return (
        <span
            aria-hidden
            className="flex size-10 shrink-0 items-center justify-center rounded-full bg-surface-primary-subtle"
        >
            <Icon icon={icons[kind]} tone="primary" />
        </span>
    );
}

/** "Report · 01/12/2026 · 3 pages"; without a count where the list does not say one. */
export function usePaperLine(): (paper: {
    kind: VaultItemKind;
    occurredOn: string;
    pageCount?: number;
}) => string {
    const { t, digits } = useI18n();

    return ({ kind, occurredOn, pageCount = 0 }) =>
        [
            t(`vault_pages.kind.${kind}`),
            formatDate(occurredOn, { digits }),
            ...(pageCount > 0
                ? [t('vault_pages.pages', { count: pageCount })]
                : []),
        ].join(' · ');
}
