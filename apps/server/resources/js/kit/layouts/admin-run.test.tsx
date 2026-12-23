// A write of an admin page that the server refuses with a problem and no field errors (AuthProblem:
// 303 back, shared prop `problem`) is a refusal, not a success (review RW8E2, LOW 6): the caller
// hears it through onError and the words stand in a toast on every admin page, with or without the
// step-up data. The step-up request itself stays what it is.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { KitToaster, toast } from '@/kit/feedback/toast';
import { STEP_UP, answer } from '@/kit/test/accounts-admin';
import { setAdminPage } from '@/kit/test/admin';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { useAdminRun } from './admin-page';

const heard = { success: vi.fn(), error: vi.fn(), deferred: vi.fn() };

function Writer() {
    const { run, dialog } = useAdminRun();

    return (
        <>
            <button
                type="button"
                onClick={() =>
                    run(
                        { method: 'post', url: '/admin/thing' },
                        {
                            onSuccess: heard.success,
                            onError: heard.error,
                            onDeferred: heard.deferred,
                        },
                    )
                }
            >
                Do it
            </button>
            {dialog}
            <KitToaster />
        </>
    );
}

beforeEach(() => {
    vi.clearAllMocks();
});

afterEach(() => {
    toast.dismiss();
});

describe.each([
    ['with step-up data', STEP_UP],
    ['without step-up data', null],
] as const)('an admin write, %s', (_name, stepUp) => {
    it.each(['en', 'bn'] as const)(
        'refused with a problem: onError and a toast, never onSuccess, %s',
        async (locale) => {
            const user = userEvent.setup();
            setAdminPage('/admin/x', { stepUp });
            renderKit(<Writer />, { locale });
            const words = w(locale, 'auth_errors.last_admin');

            await user.click(screen.getByRole('button', { name: 'Do it' }));
            answer('post', { problem: { code: 'last_admin' } });

            expect(heard.success).not.toHaveBeenCalled();
            expect(heard.error).toHaveBeenCalledExactlyOnceWith({
                form: words,
            });
            expect(await screen.findByText(words)).toBeInTheDocument();
        },
    );

    it('taken: onSuccess with the page', async () => {
        const user = userEvent.setup();
        setAdminPage('/admin/x', { stepUp });
        renderKit(<Writer />);

        await user.click(screen.getByRole('button', { name: 'Do it' }));
        answer('post', { problem: null, id: 7 });

        expect(heard.success).toHaveBeenCalledExactlyOnceWith({
            props: { problem: null, id: 7 },
        });
        expect(heard.error).not.toHaveBeenCalled();
    });
});

it('a step-up request is deferred, not refused', async () => {
    const user = userEvent.setup();
    setAdminPage('/admin/x', { stepUp: STEP_UP });
    renderKit(<Writer />);

    await user.click(screen.getByRole('button', { name: 'Do it' }));
    answer('post', { problem: { code: 'step_up_required' } });

    expect(heard.deferred).toHaveBeenCalledTimes(1);
    expect(heard.error).not.toHaveBeenCalled();
    expect(heard.success).not.toHaveBeenCalled();
});
