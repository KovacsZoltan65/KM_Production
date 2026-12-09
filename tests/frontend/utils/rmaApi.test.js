import axios from "axios";
import { describe, expect, it, vi } from "vitest";
import { rmaApi } from "@/Utils/rmaApi";
import { createRmaCommand } from "@/Utils/rmaCommand";
import { RmaRequestError, resolveRmaError } from "@/Utils/rmaRequestError";
import { resolveRequestError } from "@/Composables/useRequestError";

const at = "2026-01-31T11:30:00.123456+01:00";
const key = " key\0é ";
const config = () => axios.request.mock.calls.at(-1)[0];

describe("RMA JSON communication", () => {
    it("uses exactly eleven concrete endpoints, JSON and existing session/XSRF integration", async () => {
        vi.spyOn(axios, "request").mockResolvedValue({
            data: { data: { id: 17 } },
        });
        const operations = [
            [
                () => rmaApi.openCase({ idempotency_key: key }),
                "post",
                "/admin/rma/cases",
            ],
            [() => rmaApi.readCase("01"), "get", "/admin/rma/cases/01"],
            [
                () => rmaApi.readCaseHistory(17),
                "get",
                "/admin/rma/cases/17/history",
            ],
            [() => rmaApi.readOrder(17), "get", "/admin/rma/orders/17"],
            [
                () => rmaApi.readOrderHistory(17),
                "get",
                "/admin/rma/orders/17/history",
            ],
            [
                () => rmaApi.publishRule({ idempotency_key: key }),
                "post",
                "/admin/rma/warranty-rules",
            ],
            [
                () => rmaApi.applicableRule(17, at),
                "get",
                "/admin/rma/items/17/warranty-rule",
            ],
            [
                () => rmaApi.recordHandover("01", { idempotency_key: key }),
                "post",
                "/admin/rma/serials/01/handovers",
            ],
            [
                () => rmaApi.handoverHistory(17),
                "get",
                "/admin/rma/serials/17/handovers",
            ],
            [
                () => rmaApi.assessWarranty(17, { idempotency_key: key }),
                "post",
                "/admin/rma/orders/17/warranty-assessments",
            ],
            [
                () => rmaApi.assessmentHistory(17),
                "get",
                "/admin/rma/orders/17/warranty-assessments",
            ],
        ];
        const defaults = JSON.stringify(axios.defaults);
        expect(
            Object.keys(rmaApi).filter((name) => !name.startsWith("query")),
        ).toHaveLength(11);
        for (const [invoke, method, url] of operations) {
            expect(await invoke()).toEqual({ id: 17 });
            expect(config()).toMatchObject({
                method,
                url,
                withCredentials: true,
                withXSRFToken: true,
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
            });
            expect(
                Object.keys(config().headers).some((name) =>
                    name.toLowerCase().startsWith("x-inertia"),
                ),
            ).toBe(false);
        }
        expect(axios.request).toHaveBeenCalledTimes(11);
        expect(JSON.stringify(axios.defaults)).toBe(defaults);
        await rmaApi.applicableRule(17, at);
        expect(config().params).toEqual({ at });
    });
    it("maps only actual fields while preserving serial strings absent null and timestamp precision", async () => {
        vi.spyOn(axios, "request").mockResolvedValue({ data: { data: null } });
        const state = {
            idempotency_key: key,
            owner_customer_id: "01",
            reporter_name: " Name ",
            reporter_contact: { phone: "001" },
            members: [
                {
                    serial_id: "01",
                    serial_number: "0001",
                    reported_fault: "fault",
                    status: "forged",
                },
            ],
            actor_id: 999,
            created_by: 999,
            status: "closed",
            unrelated: true,
        };
        await rmaApi.openCase(state);
        expect(config().data).toEqual({
            idempotency_key: key,
            owner_customer_id: "01",
            reporter_name: " Name ",
            reporter_contact: { phone: "001" },
            members: [
                {
                    serial_id: "01",
                    serial_number: "0001",
                    reported_fault: "fault",
                },
            ],
        });
        expect(config().data).not.toHaveProperty("reporter_employee_id");
        await rmaApi.openCase({ ...state, reporter_employee_id: null });
        expect(config().data.reporter_employee_id).toBeNull();
        const rule = {
            idempotency_key: key,
            item_id: 17,
            effective_from: at,
            duration_value: 12,
            duration_unit: "month",
            rule_reference: "r",
        };
        await rmaApi.publishRule({ ...rule, approved_by: 999, version: 3 });
        expect(config().data).toEqual(rule);
        const proof = {
            idempotency_key: key,
            recipient_customer_id: 1,
            handed_over_at: at,
            handover_reference: "h",
            evidence_document_id: 1,
            supersedes_evidence_id: null,
        };
        await rmaApi.recordHandover("01", { ...proof, verified_by: 999 });
        expect(config().data).toEqual(proof);
        const assessment = {
            idempotency_key: key,
            classification: "warranty",
            justification: "manual",
            handover_evidence_id: null,
            product_warranty_rule_id: null,
            override_reason: null,
            override_document_id: null,
        };
        await rmaApi.assessWarranty(1, {
            ...assessment,
            assessed_by: 999,
            expires_at: at,
        });
        expect(config().data).toEqual(assessment);
        expect(await rmaApi.applicableRule(1, at)).toBeNull();
    });
    it.each([null, "", "é".repeat(65)])(
        "never silently replaces an invalid mutation key: %j",
        (idempotency_key) => {
            vi.spyOn(axios, "request");
            expect(() => rmaApi.publishRule({ idempotency_key })).toThrow();
            expect(axios.request).not.toHaveBeenCalled();
        },
    );
    it.each([undefined, 409, 422, 419, 401, 403, 500])(
        "retains explicit retry identity and submitted payload after outcome %j",
        async (status) => {
            const cause = status
                ? { response: { status, data: {} } }
                : { code: "ERR_NETWORK", request: {} };
            vi.spyOn(axios, "request")
                .mockRejectedValueOnce(cause)
                .mockResolvedValueOnce({ data: { data: { id: 17 } } });
            const form = {
                item_id: 1,
                effective_from: at,
                duration_value: 12,
                duration_unit: "month",
                rule_reference: "original",
            };
            const command = createRmaCommand(form);
            await expect(
                rmaApi.publishRule(command.payload),
            ).rejects.toBeInstanceOf(RmaRequestError);
            const submitted = structuredClone(config().data);
            form.rule_reference = "changed";
            expect(axios.request).toHaveBeenCalledTimes(1);
            await rmaApi.publishRule(command.payload);
            expect(config().data).toEqual(submitted);
            expect(axios.request).toHaveBeenCalledTimes(2);
        },
    );
});

