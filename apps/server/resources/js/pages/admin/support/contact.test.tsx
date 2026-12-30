// The messages of the contact page on the desk (plan-WP-15 decision 32): a message this reader may not open has no link, a complaint is
// made of the kept words with "about whom" asked for, and giving a message away is asked for first.
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import ContactMessages from './contact';
import ContactMessage from './contact-message';
import {
    MESSAGE_URL,
    contactList,
    contactMessage,
    contactRow,
} from './samples';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);

const SHOWN = '2027-01-15T06:00:00.123456Z';
const button = (name: string | RegExp) => screen.getByRole('button', { name });

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(MESSAGE_URL);
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the messages of the contact page, %s',
    (_name, look) => {
        it.each([
            [
                'the list',
                () => (
                    <ContactMessages
                        {...contactList({
                            urgent: [contactRow({ isUrgent: true })],
                            videos: [contactRow({ topic: 'shown_in_video' })],
                        })}
                    />
                ),
            ],
            [
                'a message to make a complaint of',
                () => (
                    <ContactMessage
                        {...contactMessage(
                            { urgentAt: SHOWN, email: 'karim@example.org' },
                            {
                                doctors: [
                                    {
                                        id: 'd-1',
                                        name: 'Dr. Salma Khatun',
                                        register: 'A-12345',
                                    },
                                ],
                            },
                        )}
                    />
                ),
            ],
            [
                'a message that has ended',
                () => (
                    <ContactMessage
                        {...contactMessage({
                            state: 'done',
                            outcome: 'C-2027-000004',
                            complaint: { number: 'C-2027-000004', url: null },
                            endedBy: 'Mina Lead',
                            endedAt: SHOWN,
                            may: {
                                take: false,
                                handOver: false,
                                done: false,
                                complaint: false,
                                spam: false,
                            },
                        })}
                    />
                ),
            ],
        ])('%s is axe clean', async (_page, page) => {
            applyTheme(look.theme);
            const { container } = renderKit(page(), { locale: look.locale });

            expect(container.textContent).not.toMatch(
                /\b(contact_desk|complaints_desk|support_office)\.[a-z_]+/,
            );
            await expectNoAxeViolations(container);
        });
    },
);

describe('the list', () => {
    it('has no link to a complaint that only the leads read', () => {
        renderKit(<ContactMessages {...contactList()} />, { locale: 'en' });

        expect(
            screen.getAllByRole('link', { name: 'MSG-2027-000001' })[0],
        ).toHaveAttribute('href', MESSAGE_URL);
        expect(
            screen.queryByRole('link', { name: 'MSG-2027-000002' }),
        ).toBeNull();
        expect(
            screen.getAllByText('Only admins and the medical lead may read it.')
                .length,
        ).toBeGreaterThan(0);
    });
});

describe('one message', () => {
    it('sends back the danger word that was shown', async () => {
        renderKit(<ContactMessage {...contactMessage({ urgentAt: SHOWN })} />, {
            locale: 'en',
        });
        await userEvent.setup().click(button('I have seen it'));

        expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
            `${MESSAGE_URL}/seen`,
            { urgent_at: SHOWN },
        ]);
    });

    it('is given to the admins only after a second press', async () => {
        const user = userEvent.setup();
        renderKit(
            <ContactMessage
                {...contactMessage({
                    topic: 'question',
                    may: {
                        take: false,
                        handOver: true,
                        done: true,
                        complaint: false,
                        spam: true,
                    },
                })}
            />,
            { locale: 'en' },
        );
        await user.click(button('It is a complaint: give it to the admins'));
        expect(post).not.toHaveBeenCalled();
        await user.click(
            within(screen.getByRole('alertdialog')).getByRole('button', {
                name: 'Give it to the admins',
            }),
        );
        expect(post.mock.calls[0]?.[0]).toBe(`${MESSAGE_URL}/hand-over`);
    });

    it('does not end without a word about it', async () => {
        const user = userEvent.setup();
        renderKit(
            <ContactMessage
                {...contactMessage({
                    topic: 'question',
                    may: {
                        take: false,
                        handOver: false,
                        done: true,
                        complaint: false,
                        spam: false,
                    },
                })}
            />,
            { locale: 'en' },
        );
        await user.click(button('Answered'));
        expect(post).not.toHaveBeenCalled();

        await user.type(
            screen.getByRole('textbox', { name: /What you did/ }),
            'Called.',
        );
        await user.click(button('Answered'));
        expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
            `${MESSAGE_URL}/done`,
            expect.objectContaining({ note: 'Called.' }),
        ]);
    });

    it('becomes a complaint about a named colleague', async () => {
        const user = userEvent.setup();
        renderKit(<ContactMessage {...contactMessage()} />, { locale: 'en' });
        await user.selectOptions(
            screen.getByRole('combobox', { name: /Topic of the complaint/ }),
            'other',
        );
        await user.click(
            screen.getByRole('radio', { name: 'One of our people' }),
        );
        await user.selectOptions(
            screen.getByRole('combobox', { name: /Who/ }),
            'u-7',
        );
        await user.click(button('Make it a complaint'));

        expect(post.mock.calls[0]?.slice(0, 2)).toEqual([
            `${MESSAGE_URL}/complaint`,
            expect.objectContaining({
                topic: 'other',
                clinical: false,
                whom: 'colleague',
                doctor: null,
                about: 'u-7',
            }),
        ]);
    });
});
