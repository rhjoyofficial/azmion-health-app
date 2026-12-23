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
import { buildPdf } from '@/kit/test/pdf-bytes';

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
                setUrl(
                    URL.createObjectURL(
                        new Blob([buildPdf({ pages: Array(3).fill(PAGE) })]),
                    ),
                )
            }
        >
            Open a sample PDF
        </Button>
    ) : (
        <PdfViewer url={url} label="Sample document" maxPages={5} />
    );
}

const PAGE = 'BT /F 40 Tf 100 600 Td (Sample document) Tj ET';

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
