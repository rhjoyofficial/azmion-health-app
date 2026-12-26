/** Waits; an `online` of the browser ends the wait for a line at once. */
export function rest(
    ms: number,
    signal: AbortSignal,
    wakesOnline: boolean,
): Promise<void> {
    return new Promise((resolve, reject) => {
        const end = () => {
            clearTimeout(timer);
            signal.removeEventListener('abort', stop);
            window.removeEventListener('online', wake);
        };
        const wake = () => {
            end();
            resolve();
        };
        const stop = () => {
            end();
            reject(signal.reason);
        };
        const timer = setTimeout(wake, ms);
        signal.addEventListener('abort', stop);

        if (wakesOnline) {
            window.addEventListener('online', wake);
        }
    });
}
