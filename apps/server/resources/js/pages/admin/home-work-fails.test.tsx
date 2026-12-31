// The form that counts a day again comes from the server when it is opened (home-work.tsx). On a bad line it does not come at first:
// the page says so, asks again on a press, and the keyboard goes on in the form.
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it, vi } from 'vite-plus/test';
import { setAdminPage } from '@/kit/test/admin';
import { renderKit } from '@/kit/test/render';
import { HomeWork } from './home-work';

const line = vi.hoisted(() => ({ isDown: true }));

vi.mock('./parts/count-again', async (importOriginal) => {
    const real = await importOriginal<object>();

    return {
        ...real,
        get CountAgainForm() {
            if (line.isDown) {
                throw new Error('no line');
            }

            return (real as { CountAgainForm: unknown }).CountAgainForm;
        },
    };
});

it('says that the form did not come, and gets it on the next try', async () => {
    setAdminPage('/admin', { permissions: [] });
    renderKit(
        <HomeWork
            work={{
                asOf: '2027-01-15T08:05:00Z',
                span: 'day',
                month: null,
                tiles: [],
                desk: [
                    {
                        key: 'complaints',
                        isUnread: false,
                        count: 1,
                        hasMore: false,
                        since: null,
                        isDue: false,
                        late: 0,
                        url: null,
                    },
                ],
                againUrl: '/admin/metrics',
            }}
        />,
    );
    const user = userEvent.setup();
    await user.click(screen.getByRole('button', { name: 'Count a day again' }));
    const again = await screen.findByRole('button', { name: 'Try again' });
    expect(screen.queryByRole('textbox')).toBeNull();

    line.isDown = false;
    await user.click(again);
    const day = await screen.findByRole('textbox', { name: /Day/ });
    // The button that was pressed is gone: the keyboard goes on at the form and not at the top of the page.
    await user.tab();
    expect(day).toHaveFocus();
});
