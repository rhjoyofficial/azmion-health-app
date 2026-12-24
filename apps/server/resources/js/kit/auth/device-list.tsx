// The device list (FR-ACC-13, plan-WP-07 decisions 21, 22, R4): every browser or app install
// that holds this account, signed in now or signed out but still trusted, with the last activity
// in Dhaka time (BR-12). Another device can be signed out (its trust ends: the next sign-in there
// asks the code and the PIN again); "Sign out all other devices" ends every other one.
// The DELETE URL of each row comes from the props by id; the page never builds it.
import { LogOut, Monitor, Smartphone } from 'lucide-react';
import { useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import type { DeviceRow } from '@/types/auth-pages';
import { sendAction } from './step-up-dialog';
import type { RunAction } from './step-up-dialog';

const defaultRun: RunAction = (action, options = {}) =>
    sendAction(action, {
        onSuccess: (page) => options.onSuccess?.(page),
        onError: (errors) => options.onError?.(errors),
        onFinish: () => options.onFinish?.(),
    });

function DeviceItem({
    device,
    revokeUrl,
    onRevoke,
}: {
    device: DeviceRow;
    revokeUrl: string | undefined;
    onRevoke: (device: DeviceRow, url: string) => void;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const nameId = useId();
    const app =
        device.app === 'web'
            ? t('auth.devices.app_web')
            : device.app === 'patient_app'
              ? t('auth.devices.app_patient')
              : t('auth.devices.app_doctor');
    const platform =
        device.platform === 'android'
            ? t('auth.devices.platform_android')
            : device.platform === 'ios'
              ? t('auth.devices.platform_ios')
              : t('auth.devices.platform_web');

    return (
        <li className="flex items-start gap-3 border-b border-border-default py-4 last:border-b-0">
            <Icon
                icon={device.platform === 'web' ? Monitor : Smartphone}
                tone="default"
                className="mt-0.5"
            />
            {/* The words ask for three fifths of the row: where the button does not fit beside that (a
                phone), it goes to a line of its own under them. */}
            <div className="flex min-w-0 flex-1 flex-wrap items-start gap-3">
                <div className="flex min-w-0 grow basis-3/5 flex-col gap-1">
                    <p
                        id={nameId}
                        className="text-body-strong break-words text-text-primary"
                    >
                        {device.name}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {device.isThisDevice ? (
                            <Badge tone="primary">
                                {t('auth.this_device')}
                            </Badge>
                        ) : null}
                        {device.state === 'signed_in' ? (
                            <Badge tone="success">
                                {t('auth.devices.signed_in')}
                            </Badge>
                        ) : (
                            <Badge tone="neutral">
                                {t('auth.devices.signed_out')}
                            </Badge>
                        )}
                    </div>
                    <p className="text-caption-regular text-text-secondary">
                        {app} · {platform}
                    </p>
                    <p className="text-caption-regular text-text-secondary">
                        {t('auth.devices.last_active', {
                            time: format.dateTime(device.lastSeenAt),
                        })}
                    </p>
                    <p className="text-caption-regular text-text-secondary">
                        {t('auth.devices.signed_in_at', {
                            time: format.dateTime(device.signedInAt),
                        })}
                        {device.ipMasked ? (
                            <>
                                {' · '}
                                {t('auth.devices.network', {
                                    ip: device.ipMasked,
                                })}
                            </>
                        ) : null}
                    </p>
                </div>
                {!device.isThisDevice && revokeUrl ? (
                    <Button
                        variant="secondary"
                        size="sm"
                        icon={LogOut}
                        aria-describedby={nameId}
                        // Large text on a small phone: the words of the button wrap inside the row.
                        className="max-w-full py-1.5 whitespace-normal"
                        onClick={() => onRevoke(device, revokeUrl)}
                    >
                        {t('auth.sign_out_device')}
                    </Button>
                ) : null}
            </div>
        </li>
    );
}

export function DeviceList({
    devices,
    revokeUrls,
    signOutOthersUrl,
    run = defaultRun,
}: {
    devices: DeviceRow[];
    /** Device id => its DELETE URL (`actions.revokeDevice`). */
    revokeUrls: Record<string, string>;
    signOutOthersUrl: string;
    /** Sends an action (the security page passes its step-up aware sender). */
    run?: RunAction;
}) {
    const { t } = useI18n();
    const headingId = useId();
    const [target, setTarget] = useState<{
        device: DeviceRow;
        url: string;
    } | null>(null);
    const [othersOpen, setOthersOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const ordered = [...devices].sort(
        (a, b) => Number(b.isThisDevice) - Number(a.isThisDevice),
    );
    const others = devices.filter((device) => !device.isThisDevice);

    const finish = {
        onFinish: () => setBusy(false),
        onSuccess: () => {
            setTarget(null);
            setOthersOpen(false);
        },
        onDeferred: () => {
            setTarget(null);
            setOthersOpen(false);
        },
    };

    return (
        <section aria-labelledby={headingId} className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 id={headingId} className="text-h2 text-text-primary">
                    {t('auth.devices')}
                </h2>
                {others.length > 0 ? (
                    <Button
                        variant="secondary"
                        size="sm"
                        className="max-w-full py-1.5 whitespace-normal"
                        onClick={() => setOthersOpen(true)}
                    >
                        {t('auth.sign_out_others')}
                    </Button>
                ) : null}
            </div>
            <p className="text-body text-text-secondary">
                {t('auth.devices.intro')}
            </p>
            {ordered.length === 0 ? (
                <StateBlock
                    kind="empty"
                    title={t('auth.devices.empty_title')}
                    message={t('auth.devices.empty_body')}
                />
            ) : (
                <ul aria-labelledby={headingId}>
                    {ordered.map((device) => (
                        <DeviceItem
                            key={device.id}
                            device={device}
                            revokeUrl={revokeUrls[device.id]}
                            onRevoke={(row, url) =>
                                setTarget({ device: row, url })
                            }
                        />
                    ))}
                </ul>
            )}
            <ConfirmDialog
                open={target !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setTarget(null);
                    }
                }}
                tone="danger"
                title={t('auth.devices.revoke_title', {
                    name: target?.device.name ?? '',
                })}
                description={t('auth.devices.revoke_body')}
                confirmLabel={t('auth.sign_out_device')}
                busy={busy}
                onConfirm={() => {
                    if (target) {
                        setBusy(true);
                        run({ method: 'delete', url: target.url }, finish);
                    }
                }}
            />
            <ConfirmDialog
                open={othersOpen}
                onOpenChange={setOthersOpen}
                tone="danger"
                title={t('auth.devices.others_title')}
                description={t('auth.devices.others_body', {
                    count: others.length,
                })}
                confirmLabel={t('auth.sign_out_others')}
                busy={busy}
                onConfirm={() => {
                    setBusy(true);
                    run({ method: 'post', url: signOutOthersUrl }, finish);
                }}
            />
        </section>
    );
}
