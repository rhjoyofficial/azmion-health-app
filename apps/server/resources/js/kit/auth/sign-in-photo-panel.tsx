// The photo panel of the sign-in pages (owner decision 14 Dec 2026; Figma WB-14, DC-01, AD-01):
// a photo beside the form from 1024 px (Tailwind `lg`), hidden on smaller screens, where the lazy
// photo is then never fetched. The patient and console panels carry their words on a card over
// the photo; the admin panel is dark, its words in white over the photo scrim token
// (surface-scrim-photo, AA at the photo's lightest spot). The photo is decorative (alt=""); the
// words and the photo credit are readable text. Photos: public/images/sign-in/, AVIF then WebP,
// 720 px wide and the largest size the source allows (screens.md has the conversion line).
import { BrandLogo } from '@/kit/navigation/brand-logo';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { AuthSurface } from '@/types/auth-pages';

/** The intrinsic size of the 1x photo (4:5); the panel crops it to fit (object-cover). */
export const PHOTO_PANEL_WIDTH = 720;
export const PHOTO_PANEL_HEIGHT = 900;

type PanelContent = {
    /** File name stem under /images/sign-in/. */
    photo: string;
    /** The width of the large file (the source crop, so 2x on most screens). */
    largeWidth: number;
    overline: string | null;
    title: string;
    body: string;
};

const content: Record<AuthSurface, PanelContent> = {
    patient_web: {
        photo: 'patient',
        largeWidth: 852,
        overline: null,
        title: 'auth.photo_panel.patient_title',
        body: 'auth.photo_panel.patient_body',
    },
    console: {
        photo: 'console',
        largeWidth: 1064,
        overline: 'auth.photo_panel.console_overline',
        title: 'auth.photo_panel.console_title',
        body: 'auth.photo_panel.console_body',
    },
    admin: {
        photo: 'admin',
        largeWidth: 1064,
        overline: null,
        title: 'auth.photo_panel.admin_title',
        body: 'auth.photo_panel.admin_body',
    },
};

function srcSet(photo: string, largeWidth: number, format: string): string {
    return `/images/sign-in/${photo}-${PHOTO_PANEL_WIDTH}.${format} ${PHOTO_PANEL_WIDTH}w, /images/sign-in/${photo}-${largeWidth}.${format} ${largeWidth}w`;
}

export function SignInPhotoPanel({
    surface,
    className,
}: {
    surface: AuthSurface;
    className?: string;
}) {
    const { t } = useI18n();
    const panel = content[surface];
    const dark = surface === 'admin';

    const words = (
        <>
            {panel.overline ? (
                <p className="text-overline text-text-secondary">
                    {t(panel.overline)}
                </p>
            ) : null}
            <p
                className={cn(
                    dark
                        ? 'text-display text-text-on-inverse'
                        : 'text-h1 text-text-primary',
                )}
            >
                {t(panel.title)}
            </p>
            <p
                className={cn(
                    'text-body',
                    dark ? 'text-text-on-inverse' : 'text-text-secondary',
                )}
            >
                {t(panel.body)}
            </p>
            <p
                className={cn(
                    'text-caption-regular',
                    dark ? 'text-text-on-inverse' : 'text-text-secondary',
                )}
            >
                {t('auth.photo_panel.credit')}
            </p>
        </>
    );

    return (
        <div
            data-photo-panel={dark ? 'dark' : 'light'}
            className={cn(
                'relative hidden overflow-hidden lg:flex lg:flex-col lg:justify-end lg:p-12',
                dark ? 'bg-surface-inverse-deep' : 'bg-surface-sunken',
                className,
            )}
        >
            <picture>
                <source
                    type="image/avif"
                    srcSet={srcSet(panel.photo, panel.largeWidth, 'avif')}
                    sizes="50vw"
                />
                <source
                    type="image/webp"
                    srcSet={srcSet(panel.photo, panel.largeWidth, 'webp')}
                    sizes="50vw"
                />
                <img
                    src={`/images/sign-in/${panel.photo}-${PHOTO_PANEL_WIDTH}.webp`}
                    alt=""
                    width={PHOTO_PANEL_WIDTH}
                    height={PHOTO_PANEL_HEIGHT}
                    loading="lazy"
                    decoding="async"
                    className="absolute inset-0 size-full object-cover"
                />
            </picture>
            {dark ? (
                <>
                    <div className="absolute inset-0 bg-surface-scrim-photo" />
                    <div className="relative flex max-w-[30rem] flex-col gap-3">
                        <BrandLogo size="md" tone="light" />
                        {words}
                    </div>
                </>
            ) : (
                <div className="relative flex max-w-[32.5rem] flex-col gap-2 rounded-lg bg-surface-card p-6 shadow-raised">
                    {words}
                </div>
            )}
        </div>
    );
}
