// The kind of a paper: its icon and its word, never the icon alone.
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
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { VaultItemKind } from '@/types/vault-pages';

const icons: Record<VaultItemKind, LucideIcon> = {
    report: FileText,
    image: Image,
    prescription: Pill,
    consult_note: Stethoscope,
    lab_result: FlaskConical,
    discharge: ClipboardPlus,
    other: File,
};

export function PaperKind({ kind }: { kind: VaultItemKind }) {
    const { t } = useI18n();

    return (
        <span className="inline-flex items-center gap-2">
            <Icon icon={icons[kind]} size="sm" tone="primary" />
            {t(`console_vault.kind.${kind}`)}
        </span>
    );
}
