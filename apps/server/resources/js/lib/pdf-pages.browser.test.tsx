// pdf.js in a real browser (plan-WP-18 decision 7): our worker starts from our own address, a page is
// drawn, and a PDF that cannot be drawn whole says so. The PDFs are written here, byte by byte.
import { expect, it } from 'vite-plus/test';
import { PDFJS_FOLDER, PDFJS_RESOURCES, PDFJS_WORKER } from './pdf-files';
import { openPdf } from './pdf-pages';

/** One A4 page; `more` adds objects or replaces the ones made here (number => body). */
function onePagePdf(
    more: Record<number, string> = {},
    trailer = '',
): Uint8Array {
    const picture = more[6] !== undefined;
    const text = `BT /F1 48 Tf 60 700 Td (HAEMOGLOBIN) Tj ET${picture ? ' /Im1 Do' : ''}`;
    const objects: Record<number, string> = {
        1: '<< /Type /Catalog /Pages 2 0 R >>',
        2: '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3: `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 5 0 R /Resources << /Font << /F1 4 0 R >> ${picture ? '/XObject << /Im1 6 0 R >>' : ''} >> >>`,
        // Named, not carried: the font has to come from our own folder or from the reader's device.
        4: '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        5: `<< /Length ${text.length} >>\nstream\n${text}\nendstream`,
        ...more,
    };
    let file = '%PDF-1.7\n';
    let xref = 'xref\n0 1\n0000000000 65535 f \n';

    for (const [number, body] of Object.entries(objects)) {
        xref += `${number} 1\n${String(file.length).padStart(10, '0')} 00000 n \n`;
        file += `${number} 0 obj\n${body}\nendobj\n`;
    }

    return new TextEncoder().encode(
        `${file}${xref}trailer\n<< /Size 20 /Root 1 0 R ${trailer} >>\nstartxref\n${file.length}\n%%EOF\n`,
    );
}

async function draw(data: Uint8Array): Promise<HTMLCanvasElement> {
    const pdf = await openPdf(data);

    try {
        const page = await pdf.getPage(1);
        const canvas = document.createElement('canvas');
        const viewport = page.getViewport({ scale: 1 });
        canvas.width = viewport.width;
        canvas.height = viewport.height;
        await page.render({ canvas, viewport }).promise;

        return canvas;
    } finally {
        await pdf.loadingTask.destroy();
    }
}

/** How many dark pixels a part of the page has. */
function ink(canvas: HTMLCanvasElement, top: number, height: number): number {
    const { data } = canvas
        .getContext('2d')!
        .getImageData(0, top, canvas.width, height);
    let dark = 0;

    for (let at = 0; at < data.length; at += 4) {
        dark += data[at]! < 100 ? 1 : 0;
    }

    return dark;
}

it('draws the words where they stand, with a font the PDF does not carry', async () => {
    const canvas = await draw(onePagePdf());

    expect(ink(canvas, 90, 60)).toBeGreaterThan(1000);
    expect(ink(canvas, 200, 600)).toBe(0);
});

it('finds the worker and the four folders at our own address', async () => {
    const samples: Record<(typeof PDFJS_RESOURCES)[number], string> = {
        cmaps: 'UniJIS-UTF16-H.bcmap',
        standard_fonts: 'LiberationSans-Regular.ttf',
        wasm: 'openjpeg.wasm',
        iccs: 'CGATS001Compat-v2-micro.icc',
    };
    const names = [
        PDFJS_WORKER,
        ...PDFJS_RESOURCES.map((folder) => `${folder}/${samples[folder]}`),
    ];

    for (const name of names) {
        const answer = await fetch(`/${PDFJS_FOLDER}${name}`);

        expect(answer.ok, name).toBe(true);
        expect(answer.headers.get('content-type'), name).not.toContain('html');
        expect((await answer.arrayBuffer()).byteLength).toBeGreaterThan(1000);
    }
});

it('says that a PDF is locked', async () => {
    const key = 'ab'.repeat(32);
    const locked = onePagePdf(
        {
            9: `<< /Filter /Standard /V 2 /R 3 /Length 128 /P -44 /O <${key}> /U <${key}> >>`,
        },
        '/Encrypt 9 0 R /ID [<00> <00>]',
    );

    await expect(openPdf(locked)).rejects.toMatchObject({
        name: 'PasswordException',
    });
});

it('fails on a picture above the limit instead of leaving a hole in the page', async () => {
    const pixels = 'x'.repeat(100);
    const huge = onePagePdf({
        6: `<< /Type /XObject /Subtype /Image /Width 9000 /Height 9000 /ColorSpace /DeviceGray /BitsPerComponent 8 /Length 100 >>\nstream\n${pixels}\nendstream`,
    });

    await expect(draw(huge)).rejects.toThrow();
});
