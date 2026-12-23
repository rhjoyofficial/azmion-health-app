// A picture inside a PDF that cannot be read must not leave a white place on a page that looks whole
// (plan-WP-11 R13): a reviewer decides on what is shown. pdf.js by itself draws the rest and says "done".
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import { renderKitPage } from '@/kit/test/browser-pages';
import { BLACK_BOX, buildPdf } from '@/kit/test/pdf-bytes';
import { PdfViewer } from './pdf-viewer';

const made: string[] = [];

/** A picture that says it is JPEG 2000 and is nothing. */
const DAMAGED =
    '<< /Type /XObject /Subtype /Image /Width 400 /Height 400 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /JPXDecode /Length 9 >>\nstream\nnopicture\nendstream';
const WITH_PICTURE = `${BLACK_BOX} q 600 0 0 200 0 0 cm /P Do Q`;

function show(pages: string[]) {
    const url = URL.createObjectURL(
        new Blob(
            [
                buildPdf({
                    pages,
                    resources: '/XObject << /P 10 0 R >>',
                    objects: [DAMAGED],
                }),
            ],
            { type: 'application/octet-stream' },
        ),
    );
    made.push(url);

    return renderKitPage(
        <PdfViewer url={url} label="Medical degree" maxPages={5} />,
    );
}

const refused = async (page: number) =>
    expect(
        await screen.findByRole('alert', {}, { timeout: 20_000 }),
    ).toHaveTextContent(`Page ${page} cannot be shown`);

afterEach(() => {
    made.splice(0).forEach((url) => URL.revokeObjectURL(url));
});

describe('a damaged picture', () => {
    it('makes its page an error, at every size, and leaves the other pages alone', async () => {
        const user = userEvent.setup();
        await show([WITH_PICTURE, BLACK_BOX]);
        await refused(1);

        await user.click(screen.getByRole('button', { name: 'Larger' }));
        await screen.findByText('125%');
        await refused(1);

        await user.click(screen.getByRole('button', { name: 'Next page' }));
        await waitFor(
            () => expect(document.querySelector('canvas')).not.toBeNull(),
            { timeout: 20_000 },
        );
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('is still an error on every page that shows it again', async () => {
        const user = userEvent.setup();
        await show([WITH_PICTURE, WITH_PICTURE, WITH_PICTURE, WITH_PICTURE]);

        for (const page of [1, 2, 3, 4]) {
            await refused(page);
            if (page < 4) {
                await user.click(
                    screen.getByRole('button', { name: 'Next page' }),
                );
                await screen.findByText(`Page ${page + 1} of 4`, {
                    selector: 'span',
                });
            }
        }
    });
});
