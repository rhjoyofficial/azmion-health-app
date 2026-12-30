// WB-13, writing to us without a login (plan-WP-15 decision 32): what was typed stays until it has arrived, a danger word brings 999, and
// nobody waits for a second number.
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { describeSitePage, main, showSitePage } from '@/kit/test/site-page';
import Contact from './contact';

describeSitePage(Contact, 'contact');

const answers = (status: number, body: unknown) => {
    const fetcher = vi.fn<typeof fetch>(() =>
        Promise.resolve(new Response(JSON.stringify(body), { status })),
    );
    vi.stubGlobal('fetch', fetcher);

    return fetcher;
};
const sentBody = (fetcher: ReturnType<typeof answers>, call = 0) =>
    JSON.parse(fetcher.mock.calls[call]![1]!.body as string) as Record<
        string,
        unknown
    >;
const words = () => screen.getByRole('textbox', { name: /Your message/ });
const send = () => screen.getByRole('button', { name: 'Send' });

async function fill() {
    const user = userEvent.setup();
    await user.selectOptions(screen.getByRole('combobox'), 'question');
    await user.type(
        screen.getByRole('textbox', { name: /Your name/ }),
        'Karim Uddin',
    );
    await user.type(words(), 'Are you open on Friday?');

    return user;
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('the contact page', () => {
    it('shows the number that came back, and brings no 999 for a plain question', async () => {
        const fetcher = answers(201, {
            number: 'MSG-2027-000001',
            isDanger: false,
            token: 'token-2',
        });
        showSitePage(Contact, 'contact');
        const user = await fill();
        await user.click(send());

        const heading = await screen.findByText(/MSG-2027-000001/);
        expect(heading).toBeInTheDocument();
        expect(sentBody(fetcher)).toMatchObject({
            token: 'token-1',
            website: '',
            topic: 'question',
            name: 'Karim Uddin',
            body: 'Are you open on Friday?',
            video: null,
        });
        expect(main().queryByRole('link', { name: /999/ })).toBeNull();

        // Another message is another form.
        await user.click(
            screen.getByRole('button', { name: 'Write another message' }),
        );
        expect(words()).toHaveValue('');
    });

    it('brings 999 and the hospitals when a danger word was in it', async () => {
        answers(201, {
            number: 'MSG-2027-000002',
            isDanger: true,
            token: 'token-2',
        });
        showSitePage(Contact, 'contact');
        await (await fill()).click(send());

        expect(await main().findByRole('link', { name: /999/ })).toHaveAttribute(
            'href',
            'tel:999',
        );
    });

    it('keeps the words after a refusal and sends the fresh token next time', async () => {
        const fetcher = answers(409, {
            code: 'contact_form_old',
            title: 'This page was open for too long.',
            token: 'token-9',
        });
        showSitePage(Contact, 'contact');
        const user = await fill();
        await user.click(send());

        expect(await screen.findByRole('alert')).toHaveTextContent(
            'This page was open for too long.',
        );
        expect(words()).toHaveValue('Are you open on Friday?');
        await user.click(send());
        await waitFor(() => expect(fetcher).toHaveBeenCalledTimes(2));
        expect(sentBody(fetcher, 1)).toMatchObject({ token: 'token-9' });
    });

    it('puts a wrong field in red and says it once', async () => {
        answers(422, {
            message: 'x',
            errors: { phone: ['Please give a phone number or an e-mail.'] },
        });
        showSitePage(Contact, 'contact');
        await (await fill()).click(send());

        expect(
            await screen.findAllByText(
                'Please give a phone number or an e-mail.',
            ),
        ).toHaveLength(1);
        expect(
            screen.getByRole('textbox', { name: /^Mobile number/ }),
        ).toHaveAccessibleDescription(/Please give a phone number/);
    });

    it('says so when the line is down, and keeps the words', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(() => Promise.reject(new TypeError('offline'))),
        );
        showSitePage(Contact, 'contact');
        await (await fill()).click(send());

        expect(await screen.findByRole('alert')).toBeInTheDocument();
        expect(words()).toHaveValue('Are you open on Friday?');
    });

    it('leads a patient who complains to their own complaints, and names the video', async () => {
        const user = userEvent.setup();
        showSitePage(Contact, 'contact', {
            props: {
                topic: 'shown_in_video',
                video: { id: 'v-1', title: 'Walking after a stroke' },
            },
        });
        expect(
            screen.getByText(/Walking after a stroke/),
        ).toBeInTheDocument();
        await user.selectOptions(screen.getByRole('combobox'), 'complaint');
        expect(
            main()
                .getAllByRole('link')
                .map((link) => link.getAttribute('href')),
        ).toContain('/app/complaints');
    });

    it('shows nothing of a company nobody has typed yet', () => {
        showSitePage(Contact, 'contact', {
            props: {
                phone: null,
                company: { name: null, address: null, email: null },
            },
        });
        for (const link of main().getAllByRole('link')) {
            expect(link.getAttribute('href')).not.toMatch(/^(mailto|tel):/);
        }
    });
});
