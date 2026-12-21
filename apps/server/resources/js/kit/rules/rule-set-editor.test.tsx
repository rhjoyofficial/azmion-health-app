// RuleSetEditor (plan-WP-09 decisions 12 to 21; AD-25, AD-26, AD-27, AD-35): one editor for the
// five kinds. A draft: add, edit, remove and move entries, import a file that replaces the
// draft's entries, submit for review. A version in review: send back with a reason, publish
// (step-up aware, decision 13). Every write goes to the URL the page got, with the fields group
// C's Form Requests read (values, ids, file + confirmReplace, reason).
import { router } from '@inertiajs/react';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    LOOKS,
    applyTheme,
    lookName,
    pageOf,
    setAdminPage,
} from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { RuleSetEditor } from './rule-set-editor';
import { BASE, draftProps, entryRows, reviewProps } from './test-fixtures';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage(`${BASE}/set-3`);
});

const draftWords = {
    en: [
        'Submit for review',
        'Compare with the version in use',
        'Import from a file',
        'Sample rules: not for real patients',
    ],
    bn: [
        'পর্যালোচনায় পাঠান',
        'চালু সংস্করণের সাথে তুলনা করুন',
        'ফাইল থেকে আনুন',
        'নমুনা নিয়ম: আসল রোগীর জন্য নয়',
    ],
} as const;

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'rule set editor, %s',
    (_name, look) => {
        it('a draft has its actions and no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <RuleSetEditor {...draftProps()} />,
                {
                    locale: look.locale,
                },
            );

            for (const word of draftWords[look.locale]) {
                expect(screen.getAllByText(word).length).toBeGreaterThan(0);
            }
            await expectNoAxeViolations(container);
        });

        it('a version in review has send back and publish, no axe violation', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <RuleSetEditor {...reviewProps()} />,
                { locale: look.locale },
            );

            expect(
                screen.getByRole('button', {
                    name: look.locale === 'en' ? 'Send back' : 'ফেরত পাঠান',
                }),
            ).toBeInTheDocument();
            expect(
                screen.getByRole('button', {
                    name: look.locale === 'en' ? 'Publish' : 'প্রকাশ করুন',
                }),
            ).toBeInTheDocument();
            await expectNoAxeViolations(container);
        });
    },
);

