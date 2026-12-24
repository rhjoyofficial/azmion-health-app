// A second upload while one runs (W11-A2): the server refuses it with its own words, and each page
// with an upload shows them on the card the file was put in.
import { router } from '@inertiajs/react';
import { fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, expect, it, vi } from 'vite-plus/test';
import { formProps, profileProps } from '@/kit/test/doctor-own-fixtures';
import { renderKit } from '@/kit/test/render';
import { setPageProps } from '@/kit/test/setup';
import bn from '../../../../lang/json/doctors/bn.json';
import en from '../../../../lang/json/doctors/en.json';
import ApplicationForm from './application/form';
import EditProfile from './profile/edit';

const KEY = 'doctors.problem.upload_running';
const post = vi.fn();

beforeEach(() => {
    vi.clearAllMocks();
    Object.assign(router, { post });
    setPageProps({});
    // jsdom's File cannot be read by the test runner's own createObjectURL.
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:sample');
    vi.spyOn(URL, 'revokeObjectURL').mockReturnValue();
});

const words = (all: Record<string, string>) => all[KEY];

const refuse = (text: string) => {
    const options = post.mock.lastCall?.[2] as {
        onError: (errors: Record<string, string>) => void;
        onFinish: () => void;
    };
    act(() => {
        options.onError({ photo: text });
        options.onFinish();
    });
};

it('has its own words in both languages', () => {
    expect(words(en)).toMatch(/Wait a few seconds/);
    expect(words(bn)).toMatch(/কয়েক সেকেন্ড/);
});

it('shows them on the photo of the application', async () => {
    renderKit(<ApplicationForm {...formProps} />);
    const about = screen.getByRole('region', { name: 'About you' });
    const files = [new File(['x'], 'me.jpg', { type: 'image/jpeg' })];
    fireEvent.change(
        about.querySelector('input[type=file]') as HTMLInputElement,
        { target: { files } },
    );
    await waitFor(() => expect(post).toHaveBeenCalledOnce());
    refuse(words(en));

    await waitFor(() => expect(about).toHaveTextContent(words(en)));
});

it('shows them on the own profile and keeps the photo that was chosen', async () => {
    const user = userEvent.setup();
    renderKit(<EditProfile {...profileProps} />);
    const photo = new File(['x'], 'me.jpg', { type: 'image/jpeg' });
    await user.upload(screen.getByLabelText(/New photo/), photo);
    await user.click(screen.getByRole('button', { name: 'Send for review' }));
    refuse(words(en));
    expect(
        screen.getByRole('region', { name: 'Photo and bio' }),
    ).toHaveTextContent(words(en));

    await user.click(screen.getByRole('button', { name: 'Send for review' }));
    expect(post).toHaveBeenCalledTimes(2);
    expect(post.mock.lastCall?.[1]).toMatchObject({ photo });
});
