// What the card of a doctor's upload says for each way a file can fail (browser walk M1): the server's own words, the
// network, a server that did not answer as it should.
import { router } from '@inertiajs/react';
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { documentTypes } from '@/kit/test/doctor-own-fixtures';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { isBehindWrite } from '@/lib/who-asked';
import { DocumentUpload, PhotoUpload } from './own-upload';

vi.mock('@/lib/who-asked', () => ({ isBehindWrite: vi.fn(() => false) }));

type Options = {
    onError?: (errors: Record<string, string>) => void;
    onNetworkError?: (error: Error) => boolean | void;
    onHttpException?: (response: { status: number }) => boolean | void;
    onFinish?: () => void;
};

const post = vi.fn();
const NETWORK = /Check the network/;
const again = () => screen.queryByRole('button', { name: 'Try again' });

beforeEach(() => {
    vi.clearAllMocks();
    Object.assign(router, { post });
    // jsdom's File cannot be read by the test runner's own createObjectURL.
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:sample');
    vi.spyOn(URL, 'revokeObjectURL').mockReturnValue();
});

const choose = async (container: HTMLElement) => {
    fireEvent.change(
        container.querySelector('input[type=file]') as HTMLInputElement,
        {
            target: {
                files: [new File(['x'], 'me.jpg', { type: 'image/jpeg' })],
            },
        },
    );
    await waitFor(() => expect(post).toHaveBeenCalledOnce());
};

const answer = (how: (options: Options) => void) =>
    act(() => {
        const options = post.mock.lastCall?.[2] as Options;
        how(options);
        options.onFinish?.();
    });

const photo = async () => {
    const { container } = renderKit(
        <PhotoUpload url="/photo" maxMb={50} label="Photo" />,
    );
    await choose(container);

    return container;
};

describe('a photo', () => {
    it('that is refused is headed by the reason, said once', async () => {
        const container = await photo();
        const words = w('en', 'doctors.problem.picture_too_small');
        answer((options) => options.onError?.({ photo: words }));

        expect(await screen.findByRole('alert')).toHaveTextContent(words);
        expect(screen.getAllByText(words)).toHaveLength(1);
        expect(container).not.toHaveTextContent(NETWORK);
        expect(again()).toBeNull();
    });

    it('says that it was not sent when the page was open too long', async () => {
        await photo();
        answer((options) => options.onError?.({ expired: '' }));

        expect(await screen.findByRole('alert')).toHaveTextContent(
            w('en', 'forms.file.not_sent'),
        );
        expect(again()).toBeEnabled();
    });

    it('can go again when only the upload before it is still worked on', async () => {
        await photo();
        const words = w('en', 'doctors.problem.upload_running');
        answer((options) => options.onError?.({ photo: words }));

        expect(await screen.findByRole('alert')).toHaveTextContent(words);
        expect(again()).toBeEnabled();
    });

    // The line can break after the file was kept, and a server can answer 504 for work that it finished. `false`: the card says it,
    // so the notice for the whole app does not.
    it.each([
        [
            'a dead line',
            (options: Options) =>
                options.onNetworkError?.(new Error('offline')),
        ],
        [
            'a server that failed',
            (options: Options) => options.onHttpException?.({ status: 500 }),
        ],
        [
            'a server that was too slow',
            (options: Options) => options.onHttpException?.({ status: 504 }),
        ],
    ])(
        'nobody knows about after %s, and it can go again',
        async (_name, how) => {
            const container = await photo();
            answer((options) => {
                expect(how(options)).toBe(false);
            });

            expect(await screen.findByRole('alert')).toHaveTextContent(
                'We do not know yet whether the file arrived.',
            );
            expect(container).not.toHaveTextContent(
                w('en', 'forms.file.not_sent'),
            );
            expect(container).not.toHaveTextContent(NETWORK);
            expect(again()).toBeEnabled();
        },
    );

    // `false`: the card says it, so the notice for the whole app does not. The words of a limit come from there.
    it.each([
        ['a file that is too large for it', 413, false],
        ['no permission', 403, false],
        ['too many tries', 429, undefined],
    ])('does not blame the network for %s', async (_name, status, own) => {
        const container = await photo();
        answer((options) => {
            expect(options.onHttpException?.({ status })).toBe(own);
        });

        expect(await screen.findByRole('alert')).toHaveTextContent(
            w('en', 'forms.file.not_sent'),
        );
        expect(container).not.toHaveTextContent(NETWORK);
        expect(again()).toBeEnabled();
    });
});

it('does not say that a photo was not sent when only the page behind it is refused', async () => {
    await photo();
    vi.mocked(isBehindWrite).mockReturnValueOnce(true);
    answer((options) => {
        expect(options.onHttpException?.({ status: 429 })).toBe(false);
    });

    expect(await screen.findByRole('alert')).toHaveTextContent(
        w('en', 'feedback.failed.file'),
    );
});

describe('a document', () => {
    it('with a wrong number says so on the card too, and the same file can go again', async () => {
        const user = userEvent.setup();
        const { container } = renderKit(
            <DocumentUpload
                url="/credentials"
                types={documentTypes}
                limits={{
                    maxPictures: 4,
                    pictureMaxMb: 50,
                    pdfMaxMb: 10,
                    pdfMaxPages: 30,
                }}
            />,
        );
        await user.selectOptions(
            screen.getByRole('combobox'),
            'bmdc_registration',
        );
        await choose(container);
        const words = w('en', 'doctors.problem.number_not_valid');
        answer((options) => options.onError?.({ number: words }));

        expect(await screen.findByRole('alert')).toHaveTextContent(words);
        expect(container).not.toHaveTextContent(NETWORK);
        expect(again()).toBeEnabled();
    });
});

describe('a file without an answer', () => {
    it('is told on the card alone, not at the top of the page too', async () => {
        await photo();
        const options = post.mock.lastCall?.[2] as Options;

        expect(options.onNetworkError?.(new Error('offline'))).toBe(false);
        expect(options.onHttpException?.({ status: 500 })).toBe(false);
        expect(options.onHttpException?.({ status: 429 })).not.toBe(false);
    });
});