describe('rule set editor, draft', () => {
    it('shows the change note and links to compare and history', () => {
        renderKit(<RuleSetEditor {...draftProps()} />);

        expect(screen.getByText('Adds the winter signs.')).toBeInTheDocument();
        expect(
            screen.getByRole('link', {
                name: 'Compare with the version in use',
            }),
        ).toHaveAttribute('href', `${BASE}/set-3/diff`);
        expect(screen.getByRole('link', { name: 'History' })).toHaveAttribute(
            'href',
            `${BASE}/set-3/history`,
        );
    });

    it('adds an entry with a value per column', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...draftProps()} />);

        await user.click(screen.getByRole('button', { name: 'Add entry' }));
        const sheet = screen.getByRole('dialog', { name: 'Add entry' });
        await user.type(
            within(sheet).getByRole('textbox', { name: 'Code' }),
            'cold_baby',
        );
        await user.type(
            within(sheet).getByRole('textbox', { name: 'Label (English)' }),
            'Baby is cold',
        );
        await user.type(
            within(sheet).getByRole('textbox', { name: 'Position' }),
            '4',
        );
        await user.selectOptions(
            within(sheet).getByRole('combobox', { name: 'Action' }),
            'duty_doctor',
        );
        await user.click(within(sheet).getByRole('checkbox', { name: 'Live' }));
        await user.click(
            within(sheet).getByRole('button', { name: 'Save entry' }),
        );

        expect(post).toHaveBeenCalledWith(
            `${BASE}/set-3/entries`,
            {
                values: {
                    code: 'cold_baby',
                    label_en: 'Baby is cold',
                    sort: 4,
                    action: 'duty_doctor',
                    is_live: true,
                },
            },
            expect.any(Object),
        );
    });

    it('edits an entry with PATCH', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...draftProps()} />);

        await user.click(
            screen.getByRole('button', { name: 'Edit no_breath' }),
        );
        const sheet = screen.getByRole('dialog', { name: 'Edit entry' });
        const label = within(sheet).getByRole('textbox', {
            name: 'Label (English)',
        });
        expect(label).toHaveValue('Cannot breathe properly');
        await user.clear(label);
        await user.type(label, 'Cannot breathe');
        await user.click(
            within(sheet).getByRole('button', { name: 'Save entry' }),
        );

        expect(visit).toHaveBeenCalledWith(
            `${BASE}/set-3/entries/e-2`,
            expect.objectContaining({
                method: 'patch',
                data: {
                    values: {
                        code: 'no_breath',
                        label_en: 'Cannot breathe',
                        sort: 2,
                        action: 'emergency_block',
                        is_live: true,
                    },
                },
            }),
        );
    });

    it('removes an entry after a confirm', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...draftProps()} />);

        await user.click(
            screen.getByRole('button', { name: 'Remove bleeding' }),
        );
        const dialog = screen.getByRole('alertdialog', {
            name: 'Remove this entry?',
        });
        await user.click(
            within(dialog).getByRole('button', { name: 'Remove entry' }),
        );

        expect(visit).toHaveBeenCalledWith(
            `${BASE}/set-3/entries/e-3`,
            expect.objectContaining({ method: 'delete' }),
        );
    });

    it('moves an entry: the new order names every entry once', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...draftProps()} />);

        await user.click(
            screen.getByRole('button', { name: 'Move no_breath up' }),
        );

        expect(post).toHaveBeenCalledWith(
            `${BASE}/set-3/entries/reorder`,
            { ids: ['e-2', 'e-1', 'e-3'] },
            expect.any(Object),
        );
    });

    it('no move while only part of the entries is shown', () => {
        renderKit(
            <RuleSetEditor
                {...draftProps({ entries: pageOf(entryRows(), { total: 30 }) })}
            />,
        );

        expect(screen.queryByRole('button', { name: /^Move / })).toBeNull();
        expect(
            screen.getByText(
                'To change the order, show every entry on one page and clear the search.',
            ),
        ).toBeInTheDocument();
    });

    it('import into a draft with entries asks to replace them first', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...draftProps()} />);
        const file = new File(['code\nx'], 'signs.csv', { type: 'text/csv' });

        await user.upload(screen.getByLabelText('CSV file'), file);
        await user.click(
            screen.getByRole('button', { name: 'Import from a file' }),
        );
        const dialog = screen.getByRole('alertdialog', {
            name: 'Replace the entries?',
        });
        expect(
            within(dialog).getByText(
                'This replaces the 3 entries of this draft',
            ),
        ).toBeInTheDocument();
        await user.click(
            within(dialog).getByRole('button', { name: 'Load the file' }),
        );

        expect(post).toHaveBeenCalledWith(
            `${BASE}/set-3/import`,
            { file, confirmReplace: true },
            expect.objectContaining({ forceFormData: true }),
        );
    });

    it('the replace words in Bangla', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...draftProps()} />, { locale: 'bn' });
        const file = new File(['code\nx'], 'signs.csv', { type: 'text/csv' });

        await user.upload(screen.getByLabelText('CSV ফাইল'), file);
        await user.click(screen.getByRole('button', { name: 'ফাইল থেকে আনুন' }));

        expect(
            screen.getByText('এতে এই খসড়ার 3টি এন্ট্রি বদলে যাবে'),
        ).toBeInTheDocument();
    });

    it('import into an empty draft goes at once', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...draftProps({ entries: pageOf([]) })} />);
        const file = new File(['code\nx'], 'signs.csv', { type: 'text/csv' });

        await user.upload(screen.getByLabelText('CSV file'), file);
        await user.click(
            screen.getByRole('button', { name: 'Import from a file' }),
        );

        expect(screen.queryByRole('alertdialog')).toBeNull();
        expect(post).toHaveBeenCalledWith(
            `${BASE}/set-3/import`,
            { file, confirmReplace: false },
            expect.objectContaining({ forceFormData: true }),
        );
    });

    it('shows the import problems per line from the server', () => {
        setAdminPage(`${BASE}/set-3`, {
            errors: {
                file: '1 line was refused.',
                'line.12': 'Code is empty.',
            },
        });
        renderKit(<RuleSetEditor {...draftProps()} />);

        expect(screen.getByText('Line 12: Code is empty.')).toBeInTheDocument();
    });

    it('submits for review after a confirm', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...draftProps()} />);

        await user.click(
            screen.getByRole('button', { name: 'Submit for review' }),
        );
        const dialog = screen.getByRole('alertdialog');
        await user.click(
            within(dialog).getByRole('button', { name: 'Submit for review' }),
        );

        expect(post).toHaveBeenCalledWith(
            `${BASE}/set-3/submit`,
            {},
            expect.any(Object),
        );
    });

    it('shows why a version was sent back', () => {
        renderKit(
            <RuleSetEditor
                {...draftProps({
                    set: {
                        ...draftProps().set,
                        sendBackReason: 'Two codes are wrong.',
                    },
                })}
            />,
        );

        expect(screen.getByText('Sent back')).toBeInTheDocument();
        expect(screen.getByText('Two codes are wrong.')).toBeInTheDocument();
    });

    it('shows a refused publish or move from the server', () => {
        setAdminPage(`${BASE}/set-3`, {
            errors: { set: 'This version is no longer a draft.' },
        });
        renderKit(<RuleSetEditor {...draftProps()} />);

        expect(
            screen.getByText('This version is no longer a draft.'),
        ).toBeInTheDocument();
    });
});

