import { trans } from "laravel-vue-i18n";
import { resolveRequestError } from "@/Composables/useRequestError";

const kinds = {
    401: "unauthenticated",
    403: "forbidden",
    404: "not_found",
    409: "conflict",
    419: "csrf_or_session",
    422: "validation",
    500: "server",
};

export class RmaRequestError extends Error {
    constructor(cause) {
        super("RMA request failed", { cause });
        this.name = "RmaRequestError";
        const status = cause?.response?.status;
        this.status =
            Number.isInteger(status) && status >= 100 && status <= 599
                ? status
                : null;
        this.kind =
            kinds[this.status] ||
            (this.status
                ? "http"
                : cause?.request || cause?.code === "ERR_NETWORK"
                  ? "network"
                  : "unexpected");
        const fields =
            this.status === 422 ? cause?.response?.data?.errors : null;
        this.fieldErrors =
            fields && typeof fields === "object" && !Array.isArray(fields)
                ? Object.fromEntries(
                      Object.entries(fields)
                          .filter(
                              ([, values]) =>
                                  Array.isArray(values) &&
                                  values.every(
                                      (value) => typeof value === "string",
                                  ),
                          )
                          .map(([field, values]) => [field, [...values]]),
                  )
                : {};
    }
}

/** Localized presentation uses the existing safe resolver; 419 does not assert session expiry. */
export function resolveRmaError(error) {
    const failure =
        error instanceof RmaRequestError ? error : new RmaRequestError(error);
    const feedback = resolveRequestError(
        failure.kind === "network" ? { code: "ERR_NETWORK" } : failure,
    );

    return {
        ...feedback,
        status: failure.status,
        kind: failure.kind,
        fieldErrors: failure.fieldErrors,
        summary:
            failure.status === 419
                ? trans("rma.errors.csrf_or_session")
                : feedback.summary,
    };
}
