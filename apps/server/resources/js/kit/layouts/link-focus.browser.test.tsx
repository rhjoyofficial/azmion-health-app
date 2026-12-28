// Where the keyboard is after a plain link. The link is gone with its page, and the browser then puts the focus on nothing: a screen
// reader is silent, and Tab begins with the first link of the menu. The real client of Inertia, as only that changes the page.
import { Link } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { afterAll, beforeAll, expect, it, vi } from 'vite-plus/test';
import { page as browser, userEvent } from 'vite-plus/test/browser/context';
import { AuthWorkArea } from '@/kit/auth/session-timeout-dialog';
import { playServer } from '@/kit/test/played-server';
import { openPage, serverPage, startApp } from '@/kit/test/real-app';
import { LiteLayout } from './lite-layout';
import { WebsiteLayout } from './website-layout';

vi.unmock('@inertiajs/react');

const startUrl = window.location.href;

function Plain({ title, to }: { title: string; to: string[] }) {
    return (
        <AuthWorkArea surface="patient_web" title={title} activeKey="home">
            <p style={{ height: 1500 }}>Long</p>
            {to.map((url) => (
                <Link key={url} href={url}>
                    {url}
                </Link>
            ))}
        </AuthWorkArea>
    );
}

/** A page that knows better where to begin. */
function OwnPlace() {
    const field = useRef<HTMLInputElement>(null);

    useEffect(() => field.current?.focus(), []);

    return (
        <AuthWorkArea surface="patient_web" title="Own" activeKey="home">
            <input ref={field} aria-label="Search" />
        </AuthWorkArea>
    );
}

const pages: Record<string, unknown> = {
    'patient/one': () => <Plain title="One" to={['/app/two', '/app/own']} />,
    'patient/two': () => <Plain title="Two" to={['/app/one']} />,
    'patient/own': OwnPlace,
    'patient/site-one': () => (
        <WebsiteLayout>
            <h1>Site one</h1>
            <Link href="/app/site-two">/app/site-two</Link>
        </WebsiteLayout>
    ),
    'patient/site-two': () => (
        <WebsiteLayout>
            <h1>Site two</h1>
        </WebsiteLayout>
    ),
    'patient/lite-one': () => (
        <LiteLayout title="Lite one" nav={[]}>
            <Link href="/app/lite-two">/app/lite-two</Link>
        </LiteLayout>
    ),
    'patient/lite-two': () => (
        <LiteLayout title="Lite two" nav={[]}>
            Two
        </LiteLayout>
    ),
};

const heading = () => document.querySelector('h1');
const follow = async (url: string) => {
    (browser.getByRole('link', { name: url }).element() as HTMLElement).focus();
    await userEvent.keyboard('{Enter}');
    await expect.poll(() => window.location.pathname).toBe(url);
};

beforeAll(async () => {
    await browser.viewport(1280, 700);
    playServer(({ path }) => ({
        page: serverPage(`patient/${path.split('/').at(-1)}`, path),
    }));
    await startApp(pages, serverPage('patient/one', '/app/one'));
});

afterAll(() => {
    vi.unstubAllGlobals();
    window.history.replaceState(null, '', startUrl);
});

it('is on nothing special when the first page is opened, and Tab begins with "skip to content"', async () => {
    expect(document.activeElement).toBe(document.body);
    await userEvent.keyboard('{Tab}');
    expect(document.activeElement?.getAttribute('href')).toBe('#main');
});

it('is on the heading of the next page, and that page is at its top', async () => {
    await follow('/app/two');
    await expect.poll(() => heading()?.textContent).toBe('Two');
    await expect.poll(() => document.activeElement).toBe(heading());
    expect(window.scrollY).toBe(0);
});

it('is on the heading after "Back" too', async () => {
    window.history.back();
    await expect.poll(() => heading()?.textContent).toBe('One');
    await expect.poll(() => document.activeElement).toBe(heading());
});

it('stays where the page itself put it', async () => {
    await follow('/app/own');
    await expect
        .poll(() => document.activeElement?.getAttribute('aria-label'))
        .toBe('Search');
});

it.each([
    ['the website', 'site', 'Site two'],
    ['the small frame', 'lite', 'Lite two'],
])('is on the heading of the next page of %s', async (_name, frame, title) => {
    await openPage(`/app/${frame}-one`);
    await follow(`/app/${frame}-two`);
    await expect.poll(() => heading()?.textContent).toBe(title);
    await expect.poll(() => document.activeElement).toBe(heading());
});
