// The form of a record that is saved with its row version: what is typed and the version it is
// sent with are ONE snapshot of the record. A visit that keeps the page and brings a newer record
// must never put the new version beside old values (the server would see a current version and
// overwrite what someone else saved). These cases hold the rule for every page that uses the piece.
import { act, renderHook, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { ChangedElsewhere, useVersionedForm } from './versioned-form';
import type { Versioned } from './versioned-form';

type Values = { name: string; title: string };

const same = (a: Values, b: Values) => a.name === b.name && a.title === b.title;

const v1: Versioned<Values> = {
    version: 'v1',
    values: { name: 'Nadia', title: 'Lead' },
};

function mount(first: Versioned<Values> = v1) {
    return renderHook(
        ({ fresh }: { fresh: Versioned<Values> }) =>
            useVersionedForm(fresh, same),
        { initialProps: { fresh: first } },
    );
}

describe('useVersionedForm', () => {
    it('starts from the record: its values, its version, nothing typed', () => {
        const { result } = mount();

        expect(result.current.typed).toEqual({ name: 'Nadia', title: 'Lead' });
        expect(result.current.version).toBe('v1');
        expect(result.current.touched).toBe(false);
        expect(result.current.outdated).toBe(false);
    });

    it('typing marks the form as touched and keeps the version', () => {
        const { result } = mount();

        act(() => result.current.setTyped({ name: 'Nadia', title: 'Head' }));

        expect(result.current.typed.title).toBe('Head');
        expect(result.current.touched).toBe(true);
        expect(result.current.version).toBe('v1');
    });

    it('the same record again changes nothing', () => {
        const { result, rerender } = mount();

        act(() => result.current.setTyped({ name: 'Nadia', title: 'Head' }));
        rerender({ fresh: { version: 'v1', values: { ...v1.values } } });

        expect(result.current.typed.title).toBe('Head');
        expect(result.current.version).toBe('v1');
        expect(result.current.outdated).toBe(false);
    });

    it('an untouched form goes on from a newer record: fresh values, fresh version', () => {
        const { result, rerender } = mount();

        rerender({
            fresh: {
                version: 'v2',
                values: { name: 'Nadia K', title: 'Lead' },
            },
        });

        expect(result.current.typed).toEqual({
            name: 'Nadia K',
            title: 'Lead',
        });
        expect(result.current.version).toBe('v2');
        expect(result.current.touched).toBe(false);
        expect(result.current.outdated).toBe(false);
    });

    it('a form with typing keeps its own values and version when the record changed under it', () => {
        const { result, rerender } = mount();

        act(() => result.current.setTyped({ name: 'Nadia', title: 'Head' }));
        rerender({
            fresh: {
                version: 'v2',
                values: { name: 'Nadia K', title: 'Lead' },
            },
        });

        // Never the new version beside the old name.
        expect(result.current.typed).toEqual({ name: 'Nadia', title: 'Head' });
        expect(result.current.version).toBe('v1');
        expect(result.current.outdated).toBe(true);
    });

    it('a newer version with the same values keeps the typing and takes the version', () => {
        const { result, rerender } = mount();

        act(() => result.current.setTyped({ name: 'Nadia', title: 'Head' }));
        // Another part of the record was saved: these fields are as they were.
        rerender({ fresh: { version: 'v2', values: { ...v1.values } } });

        expect(result.current.typed).toEqual({ name: 'Nadia', title: 'Head' });
        expect(result.current.version).toBe('v2');
        expect(result.current.touched).toBe(true);
        expect(result.current.outdated).toBe(false);
    });

    it('typing that equals the newer record is not a conflict', () => {
        const { result, rerender } = mount();

        act(() => result.current.setTyped({ name: 'Nadia', title: 'Head' }));
        // The form's own save came back.
        rerender({
            fresh: { version: 'v2', values: { name: 'Nadia', title: 'Head' } },
        });

        expect(result.current.version).toBe('v2');
        expect(result.current.touched).toBe(false);
        expect(result.current.outdated).toBe(false);
    });

    it('refill throws the typing away for the fresh record', () => {
        const { result, rerender } = mount();

        act(() => result.current.setTyped({ name: 'Nadia', title: 'Head' }));
        rerender({
            fresh: {
                version: 'v2',
                values: { name: 'Nadia K', title: 'Lead' },
            },
        });
        act(() => result.current.refill());

        expect(result.current.typed).toEqual({
            name: 'Nadia K',
            title: 'Lead',
        });
        expect(result.current.version).toBe('v2');
        expect(result.current.outdated).toBe(false);
    });

    it('saved() goes on from what the server stored, also when it tidied the values', () => {
        const { result, rerender } = mount();
        const stored: Versioned<Values> = {
            version: 'v2',
            values: { name: 'Nadia', title: 'Head of operations' },
        };

        act(() =>
            result.current.setTyped({
                name: 'Nadia',
                title: ' head of operations ',
            }),
        );
        const sent = result.current.typed;
        // As Inertia does it: the fresh props first, then the visit's onSuccess.
        rerender({ fresh: stored });
        act(() => result.current.saved(stored, sent));

        expect(result.current.typed).toEqual(stored.values);
        expect(result.current.version).toBe('v2');
        expect(result.current.touched).toBe(false);
        expect(result.current.outdated).toBe(false);
    });

    it('saved() keeps what was typed while the save was on its way, on the stored version', () => {
        const { result, rerender } = mount();
        const stored: Versioned<Values> = {
            version: 'v2',
            values: { name: 'Nadia', title: 'Head' },
        };

        act(() => result.current.setTyped({ name: 'Nadia', title: 'Head' }));
        const sent = result.current.typed;
        act(() =>
            result.current.setTyped({ name: 'Nadia', title: 'Head of ops' }),
        );
        rerender({ fresh: stored });
        act(() => result.current.saved(stored, sent));

        expect(result.current.typed.title).toBe('Head of ops');
        expect(result.current.version).toBe('v2');
        expect(result.current.touched).toBe(true);
        expect(result.current.outdated).toBe(false);
    });

    it('saved() never puts that later typing on values it was not typed beside', () => {
        const { result, rerender } = mount();
        // Someone else saved right after: the page that came back holds their name.
        const stored: Versioned<Values> = {
            version: 'v3',
            values: { name: 'Nadia K', title: 'Head' },
        };

        act(() => result.current.setTyped({ name: 'Nadia', title: 'Head' }));
        const sent = result.current.typed;
        act(() =>
            result.current.setTyped({ name: 'Nadia', title: 'Head of ops' }),
        );
        rerender({ fresh: stored });
        act(() => result.current.saved(stored, sent));

        expect(result.current.typed.name).toBe('Nadia');
        expect(result.current.version).toBe('v1');
        expect(result.current.outdated).toBe(true);
    });

    it('stays outdated through later visits until the person asks for the fresh values', () => {
        const { result, rerender } = mount();

        act(() => result.current.setTyped({ name: 'Nadia', title: 'Head' }));
        rerender({
            fresh: {
                version: 'v2',
                values: { name: 'Nadia K', title: 'Lead' },
            },
        });
        rerender({
            fresh: {
                version: 'v3',
                values: { name: 'Nadia K', title: 'Lead' },
            },
        });

        expect(result.current.version).toBe('v1');
        expect(result.current.outdated).toBe(true);
    });
});

describe.each(['en', 'bn'] as const)('ChangedElsewhere, %s', (locale) => {
    it('says what happened, offers the fresh values and has no axe violation', async () => {
        const onReload = vi.fn();
        const user = userEvent.setup();
        const { container } = renderKit(
            <ChangedElsewhere onReload={onReload} />,
            { locale },
        );
        const en = locale === 'en';

        expect(
            screen.getByText(
                en
                    ? 'This was changed by someone else after you opened the form.'
                    : 'আপনি ফর্ম খোলার পর অন্য কেউ এটি বদলেছেন।',
            ),
        ).toBeInTheDocument();
        expect(screen.getByRole('status')).toBeInTheDocument();

        await user.click(
            screen.getByRole('button', {
                name: en ? 'Load the fresh values' : 'নতুন মান আনুন',
            }),
        );

        expect(onReload).toHaveBeenCalledTimes(1);
        await expectNoAxeViolations(container);
    });

    it('takes its own first line', () => {
        renderKit(
            <ChangedElsewhere
                title="The profile changed."
                onReload={vi.fn()}
            />,
            { locale },
        );

        expect(screen.getByText('The profile changed.')).toBeInTheDocument();
    });
});

describe('useVersionedForm, a form that starts with other values or changes its record', () => {
    const v2: Versioned<Values> = {
        version: 'v2',
        values: { name: 'Nadia Khan', title: 'Lead' },
    };
    const offered: Values = { name: 'Nadia', title: 'Head' };

    it('starts with offered values that stand on the version of the record', () => {
        const { result, rerender } = renderHook(
            ({ fresh }: { fresh: Versioned<Values> }) =>
                useVersionedForm(fresh, same, offered),
            { initialProps: { fresh: v1 } },
        );

        expect(result.current.typed).toEqual(offered);
        expect(result.current.version).toBe('v1');
        expect(result.current.touched).toBe(true);
        rerender({ fresh: v2 });
        expect(result.current.typed).toEqual(offered);
        expect(result.current.outdated).toBe(true);
    });

    it('takes the typing along to another record, on the version of that one', () => {
        const other: Versioned<Values> = {
            version: 'x9',
            values: { name: 'Rafiq', title: 'Doctor' },
        };
        const { result, rerender } = mount();

        act(() => result.current.setTyped(offered));
        act(() => result.current.rebase(other));
        rerender({ fresh: other });

        expect(result.current.typed).toEqual(offered);
        expect(result.current.version).toBe('x9');
        expect(result.current.outdated).toBe(false);
    });
});
