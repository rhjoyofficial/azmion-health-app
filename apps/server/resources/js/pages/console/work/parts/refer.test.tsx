// The form DC-28 in the workspace (plan-WP-19 decision 28): to a speciality or a doctor, why, and "the patient decides".
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type * as Json from '@/kit/admin/request-json';
import { LOOKS, applyTheme, lookName } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { referral, referralTargets } from '@/kit/test/work-samples';
import { ReferPart } from './refer';

const requestJson = vi.hoisted(() => vi.fn());
vi.mock('@/kit/admin/request-json', async (original) => ({
    ...(await original<typeof Json>()),
    requestJson,
}));

const en = (key: string, values = {}) =>
    w('en', `work_page.refer.${key}`, values);
const WHY = 'Pain in the chest on the stairs';
const answer = (data: unknown, status = 200) => ({ ok: true, status, data });
const sent = () =>
    requestJson.mock.calls.filter(([, call]) => call?.body !== undefined);
const press = (name: string) =>
    userEvent.click(screen.getByRole('button', { name }));
const words = (key: string) =>
    screen.getByRole('textbox', {
        name: (name) => name.startsWith(en(key)),
    });
const onSent = vi.fn();

async function open(offer = referral, locale: 'bn' | 'en' = 'en') {
    const shown = renderKit(<ReferPart offer={offer} onSent={onSent} />, {
        locale,
    });
    await userEvent.click(
        screen.getByRole('button', { name: w(locale, 'work_page.refer.open') }),
    );
    await screen.findByRole('combobox');

    return shown;
}

beforeEach(() => {
    vi.clearAllMocks();
    requestJson.mockImplementation(async (_url: string, call) =>
        call?.body === undefined
            ? answer(referralTargets)
            : answer({ data: { id: 'r1' } }, 201),
    );
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the form, %s',
    (_name, { locale, theme }) => {
        it('axe clean', async () => {
            applyTheme(theme);
            const { baseElement } = await open(referral, locale);
            await expectNoAxeViolations(baseElement as HTMLElement);
        });
    },
);

it('sends a speciality with the reason, once, and says that the patient decides', async () => {
    await open();
    expect(screen.getByText(en('decides', { n: 30 }))).toBeInTheDocument();
    const send = screen.getByRole('button', { name: en('send') });
    expect(send).toBeDisabled();
    await userEvent.selectOptions(screen.getByRole('combobox'), 'Cardiology');
    await userEvent.type(words('reason'), WHY);
    await userEvent.click(send);

    await waitFor(() => expect(onSent).toHaveBeenCalledOnce());
    expect(sent()).toHaveLength(1);
    expect(sent()[0]).toMatchObject([
        referral.url,
        {
            method: 'POST',
            body: {
                kind: 'referral',
                to_doctor_id: null,
                to_speciality_id: 's1',
                reason: WHY,
            },
        },
    ]);
    expect(screen.getByText(en('sent'))).toBeInTheDocument();
});

it('finds a doctor by name, and sends the one that was chosen', async () => {
    await open({ ...referral, kinds: ['second_opinion'] });
    await userEvent.click(screen.getByRole('radio', { name: en('to.doctor') }));
    await userEvent.type(words('search'), 'Kamal');
    await press(en('find'));
    await waitFor(() =>
        expect(requestJson).toHaveBeenLastCalledWith(
            `${referral.url}?q=Kamal`,
            { method: 'GET' },
        ),
    );
    await userEvent.click(
        await screen.findByRole('radio', { name: /Dr\. Kamal Uddin/ }),
    );
    await userEvent.type(words('reason'), WHY);
    await press(en('send'));

    await waitFor(() => expect(sent()).toHaveLength(1));
    expect(sent()[0]![1].body).toEqual({
        kind: 'second_opinion',
        to_doctor_id: 'd1',
        to_speciality_id: null,
        reason: WHY,
    });
});

it('shows the words of a refusal and keeps what was typed', async () => {
    await open();
    requestJson.mockResolvedValue({
        ok: false,
        status: 409,
        code: 'referral_open_already',
        message: 'There is one already',
        errors: {},
    });
    await userEvent.selectOptions(screen.getByRole('combobox'), 'Cardiology');
    const reason = words('reason');
    await userEvent.type(reason, WHY);
    await press(en('send'));

    expect(await screen.findByText('There is one already')).toBeInTheDocument();
    expect(reason).toHaveValue(WHY);
    expect(onSent).not.toHaveBeenCalled();
});

it('says neither yes nor no when no answer came', async () => {
    await open();
    requestJson.mockResolvedValue({ ok: false, status: 0, errors: {} });
    await userEvent.selectOptions(screen.getByRole('combobox'), 'Cardiology');
    await userEvent.type(words('reason'), WHY);
    await press(en('send'));

    expect(await screen.findByText(en('unknown'))).toBeInTheDocument();
});

it('has no button when both kinds wait for the patient', () => {
    renderKit(
        <ReferPart offer={{ ...referral, kinds: [] }} onSent={onSent} />,
        { locale: 'en' },
    );

    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.getByText(en('all_open'))).toBeInTheDocument();
});
