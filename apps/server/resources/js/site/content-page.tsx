// What every content page of the website starts with: the frame from the prop `site` and the title of
// the tab from the prop `seo`. The one place that names the title, so that the browser half of the
// server's head (plan-WP-10 decision 11, `serverHead` in app.tsx) can take it over in one line.
import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import type { SiteFrame, SiteSeo } from '@/types/site-pages';
import { SiteShell } from './site-shell';

export function ContentPage({
    site,
    seo,
    children,
}: {
    site: SiteFrame;
    seo: SiteSeo;
    children: ReactNode;
}) {
    return (
        <SiteShell frame={site}>
            <Head title={seo.title} />
            {children}
        </SiteShell>
    );
}