describe("RMA error interpretation", () => {
    it.each([
        [401, "unauthenticated"],
        [403, "forbidden"],
        [404, "not_found"],
        [409, "conflict"],
        [419, "csrf_or_session"],
        [422, "validation"],
        [500, "server"],
        [503, "http"],
    ])("classifies %i safely as %s", (status, kind) => {
        const error = new RmaRequestError({
            response: {
                status,
                data: { message: "SQL private", trace: ["private"] },
                headers: { "x-inertia-location": "/" },
            },
        });
        const result = resolveRmaError(error);
        expect(result).toMatchObject({ status, kind, fieldErrors: {} });
        expect(JSON.stringify(result)).not.toContain("private");
        if (status === 409)
            expect(result.summary).toBe("notifications.error.conflict");
        if (status === 419)
            expect(result.summary).toBe("rma.errors.csrf_or_session");
    });
    it("preserves valid field errors without accepting arbitrary response structures", () => {
        const source = {
            reporter_name: ["Required"],
            "members.0.serial_number": ["Invalid"],
            invalid: { trace: "private" },
        };
        const error = new RmaRequestError({
            response: { status: 422, data: { errors: source } },
        });
        source.reporter_name[0] = "modified";
        expect(resolveRmaError(error).fieldErrors).toEqual({
            reporter_name: ["Required"],
            "members.0.serial_number": ["Invalid"],
        });
        expect(
            resolveRmaError({ response: { status: 422, data: "private HTML" } })
                .fieldErrors,
        ).toEqual({});
        expect(
            resolveRmaError({ response: { status: 422, data: { errors: [] } } })
                .fieldErrors,
        ).toEqual({});
    });
    it("distinguishes transport failure from unexpected failures and leaves global behavior intact", async () => {
        expect(resolveRmaError({ code: "ERR_NETWORK" })).toMatchObject({
            status: null,
            kind: "network",
            summary: "notifications.error.network",
        });
        expect(resolveRmaError(new Error("private"))).toMatchObject({
            status: null,
            kind: "unexpected",
            summary: "notifications.error.default",
        });
        expect(resolveRequestError({ response: { status: 419 } }).summary).toBe(
            "notifications.error.session_expired",
        );
        vi.spyOn(axios, "request").mockResolvedValue({
            data: { trace: "private" },
        });
        await expect(rmaApi.readCase(1)).rejects.toMatchObject({
            kind: "unexpected",
        });
    });
});
