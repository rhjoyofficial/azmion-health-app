// The live preview of AD-38 (plan-WP-09 decision 27, spec/06 AD-38): the patient app, the doctor
// app, the website header and the prescription (DOC-01) header, painted inside ONE container
// that carries the CSS variables the server's preview answered (ColourScale). Only custom
// properties (`--name`) pass into that container's style, so nothing outside it changes and no
// colour value is ever written in this file: the parts paint with the kit's semantic tokens,
// which read those variables.
import type { CSSProperties, ReactNode } from 'react';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';

/** The bundled Dorodi mark (WP-06 R13): shown while no logo is saved. */
export const BUNDLED_MARK_URL = '/brand/dorodi-mark-full-colour.svg';

function scopedStyle(cssVars: Record<string, string>): CSSProperties {
    return Object.fromEntries(
        Object.entries(cssVars).filter(([name]) => name.startsWith('--')),
    ) as CSSProperties;
}

function Place({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-2">
            <p className="text-overline text-text-secondary">{label}</p>
            {children}
        </div>
    );
}

export function BrandPreview({
    name,
    logoUrl,
    supportPhone,
    cssVars,
    className,
}: {
    name: string;
    logoUrl: string | null;
    supportPhone: string;
    cssVars: Record<string, string>;
    className?: string;
}) {
    const { t } = useI18n();
    const logo = (
        <img
            src={logoUrl ?? BUNDLED_MARK_URL}
            alt={name}
            className="size-8 shrink-0 object-contain"
        />
    );

    return (
        <div
            data-testid="brand-preview-scope"
            // app.css [data-brand-scope]: the theme tokens resolve against the scales set here.
            data-brand-scope=""
            style={scopedStyle(cssVars)}
            className={cn('grid gap-4 md:grid-cols-2', className)}
        >
            <Place label={t('admin_brand.preview.patient_app')}>
                <div className="flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4">
                    <div className="flex items-center gap-2">
                        {logo}
                        <span className="text-body-strong text-text-primary">
                            {name}
                        </span>
                    </div>
                    <span className="inline-flex min-h-touch items-center self-start rounded-md bg-surface-primary px-4 text-button text-text-on-primary">
                        {t('admin_brand.preview.book')}
                    </span>
                    <div className="flex flex-wrap gap-2">
                        <span className="rounded-sm bg-surface-ai-subtle px-2 py-1 text-caption text-text-ai">
                            {t('admin_brand.preview.ai')}
                        </span>
                        <span className="rounded-sm bg-surface-perk-subtle px-2 py-1 text-caption text-text-perk">
                            {t('admin_brand.preview.perk')}
                        </span>
                    </div>
                    <p className="text-small text-text-danger">
                        {t('admin_brand.preview.error')}
                    </p>
                </div>
            </Place>
            <Place label={t('admin_brand.preview.doctor_app')}>
                <div className="flex flex-col gap-3 rounded-lg border border-border-default bg-surface-card p-4">
                    <div className="flex items-center gap-2">
                        {logo}
                        <span className="text-body-strong text-text-primary">
                            {name}
                        </span>
                    </div>
                    <p className="text-body text-text-secondary">
                        {t('admin_brand.preview.queue')}
                    </p>
                    <a
                        href="#brand-preview"
                        onClick={(event) => event.preventDefault()}
                        className="text-label text-text-link underline underline-offset-4"
                    >
                        {t('admin_brand.preview.link')}
                    </a>
                </div>
            </Place>
            <Place label={t('admin_brand.preview.website')}>
                <div className="flex items-center justify-between gap-3 rounded-lg bg-surface-primary p-4">
                    <div className="flex items-center gap-2">
                        {/* A light tile: a teal mark would vanish on the teal bar. */}
                        <span className="flex rounded-md bg-surface-card p-1">
                            {logo}
                        </span>
                        <span className="text-body-strong text-text-on-primary">
                            {name}
                        </span>
                    </div>
                    <span className="text-small text-text-on-primary">
                        {supportPhone}
                    </span>
                </div>
            </Place>
            <Place label={t('admin_brand.preview.prescription')}>
                <div className="flex items-center justify-between gap-3 rounded-lg border-t-4 border-border-default bg-surface-card p-4">
                    <div className="flex items-center gap-2">
                        {logo}
                        <span className="text-body-strong text-text-primary">
                            {name}
                        </span>
                    </div>
                    <span className="text-small text-text-secondary">
                        {t('admin_brand.preview.support', {
                            phone: supportPhone,
                        })}
                    </span>
                </div>
            </Place>
        </div>
    );
}
