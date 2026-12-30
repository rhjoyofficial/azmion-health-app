/** The same object without these fields. */
export function without<T extends object, K extends keyof T>(
    whole: T,
    ...fields: K[]
): Omit<T, K> {
    const rest = { ...whole };
    fields.forEach((field) => {
        delete rest[field];
    });

    return rest;
}
