// "Something went wrong" (DC-20, plan-WP-19 decision 26): on the console and in the admin panel.
import { router } from '@inertiajs/react';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations, setPageProps } from '@/kit/test/setup';
import AdminIncident from '@/pages/admin/incidents/new';
import ConsoleIncident from '@/pages/console/incidents/new';
import type { IncidentFormPage } from '@/types/recording-pages';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
type Options = {
    onSuccess?: () => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};
const lastPost = () => post.mock.lastCall?.[2] as unknown as Options;
const word = (key: string, values = {}) => w('en', `incident.${key}`, values);
const SAID = 'The patient got the paper of somebody else.';

const page: IncidentFormPage = {
    consultId: 'c1',
    kinds: [
        'medication',
        'wrong_person',
        'delay',
        'communication',
        'emergency_access',
        'technical',
        'privacy',
        'other',
    ],
    severities: ['near_miss', 'low', 'moderate', 'severe', 'death'],
    wordsMin: 20,
    wordsMax: 2000,
    saveUrl: '/console/incidents',
    reports: [
        {
            number: 'IN-2027-000003',
            kind: 'delay',
            severity: 'low',
            createdAt: '2027-01-14T05:00:00Z',
            words: 'The call began twenty minutes late.',
        },
    ],
};
const save = () =>
    userEvent.click(screen.getByRole('button', { name: word('save') }));

beforeEach(() => {
    vi.clearAllMocks();
    setPageProps(
        { auth: { user: { name: 'Dr. One' } } },
        '/console/incidents/new',
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the form, %s',
    (_name, { locale, theme }) => {
        it.each([
            ['on the console', ConsoleIncident],
            ['in the admin panel', AdminIncident],
        ])('is axe clean %s', async (_where, Page) => {
            applyTheme(theme);
            const { container } = renderKit(<Page {...page} />, { locale });
            await expectNoAxeViolations(container);
        });
    },
);

it('asks for each of the three before it sends anything', async () => {
    renderKit(<ConsoleIncident {...page} />, { locale: 'en' });
    await save();

    expect(post).not.toHaveBeenCalled();
    expect(screen.getByText(word('kind_missing'))).toBeInTheDocument();
    expect(screen.getByText(word('severity_missing'))).toBeInTheDocument();
    expect(
        screen.getByText(word('words_short', { count: 20 })),
    ).toBeInTheDocument();
});

it('sends what was written with the consult, keeps it after a no, and is empty after a yes', async () => {
    renderKit(<ConsoleIncident {...page} />, { locale: 'en' });
    expect(screen.getByText(word('about_consult'))).toBeInTheDocument();
    await userEvent.click(
        screen.getByRole('radio', { name: word('kind.wrong_person') }),
    );
    await userEvent.click(
        screen.getByRole('radio', { name: word('severity.low') }),
    );
    await userEvent.type(screen.getByRole('textbox'), SAID);
    await save();
    expect(post).toHaveBeenCalledExactlyOnceWith(
        '/console/incidents',
        {
            kind: 'wrong_person',
            severity: 'low',
            words: SAID,
            consult_id: 'c1',
        },
        expect.anything(),
    );
    // A second press while it is on its way sends nothing.
    await save();
    expect(post).toHaveBeenCalledTimes(1);

    act(() => {
        lastPost().onError?.({ form: 'The data of this patient is deleted.' });
        lastPost().onFinish?.();
    });
    expect(
        screen.getByText('The data of this patient is deleted.'),
    ).toBeInTheDocument();
    expect(screen.getByRole('textbox')).toHaveValue(SAID);

    await save();
    act(() => {
        lastPost().onSuccess?.();
        lastPost().onFinish?.();
    });
    expect(screen.getByRole('textbox')).toHaveValue('');
});
