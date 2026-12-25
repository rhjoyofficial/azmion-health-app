// A save without an answer (ruling of 25 Dec 2026): the line broke, or the server had a fault, and
// the paper may be there already. A change of its words would then be lost, and another picture would
// make a second paper. So the page of a new paper is locked until an answer has come, also when
// the person leaves it and comes back. This lives in the memory of the tab only: a reload empties it, and
// so does another login, because it holds pictures of a person's papers.
import type { VaultUpload } from '@/lib/vault-upload';
import type { PaperValues } from './paper-fields';

export type Paper = {
    /** The pictures that will be sent. */
    pages: Blob[];
    /** What the person picked: one PDF, or a photo for each page. */
    files: File[];
    fromPdf: boolean;
};

export type HeldSave = {
    upload: VaultUpload;
    uploadId: string;
    paper: Paper;
    values: PaperValues;
};

let owner: string | null = null;
const saves = new Map<string, HeldSave>();

/** The saves of this login that wait for an answer, by the address they go to (it names the person). */
export function heldSaves(userId: string | null): Map<string, HeldSave> {
    if (owner !== userId) {
        saves.clear();
        owner = userId;
    }

    return saves;
}
