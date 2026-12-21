// AD-33 setting change confirm (plan-WP-09 decisions 8 and 9; Figma 73:24637): the heading, the
// key, the old and the new value side by side, the reason (required, at most 500), "When it
// applies" with the effect note and the scheduled time, the warnings of decision 8 (shown, never
// blocking: they go back as `confirmWarnings`) and, when the definition asks for it, the note that
// the save asks for the PIN or authenticator code again. Problems never reach this dialog: the
// page shows them and does not open it.
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { useI18n } from '@/kit/i18n/i18n';
import { useFormat } from '@/kit/i18n/hooks';
import type {
    SettingDefinitionProp,
    SettingPreview,
    SettingValue,
} from '@/types/admin-pages';
import { ValueView } from './value-view';

export const REASON_RULE = { minLength: 1, maxLength: 500 } as const;

export function SettingConfirmDialog({
    open,
    onOpenChange,
    definition,
    oldValue,
    preview,
    scheduled,
    stepUp,
    busy = false,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    definition: SettingDefinitionProp;
    oldValue: SettingValue | undefined;
    preview: SettingPreview;
    /** True when the person chose "Schedule for later". */
    scheduled: boolean;
    stepUp: boolean;
    busy?: boolean;
    onConfirm: (reason: string) => void;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            title={t('admin_settings.confirm.title', {
                name: definition.label[locale],
            })}
            confirmLabel={t('admin_common.save_change')}
            onConfirm={(reason) => onConfirm(reason ?? '')}
            busy={busy}
            reasonRequired={{
                ...REASON_RULE,
                label: t('admin_common.reason.label'),
            }}
        >
            <p className="font-mono text-small break-all text-text-secondary">
                {definition.key}
            </p>
            <div className="grid gap-3 sm:grid-cols-2">
                <div className="flex flex-col gap-1 rounded-md bg-surface-sunken p-3">
                    <span className="text-caption text-text-secondary">
                        {t('admin_settings.confirm.old')}
                    </span>
                    <ValueView
                        type={definition.type}
                        value={oldValue}
                        settingKey={definition.key}
                    />
                </div>
                <div className="flex flex-col gap-1 rounded-md bg-surface-sunken p-3">
                    <span className="text-caption text-text-secondary">
                        {t('admin_settings.confirm.new')}
                    </span>
                    <ValueView
                        type={definition.type}
                        value={preview.value}
                        settingKey={definition.key}
                    />
                </div>
            </div>
            <Alert tone="info" title={t('admin_settings.confirm.when')}>
                <p>{t(`admin_settings.effect.${preview.effect}`)}</p>
                {scheduled ? (
                    <p>
                        {t('admin_settings.scheduled_for', {
                            date: format.date(preview.effectiveFrom),
                        })}{' '}
                        {t('admin_settings.scheduled.at', {
                            time: format.time(preview.effectiveFrom),
                        })}
                    </p>
                ) : null}
            </Alert>
            {preview.warnings.length > 0 ? (
                <Alert
                    tone="warning"
                    title={t('admin_settings.warnings.title')}
                >
                    <ul className="flex list-disc flex-col gap-1 pl-5">
                        {preview.warnings.map((warning) => (
                            <li key={warning}>{warning}</li>
                        ))}
                    </ul>
                </Alert>
            ) : null}
            {stepUp ? (
                <p className="text-small text-text-secondary">
                    {t('admin_common.step_up.note')}
                </p>
            ) : null}
        </ConfirmDialog>
    );
}
