// Gallery section of the review pieces (plan-WP-11 group B): who a doctor is, one document in its states, the steps of a
// status, the earlier decisions. Everything is made up. The files of a document have no address here, so opening one shows
// the state "could not be opened".
import { useState, type ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { PdfViewer } from '@/kit/content/pdf-viewer';
import { ApprovalReviews } from '@/kit/doctors/approval-reviews';
import { CredentialRow } from '@/kit/doctors/credential-row';
import { DoctorIdentity } from '@/kit/doctors/doctor-identity';
import {
    sampleCredential,
    sampleFile,
    sampleIdentity,
    sampleReview,
} from '@/kit/doctors/review-fixtures';
import { StatusSteps } from '@/kit/doctors/status-steps';

function Row({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-3 border-b border-border-default py-5">
            <h3 className="text-overline text-text-secondary">{title}</h3>
            {children}
        </div>
    );
}

const nothing = () => undefined;

/** The reader of pdf.js comes with the press, as on the real pages. */
function SamplePdf() {
    const [url, setUrl] = useState<string | null>(null);

    return url === null ? (
        <Button
            variant="secondary"
            className="self-start"
            onClick={() =>
                setUrl(URL.createObjectURL(new Blob([samplePdf(3)])))
            }
        >
            Open a sample PDF
        </Button>
    ) : (
        <PdfViewer url={url} label="Sample document" maxPages={5} />
    );
}

/** A small PDF with the same line on every page. */
function samplePdf(pages: number): string {
    const text = 'BT /F 40 Tf 100 600 Td (Sample document) Tj ET';
    const numbers = Array.from({ length: pages }, (_, index) => index + 5);
    const objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        `<< /Type /Pages /Count ${pages} /Kids [${numbers.map((n) => `${n} 0 R`).join(' ')}] >>`,
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        `<< /Length ${text.length} >>\nstream\n${text}\nendstream`,
        ...numbers.map(
            () =>
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Contents 4 0 R /Resources << /Font << /F 3 0 R >> >> >>',
        ),
    ];
    let file = '%PDF-1.7\n';
    const places = objects.map((object, index) => {
        const at = file.length;
        file += `${index + 1} 0 obj\n${object}\nendobj\n`;

        return `${String(at).padStart(10, '0')} 00000 n \n`;
    });
    const size = objects.length + 1;

    return `${file}xref\n0 ${size}\n0000000000 65535 f \n${places.join('')}trailer\n<< /Size ${size} /Root 1 0 R >>\nstartxref\n${file.length}\n%%EOF\n`;
}

export default function DoctorsSection() {
    return (
        <>
            <Row title="PdfViewer">
                <SamplePdf />
            </Row>
            <Row title="DoctorIdentity">
                <DoctorIdentity
                    doctor={sampleIdentity}
                    photoName="Karim Uddin (Sample)"
                />
            </Row>
            <Row title="CredentialRow: waits, accepted with a note, refused">
                <CredentialRow
                    credential={sampleCredential({ isRenewal: true })}
                    onRenew={nothing}
                />
                <CredentialRow
                    credential={sampleCredential({
                        typeName: {
                            bn: 'ডিগ্রির সনদ',
                            en: 'Degree certificate',
                        },
                        status: 'verified',
                        checkNote: 'Seen in the register',
                        files: [
                            sampleFile({
                                kind: 'picture',
                                pageCount: null,
                                link: null,
                                askLink: '#ask',
                            }),
                        ],
                    })}
                    onRenew={nothing}
                />
                <CredentialRow
                    credential={sampleCredential({
                        typeName: { bn: 'এনআইডি', en: 'NID' },
                        status: 'rejected',
                        number: null,
                        issuedOn: null,
                        expiresOn: null,
                        hasExpiry: false,
                        checkNote: 'The picture is not clear.',
                        files: [],
                    })}
                    onRenew={nothing}
                />
            </Row>
            <Row title="StatusSteps">
                <StatusSteps
                    steps={[
                        {
                            from: 'approved',
                            to: 'suspended',
                            at: '2026-12-22T06:00:00Z',
                            by: 'Sample Lead',
                            reason: 'Two complaints',
                        },
                        {
                            from: 'under_review',
                            to: 'approved',
                            at: '2026-12-10T06:00:00Z',
                            by: 'Sample Reviewer',
                            reason: null,
                        },
                        {
                            from: null,
                            to: 'draft',
                            at: '2026-12-01T06:00:00Z',
                            by: null,
                            reason: null,
                        },
                    ]}
                />
            </Row>
            <Row title="ApprovalReviews">
                <ApprovalReviews reviews={[sampleReview]} />
            </Row>
        </>
    );
}
