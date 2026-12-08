/** A new logical command owns one immutable snapshot; retries explicitly reuse payload. */
export function createRmaCommand(
    payload,
    key = globalThis.crypto.randomUUID(),
) {
    if (Object.hasOwn(payload, "idempotency_key")) {
        throw new TypeError(
            "Pass an existing command key explicitly as the second argument.",
        );
    }
    validateRmaKey(key);
    const snapshot = structuredClone({ ...payload, idempotency_key: key });

    return Object.freeze({
        idempotencyKey: key,
        get payload() {
            return structuredClone(snapshot);
        },
    });
}

export function validateRmaKey(key) {
    if (typeof key !== "string" || key.length === 0) {
        throw new TypeError("An explicit nonempty command key is required.");
    }
    if (new TextEncoder().encode(key).byteLength > 128) {
        throw new RangeError("The command key exceeds 128 UTF-8 bytes.");
    }
}