describe('rule set editor, review', () => {
    it('sends back with a reason', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...reviewProps()} />);

        await user.click(screen.getByRole('button', { name: 'Send back' }));
        const dialog = screen.getByRole('alertdialog');
        const confirm = within(dialog).getByRole('button', {
            name: 'Send back',
        });
        expect(confirm).toBeDisabled();
        await user.type(
            within(dialog).getByRole('textbox', {
                name: /Reason for the change/,
            }),
            'Fix the codes',
        );
        await user.click(confirm);

        expect(post).toHaveBeenCalledWith(
            `${BASE}/set-2/send-back`,
            { reason: 'Fix the codes' },
            expect.any(Object),
        );
    });

    it('publishes after a confirm that names the step-up', async () => {
        const user = userEvent.setup();
        renderKit(<RuleSetEditor {...reviewProps()} />);

        await user.click(screen.getByRole('button', { name: 'Publish' }));
        const dialog = screen.getByRole('alertdialog', {
            name: 'Publish version 2?',
        });
        expect(
            within(dialog).getByText(
                'This change asks for your PIN or authenticator code again.',
            ),
        ).toBeInTheDocument();
        await user.click(
            within(dialog).getByRole('button', { name: 'Publish' }),
        );

        expect(post).toHaveBeenCalledWith(
            `${BASE}/set-2/publish`,
            {},
            expect.any(Object),
        );
    });

    it('a version in review has no entry buttons', () => {
        renderKit(<RuleSetEditor {...reviewProps()} />);

        expect(screen.queryByRole('button', { name: 'Add entry' })).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Import from a file' }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: 'Submit for review' }),
        ).toBeNull();
    });

    it('a reader sees no write button at all', () => {
        renderKit(
            <RuleSetEditor
                {...reviewProps({
                    canManage: false,
                    actions: {
                        ...reviewProps().actions,
                        sendBack: null,
                        publish: null,
                    },
                })}
            />,
        );

        expect(screen.queryByRole('button', { name: 'Send back' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
    });
});
