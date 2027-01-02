// The thin line with 999 on top of a page (BR-10, FR-NTF-07). A file of its own, so a page that shows only the line does not carry the
// helplines and the hospitals of help-now.tsx.
import { Link } from '@inertiajs/react';
import { Siren } from 'lucide-react';
import { useId } from 'react';
import { Button } from '@/kit/actions/button';
import { wrapButton } from '@/kit/actions/wrap-button';
import { EMERGENCY_TEL } from '@/kit/feedback/emergency';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { cn } from '@/lib/utils';

/** 999 and the emergency page in one line, above everything else of a page. */
export function DangerLine({
    emergencyUrl,
    className,
}: {
    emergencyUrl: string;
    className?: string;
}) {
    const { t } = useI18n();
    const id = useId();

    return (
        <section
            aria-labelledby={id}
            className={cn(
                'flex flex-wrap items-center gap-2 rounded-md border-[1.5px] border-border-danger bg-surface-danger-subtle px-3 py-2',
                className,
            )}
        >
            <p
                id={id}
                className="flex min-w-0 grow items-center gap-2 text-body-strong text-text-danger"
            >
                <Icon icon={Siren} className="shrink-0" />
                {t('booking_find.danger_line.title')}
            </p>
            <Button
                asChild
                variant="danger"
                className={cn(wrapButton, 'grow sm:grow-0')}
            >
                <a href={EMERGENCY_TEL}>{t('booking_find.danger_line.call')}</a>
            </Button>
            <Button
                asChild
                variant="secondary"
                className={cn(wrapButton, 'grow sm:grow-0')}
            >
                {/* The help page of the website is no page of this area. */}
                {emergencyUrl.startsWith('/app/') ? (
                    <Link href={emergencyUrl}>
                        {t('booking_find.danger_line.help')}
                    </Link>
                ) : (
                    <a href={emergencyUrl}>
                        {t('booking_find.danger_line.help')}
                    </a>
                )}
            </Button>
        </section>
    );
}
