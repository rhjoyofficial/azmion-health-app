// A file the server refused (browser walk M1): the card says the true reason and offers no "Try again" that can never work.
// The words about the network stand there only when the network was the trouble.
import { fireEvent, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { FileUpload, UploadRefused } from './file-upload';
import type { UploadFn } from './file-upload';

const REASON = 'This PDF is locked with a password.';
const NETWORK = /Check the network/;

const choose = (container: HTMLElement, name = 'scan.pdf') =>
    fireEvent.change(
        container.querySelector('input[type="file"]') as HTMLInputElement,
        {
            target: {
                files: [new File(['x'], name, { type: 'application/pdf' })],
            },
        },
    );

describe('a refused file', () => {
    it('is headed by the reason, once, with another file as the way on', async () => {
        const upload = vi
            .fn<UploadFn>()
            .mockRejectedValue(new UploadRefused(REASON));
        const { container } = renderKit(
            <FileUpload upload={upload} error={REASON} />,
        );
        choose(container);

        expect(await screen.findByRole('alert')).toHaveTextContent(REASON);
        expect(screen.getAllByText(REASON)).toHaveLength(1);
        expect(container).not.toHaveTextContent(NETWORK);
        expect(screen.queryByRole('button', { name: 'Try again' })).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Choose another file' }),
        ).toBeEnabled();
        await expectNoAxeViolations(container);
    });

    it('can be sent again when the reason passes by itself', async () => {
        const upload = vi
            .fn<UploadFn>()
            .mockRejectedValueOnce(new UploadRefused('Wait a little.', true))
            .mockResolvedValueOnce(undefined);
        const { container } = renderKit(<FileUpload upload={upload} />);
        choose(container);
        expect(await screen.findByRole('alert')).toHaveTextContent(
            'Wait a little.',
        );

        await userEvent.click(
            screen.getByRole('button', { name: 'Try again' }),
        );
        expect(await screen.findByText(/^Uploaded/)).toBeInTheDocument();
    });

    it('keeps the words under the box when the card says something else', async () => {
        const { container } = renderKit(
            <FileUpload upload={vi.fn<UploadFn>()} error={REASON} />,
        );

        expect(container).toHaveTextContent(REASON);
    });

    it('still blames the network for a network fault', async () => {
        const { container } = renderKit(
            <FileUpload
                upload={vi
                    .fn<UploadFn>()
                    .mockRejectedValue(new Error('network'))}
            />,
        );
        choose(container);

        expect(await screen.findByRole('alert')).toHaveTextContent(NETWORK);
        expect(
            screen.getByRole('button', { name: 'Try again' }),
        ).toBeInTheDocument();
    });
});
