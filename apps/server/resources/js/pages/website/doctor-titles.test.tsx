// The tab of the doctor pages carries the title the server made (plan-WP-10 decision 11), also where it
// says more than the heading does.
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import {
    siteDoctorProps,
    siteDoctorsProps,
} from '@/kit/test/site-fixtures-doctors';
import { siteProps } from '@/kit/test/site-props';
import Doctor from './doctor';
import Doctors from './doctors';

const titles = vi.hoisted(() => [] as (string | undefined)[]);

// The mock of the setup file, with a Head that tells its title.
vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    Head: ({ title }: { title?: string }) => {
        titles.push(title);

        return null;
    },
    usePage: () => ({
        component: 'website/test',
        url: '/en',
        props: siteProps('en'),
    }),
}));

const list = siteDoctorsProps('en');
const profile = siteDoctorProps('en');
const seo = { ...list.seo, title: 'A longer title from the server' };

describe('the title of the tab', () => {
    it.each([
        ['the list', <Doctors key="list" {...list} seo={seo} />],
        ['the profile', <Doctor key="profile" {...profile} seo={seo} />],
    ])('%s', (_name, page) => {
        titles.length = 0;
        renderKit(page);

        expect(titles).toContain(seo.title);
    });
});
