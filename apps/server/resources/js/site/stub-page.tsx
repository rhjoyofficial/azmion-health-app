// The body of a page that is not built yet (plan-WP-10, round 1): the shell and its heading, so that the
// routes and their tests find every page. E1 and E2 replace the pages one by one; the last one
// takes this file away.
import { Head } from '@inertiajs/react';
import { SiteShell } from './site-shell';

export function StubPage({ heading }: { heading: string }) {
    return (
        <SiteShell>
            <Head title={heading} />
            <div className="mx-auto w-full max-w-[90rem] px-20 py-10 max-xl:px-6 max-md:px-4">
                <h1 className="text-title break-words text-text-primary">
                    {heading}
                </h1>
            </div>
        </SiteShell>
    );
}
