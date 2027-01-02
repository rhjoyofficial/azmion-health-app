// The key of one press (Idempotency-Key). In a file of its own: a page of a patient needs it without the words and the code of the videos.

/** A random UUID; `crypto.randomUUID` is missing on a page opened without https (a phone on the office network). */
export function newKey(): string {
    if (typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes]
        .map((byte) => byte.toString(16).padStart(2, '0'))
        .join('');

    return hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
}
