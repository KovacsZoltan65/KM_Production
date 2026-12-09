import axios from "axios";
import { describe, expect, it, vi } from "vitest";
import { rmaApi } from "@/Utils/rmaApi";
import { RmaRequestError } from "@/Utils/rmaRequestError";

const queries = [
    ["Customers", { context: "case_open" }],
    ["Items", { context: "rule_publish" }],
    ["Serials", { context: "case_open", customer_id: "01" }],
    ["Cases", {}],
    ["Orders", {}],
    [
        "Documents",
        { context: "handover_correct", serial_id: "01", evidence_id: 7 },
    ],
    ["Corrections", { serial_id: "01" }],
];

describe("RMA authorized query transport", () => {
    it.each(queries)(
        "maps %s through the existing helper and JSON session client",
        async (name, context) => {
            const page = {
                data: [{ id: 1, serial_number: "01" }],
                current_page: 2,
                per_page: 10,
                total: 11,
                last_page: 2,
            };
            vi.spyOn(axios, "request").mockResolvedValue({
                data: { data: page },
            });
            const filters = { search: "01", page: 2, per_page: 10, ...context };
            const before = JSON.stringify(axios.defaults);
            expect(
                await rmaApi[`query${name}`]({
                    ...filters,
                    actor_id: 9,
                    sort: "private",
                    include: "*",
                    unsupported: true,
                }),
            ).toEqual(page);
            expect(axios.request).toHaveBeenCalledExactlyOnceWith({
                method: "get",
                url: `/admin/rma/queries/${name.toLowerCase()}`,
                data: undefined,
                params: filters,
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
                withCredentials: true,
                withXSRFToken: true,
            });
            expect(JSON.stringify(axios.defaults)).toBe(before);
            expect(page.data[0].serial_number).toBe("01");
        },
    );
    it("exposes exactly seven query methods and preserves all eleven business methods", () => {
        expect(
            Object.keys(rmaApi).filter((name) => name.startsWith("query")),
        ).toEqual(queries.map(([name]) => `query${name}`));
        expect(
            Object.keys(rmaApi).filter((name) => !name.startsWith("query")),
        ).toEqual([
            "openCase",
            "readCase",
            "readCaseHistory",
            "readOrder",
            "readOrderHistory",
            "publishRule",
            "applicableRule",
            "recordHandover",
            "handoverHistory",
            "assessWarranty",
            "assessmentHistory",
        ]);
    });
    it("retains absence null and literal search characters without changing command identity behavior", async () => {
        vi.spyOn(axios, "request").mockResolvedValue({
            data: { data: { data: [] } },
        });
        await rmaApi.queryDocuments({
            context: "assessment",
            order_id: "01",
            search: "%_!",
            page: 1,
        });
        expect(axios.request.mock.calls[0][0].params).toEqual({
            context: "assessment",
            order_id: "01",
            search: "%_!",
            page: 1,
        });
        await rmaApi.queryCustomers({ context: "case_open", search: null });
        expect(axios.request.mock.calls[1][0].params).toEqual({
            context: "case_open",
            search: null,
        });
        await rmaApi.queryCases();
        expect(axios.request.mock.calls[2][0].params).toEqual({});
    });
    it.each([401, 403, 404, 422, 500, undefined])(
        "uses existing safe error classification for %s without retry",
        async (status) => {
            vi.spyOn(axios, "request").mockRejectedValue(
                status
                    ? { response: { status, data: { message: "private" } } }
                    : { code: "ERR_NETWORK" },
            );
            await expect(
                rmaApi.queryOrders({ search: "WO-" }),
            ).rejects.toBeInstanceOf(RmaRequestError);
            expect(axios.request).toHaveBeenCalledTimes(1);
        },
    );
});
