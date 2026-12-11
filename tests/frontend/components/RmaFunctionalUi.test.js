import { afterEach, describe, expect, it, vi } from "vitest";
import { flushPromises } from "@vue/test-utils";
import { nextTick } from "vue";
import InputText from "primevue/inputtext";
import Select from "primevue/select";
import Checkbox from "primevue/checkbox";
import Remote from "@/Components/Rma/RmaRemoteSelect.vue";
import Field from "@/Components/Rma/RmaField.vue";
import Command from "@/Components/Rma/RmaCommandForm.vue";
import Records from "@/Components/Rma/RmaRecords.vue";
import Read from "@/Components/Rma/RmaReadResult.vue";
import CaseForm from "@/Components/Rma/RmaCaseForm.vue";
import Detail from "@/Components/Rma/RmaDetail.vue";
import Rules from "@/Components/Rma/RmaRules.vue";
import Handovers from "@/Components/Rma/RmaHandovers.vue";
import Assessments from "@/Components/Rma/RmaAssessments.vue";
import Index from "@/Pages/Admin/Rma/Index.vue";
import { rmaApi } from "@/Utils/rmaApi";
import { rmaCapabilities } from "@/Utils/rmaUi";
import { inertiaPage, inertiaRouter } from "../mocks/inertia.js";
import { mountWithApp } from "../helpers/mount.js";

vi.mock("@/Utils/rmaApi", () => ({
    rmaApi: Object.fromEntries(
        [
            "queryCustomers",
            "queryItems",
            "querySerials",
            "queryCases",
            "queryOrders",
            "queryDocuments",
            "queryCorrections",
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
        ].map((name) => [name, vi.fn()]),
    ),
}));
const wrappers = [];
function mount(component, props = {}, options = {}) {
    const wrapper = mountWithApp(component, { props, ...options });
    wrappers.push(wrapper);
    return wrapper;
}
afterEach(() => {
    wrappers.splice(0).forEach((w) => w.unmount());
    Object.values(rmaApi).forEach((mock) => mock.mockReset());
});
const deferred = () => {
    let resolve, reject;
    const promise = new Promise((a, b) => {
        resolve = a;
        reject = b;
    });
    return { promise, resolve, reject };
};
const page = (data, current = 1, total = data.length) => ({
    data,
    current_page: current,
    per_page: 10,
    total,
    last_page: total > 10 ? 2 : 1,
});
const failure = (status) =>
    status
        ? {
              response: {
                  status,
                  data: {
                      message: "SECRET SQL",
                      errors: {
                          "members.0.reported_fault": ["Required fault"],
                      },
                  },
              },
          }
        : { code: "ERR_NETWORK" };
async function choose(wrapper, method, value, context) {
    const component = wrapper
        .findAllComponents(Remote)
        .find(
            (w) =>
                w.props("method") === method &&
                (!context || w.props("filters").context === context),
        );
    expect(component, `${method}:${context}`).toBeTruthy();
    component.vm.$emit("update:modelValue", value);
    await nextTick();
    return component;
}
async function field(wrapper, name, value) {
    wrapper
        .findAllComponents(Field)
        .find((w) => w.props("name") === name)
        .vm.$emit("update:modelValue", value);
    await nextTick();
}
async function submit(wrapper) {
    await wrapper.get("form").trigger("submit");
    await flushPromises();
}
async function click(wrapper, text) {
    const button = wrapper.findAll("button").find((w) => w.text() === text);
    expect(button, text).toBeTruthy();
    await button.trigger("click");
    await flushPromises();
}
const stamp = "2026-12-09T12:34:56.123456+01:00";

describe("RMA remote selection", () => {
    it("maps correction search and distinguishes identical references using returned record identities", async () => {
        rmaApi.queryCorrections.mockResolvedValue(
            page([
                {
                    id: 7,
                    handover_reference: "Same proof",
                    handed_over_at: stamp,
                },
                {
                    id: 8,
                    handover_reference: "Same proof",
                    handed_over_at: stamp,
                },
            ]),
        );
        const w = mount(Remote, {
            label: "Evidence",
            method: "queryCorrections",
            filters: { serial_id: 5 },
        });
        await w.findComponent(InputText).setValue("Same");
        await click(w, "rma.ui.search");
        expect(rmaApi.queryCorrections).toHaveBeenCalledExactlyOnceWith({
            serial_id: 5,
            search: "Same",
            page: 1,
            per_page: 10,
        });
        const labels = w.findAll("li button").map((button) => button.text());
        expect(labels[0]).not.toBe(labels[1]);
        expect(labels[1]).toContain("#8");
        await click(w, labels[1]);
        expect(w.emitted("update:modelValue").at(-1)[0]).toEqual({
            id: 8,
            handover_reference: "Same proof",
            handed_over_at: stamp,
        });
    });
    it("never enumerates initially, debounces literal input and preserves exact serial strings and selected records", async () => {
        vi.useFakeTimers();
        rmaApi.querySerials.mockResolvedValue(
            page([
                {
                    id: 1,
                    serial_number: "01",
                    item_number: "P",
                    item_name: "Product",
                },
            ]),
        );
        const w = mount(Remote, {
            label: "Serial",
            method: "querySerials",
            filters: { context: "case_open", customer_id: 2 },
        });
        expect(rmaApi.querySerials).not.toHaveBeenCalled();
        await w.findComponent(InputText).setValue("0");
        await w.findComponent(InputText).setValue("01");
        await vi.advanceTimersByTimeAsync(299);
        expect(rmaApi.querySerials).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(1);
        await flushPromises();
        expect(rmaApi.querySerials).toHaveBeenCalledExactlyOnceWith({
            context: "case_open",
            customer_id: 2,
            search: "01",
            page: 1,
            per_page: 10,
        });
        await click(w, "01 · Product");
        expect(w.emitted("update:modelValue")[0][0].serial_number).toBe("01");
        await w.setProps({ modelValue: { id: 1, serial_number: "01" } });
        rmaApi.querySerials.mockResolvedValue(page([]));
        await w.findComponent(InputText).setValue("1");
        await vi.advanceTimersByTimeAsync(300);
        await flushPromises();
        expect(w.get("[data-selected]").text()).toContain("01");
        expect(w.text()).toContain("rma.ui.empty");
    });
    it("rejects stale successes and failures, exposes loading, and resets dependent context and selection", async () => {
        const old = deferred(),
            latest = deferred();
        rmaApi.queryCustomers
            .mockReturnValueOnce(old.promise)
            .mockReturnValueOnce(latest.promise);
        const w = mount(Remote, {
            label: "Customer",
            method: "queryCustomers",
            filters: { context: "case_open" },
        });
        await w.findComponent(InputText).setValue("A");
        await click(w, "rma.ui.search");
        expect(w.text()).toContain("rma.ui.loading");
        await w.findComponent(InputText).setValue("B");
        await click(w, "rma.ui.search");
        latest.resolve(page([{ id: 2, code: "B", name: "New" }]));
        await flushPromises();
        old.reject(failure(500));
        await flushPromises();
        expect(w.text()).toContain("B · New");
        expect(w.text()).not.toContain("SECRET");
        await w.setProps({
            filters: { context: "handover_record" },
            modelValue: { id: 2, code: "B" },
        });
        expect(w.emitted("update:modelValue").at(-1)).toEqual([null]);
        expect(w.find("li").exists()).toBe(false);
    });
    it("paginates with the same context and bounded sizes, clears selection and displays safe errors", async () => {
        rmaApi.queryCases.mockResolvedValue(
            page([{ id: 7, case_number: "RMA-01" }], 1, 11),
        );
        const w = mount(Remote, {
            label: "Case",
            method: "queryCases",
            modelValue: { id: 8, case_number: "RMA-OLD" },
        });
        await w.findComponent(InputText).setValue("RMA");
        await click(w, "rma.ui.search");
        await click(w, "rma.ui.next");
        expect(rmaApi.queryCases).toHaveBeenLastCalledWith({
            search: "RMA",
            page: 2,
            per_page: 10,
        });
        w.findComponent(Select).vm.$emit("update:modelValue", 25);
        await flushPromises();
        expect(rmaApi.queryCases).toHaveBeenLastCalledWith({
            search: "RMA",
            page: 1,
            per_page: 25,
        });
        await click(w, "rma.ui.clear");
        expect(w.emitted("update:modelValue").at(-1)).toEqual([null]);
        rmaApi.queryCases.mockRejectedValue(failure(403));
        await click(w, "rma.ui.search");
        expect(w.get("[role=alert]").text()).toContain(
            "notifications.error.forbidden",
        );
        expect(w.text()).not.toContain("SECRET");
        expect(w.get("input").attributes("maxlength")).toBe("128");
        expect(w.get("label").attributes("for")).toBe(
            w.get("input").attributes("id"),
        );
    });
    it("does not request empty or disabled searches and disables duplicate selections", async () => {
        rmaApi.querySerials.mockResolvedValue(
            page([{ id: 1, serial_number: "01" }]),
        );
        const w = mount(Remote, {
            label: "Serial",
            method: "querySerials",
            disabled: true,
            excluded: [1],
        });
        await w.findComponent(InputText).setValue("01");
        await w.get("input").trigger("keydown.enter");
        expect(rmaApi.querySerials).not.toHaveBeenCalled();
        await w.setProps({ disabled: false });
        await w.get("input").trigger("keydown.enter");
        expect(rmaApi.querySerials).not.toHaveBeenCalled();
        await w.findComponent(InputText).setValue("01");
        await w.get("input").trigger("keydown.enter");
        await flushPromises();
        expect(w.findAll("li button")[0].attributes("disabled")).toBeDefined();
    });
});

describe("RMA command lifecycle across all four mutation families", () => {
    it.each(["openCase", "publishRule", "recordHandover", "assessWarranty"])(
        "%s keeps original command identity, route target and payload after edits; retries once explicitly",
        async (method) => {
            const wait = deferred();
            rmaApi[method]
                .mockReturnValueOnce(wait.promise)
                .mockResolvedValueOnce({ id: 9 });
            let current = { target_id: "01", justification: "Original" };
            const send = (p) =>
                ["recordHandover", "assessWarranty"].includes(method)
                    ? rmaApi[method](p.target_id, p)
                    : rmaApi[method](p);
            const w = mount(Command, {
                payload: () => current,
                send,
                ready: true,
            });
            await w.get("form").trigger("submit");
            await w.get("form").trigger("submit");
            expect(rmaApi[method]).toHaveBeenCalledTimes(1);
            const args = structuredClone(rmaApi[method].mock.calls[0]);
            const body = args.at(-1);
            expect(body.idempotency_key).toMatch(/^[0-9a-f-]{36}$/);
            wait.reject(failure(500));
            await flushPromises();
            expect(w.text()).toContain("rma.ui.uncertain");
            current = { target_id: "1", justification: "Edited" };
            await w.get("form").trigger("submit");
            expect(rmaApi[method]).toHaveBeenCalledTimes(1);
            await click(w, "rma.ui.retry");
            expect(rmaApi[method].mock.calls[1]).toEqual(args);
            expect(w.text()).toContain("rma.ui.success");
            await click(w, "rma.ui.new_command");
            await submit(w);
            expect(
                rmaApi[method].mock.calls[2].at(-1).idempotency_key,
            ).not.toBe(body.idempotency_key);
        },
    );
    it.each([401, 403, 404, 409, 419, 422, 500, null])(
        "safely presents %s, preserves identity, and keeps validation errors",
        async (status) => {
            const send = vi.fn().mockRejectedValue(failure(status));
            const w = mount(Command, {
                payload: () => ({ reporter_name: "A" }),
                send,
                ready: true,
            });
            await submit(w);
            expect(send).toHaveBeenCalledTimes(1);
            expect(w.text()).not.toContain("SECRET SQL");
            expect(w.text()).not.toContain("expired");
            if (status === 422)
                expect(
                    w
                        .get('[data-field-error="members.0.reported_fault"]')
                        .text(),
                ).toContain("Required fault");
            if (status === 419)
                expect(w.text()).toContain("rma.errors.csrf_or_session");
            expect(w.text().includes("rma.ui.uncertain")).toBe(
                !status || status >= 500,
            );
            await click(w, "rma.ui.retry");
            expect(send.mock.calls[0]).toEqual(send.mock.calls[1]);
        },
    );
    it("requires explicit warning acknowledgement before abandoning uncertainty and protects navigation", async () => {
        const send = vi.fn().mockRejectedValue(failure(null));
        const w = mount(Command, {
            payload: () => ({ a: 1 }),
            send,
            ready: true,
        });
        await submit(w);
        const before = inertiaRouter.on.mock.calls.find(
            (c) => c[0] === "before",
        )[1];
        const preventDefault = vi.fn();
        vi.spyOn(window, "confirm").mockReturnValue(false);
        before({ preventDefault });
        expect(preventDefault).toHaveBeenCalledOnce();
        await click(w, "rma.ui.abandon");
        expect(w.text()).toContain("rma.ui.discard_warning");
        await click(w, "rma.ui.cancel");
        expect(w.text()).toContain("rma.ui.retry");
        await click(w, "rma.ui.abandon");
        await click(w, "rma.ui.confirm_discard");
        expect(w.text()).not.toContain("rma.ui.retry");
        await submit(w);
        expect(send.mock.calls[0][0].idempotency_key).not.toBe(
            send.mock.calls[1][0].idempotency_key,
        );
    });
    it("requires an explicit new command for corrected validation and never automatically retries", async () => {
        let current = { reported_fault: "" };
        const send = vi
            .fn()
            .mockRejectedValueOnce(failure(422))
            .mockResolvedValue({ id: 1 });
        const w = mount(Command, { payload: () => current, send, ready: true });
        await submit(w);
        current = { reported_fault: "Fixed" };
        await submit(w);
        expect(send).toHaveBeenCalledTimes(1);
        await click(w, "rma.ui.abandon");
        await submit(w);
        expect(send.mock.calls[1][0].reported_fault).toBe("Fixed");
        expect(send.mock.calls[1][0].idempotency_key).not.toBe(
            send.mock.calls[0][0].idempotency_key,
        );
    });
});

describe("RMA functional workflows", () => {
    it("opens a case for a create-only user with exact multi-serial payload, stable rows and no follow-up reads", async () => {
        rmaApi.openCase.mockResolvedValue({
            id: 1,
            number: "RMA-NEW",
            orders: [{ id: 2, number: "RO-NEW" }],
        });
        const w = mount(CaseForm);
        await choose(w, "queryCustomers", { id: 4, code: "C" });
        await field(w, "reporter_name", "Reporter");
        await field(w, "email", "r@example.test");
        await choose(w, "querySerials", { id: 5, serial_number: "01" });
        await field(w, "reported_fault", "Fault 01");
        await click(w, "rma.ui.add_member");
        const selectors = w
            .findAllComponents(Remote)
            .filter((c) => c.props("method") === "querySerials");
        expect(selectors[1].props("excluded")).toEqual([5]);
        selectors[1].vm.$emit("update:modelValue", {
            id: 6,
            serial_number: "1",
        });
        const faults = w
            .findAllComponents(Field)
            .filter((c) => c.props("name") === "reported_fault");
        faults[1].vm.$emit("update:modelValue", "Fault 1");
        await nextTick();
        const ids = w
            .findAll("[data-member]")
            .map((r) => r.attributes("data-member"));
        await submit(w);
        expect(rmaApi.openCase.mock.calls[0][0]).toEqual({
            idempotency_key: expect.any(String),
            owner_customer_id: 4,
            reporter_name: "Reporter",
            reporter_contact: { email: "r@example.test" },
            members: [
                {
                    serial_id: 5,
                    serial_number: "01",
                    reported_fault: "Fault 01",
                },
                { serial_id: 6, serial_number: "1", reported_fault: "Fault 1" },
            ],
        });
        expect(w.text()).toContain("RMA-NEW");
        expect(w.text()).toContain("RO-NEW");
        expect(rmaApi.readCase).not.toHaveBeenCalled();
        expect(rmaApi.readOrder).not.toHaveBeenCalled();
        expect(
            w.findAll("[data-member]").map((r) => r.attributes("data-member")),
        ).toEqual(ids);
    });
    it("resets customer-dependent serials, blocks duplicate submission, and maps nested errors to stable rows", async () => {
        rmaApi.openCase.mockRejectedValue(failure(422));
        const w = mount(CaseForm);
        await choose(w, "queryCustomers", { id: 4 });
        await field(w, "reporter_name", "Reporter");
        await choose(w, "querySerials", { id: 5, serial_number: "01" });
        await field(w, "reported_fault", "Fault");
        await submit(w);
        expect(
            w.get('[data-row-error="members.0.reported_fault"]').text(),
        ).toBe("Required fault");
        await click(w, "rma.ui.abandon");
        await click(w, "rma.ui.add_member");
        const old = w.findAll("[data-member]")[1].attributes("data-member");
        await click(w, "rma.ui.remove_member");
        expect(w.findAll("[data-member]")[0].attributes("data-member")).toBe(
            old,
        );
        await choose(w, "queryCustomers", { id: 9 });
        expect(
            w
                .findAllComponents(Remote)
                .filter((c) => c.props("method") === "querySerials")[0]
                .props("modelValue"),
        ).toBeNull();
    });
    it.each([
        ["case", "queryCases", "readCase", "readCaseHistory"],
        ["order", "queryOrders", "readOrder", "readOrderHistory"],
    ])(
        "retrieves %s and ordered history independently",
        async (kind, query, read, history) => {
            rmaApi[read].mockResolvedValue({
                id: 8,
                case_number: "RMA-01",
                execution_status: "awaiting_receipt",
            });
            rmaApi[history].mockResolvedValue([
                {
                    id: 1,
                    event_sequence: 2,
                    to_state: "open",
                    occurred_at: stamp,
                },
                { id: 2, event_sequence: 1, to_state: "open" },
            ]);
            const w = mount(Detail, { kind });
            await choose(w, query, { id: 8 });
            await click(w, "rma.ui.load");
            expect(rmaApi[read]).toHaveBeenCalledExactlyOnceWith(8);
            await click(w, "rma.ui.history");
            expect(rmaApi[history]).toHaveBeenCalledExactlyOnceWith(8);
            expect(w.text()).toContain(stamp);
            const other = kind === "case" ? "readOrder" : "readCase";
            expect(rmaApi[other]).not.toHaveBeenCalled();
            await choose(w, query, { id: 9 });
            expect(w.text()).not.toContain(stamp);
        },
    );
    it("ignores a stale detail response and presents missing result and safe failures", async () => {
        const pending = deferred();
        const load = vi
            .fn()
            .mockReturnValueOnce(pending.promise)
            .mockResolvedValueOnce(null)
            .mockRejectedValueOnce(failure(403));
        const w = mount(Read, { load, ready: true, context: 1 });
        await click(w, "rma.ui.load");
        await w.setProps({ context: 2 });
        pending.resolve({ id: 1, case_number: "OLD" });
        await flushPromises();
        expect(w.text()).not.toContain("OLD");
        await click(w, "rma.ui.load");
        expect(w.text()).toContain("rma.ui.empty");
        await click(w, "rma.ui.load");
        expect(w.text()).toContain("notifications.error.forbidden");
    });
    it("publishes versioned rules and retrieves applicable rules preserving exact timestamp offsets", async () => {
        rmaApi.publishRule.mockResolvedValue({ id: 3, version: 2 });
        rmaApi.applicableRule.mockResolvedValue({
            id: 3,
            version: 2,
            effective_from: stamp,
            duration_unit: "month",
        });
        const w = mount(Rules, { publish: true, read: true });
        await choose(w, "queryItems", { id: 2 }, "rule_publish");
        await field(w, "effective_from", stamp);
        await field(w, "duration_value", "12");
        await field(w, "rule_reference", "Approval");
        await submit(w);
        expect(rmaApi.publishRule).toHaveBeenCalledWith({
            idempotency_key: expect.any(String),
            item_id: 2,
            effective_from: stamp,
            duration_value: "12",
            duration_unit: "month",
            rule_reference: "Approval",
        });
        await choose(w, "queryItems", { id: 2 }, "rule_read");
        await field(w, "at", stamp);
        await click(w, "rma.ui.load");
        expect(rmaApi.applicableRule).toHaveBeenCalledWith(2, stamp);
        expect(w.text()).toContain(stamp);
    });
    it("records handovers and append-only corrections without requiring history access", async () => {
        rmaApi.recordHandover.mockResolvedValue({ id: 8 });
        const w = mount(Handovers, { record: true, history: false });
        await choose(
            w,
            "querySerials",
            { id: 5, serial_number: "01" },
            "handover_record",
        );
        await choose(w, "queryCustomers", { id: 2 }, "handover_record");
        await choose(w, "queryDocuments", { id: 3 }, "handover_record");
        await field(w, "handed_over_at", stamp);
        await field(w, "handover_reference", "Proof");
        await submit(w);
        expect(rmaApi.recordHandover).toHaveBeenCalledWith(5, {
            idempotency_key: expect.any(String),
            serial_id: 5,
            recipient_customer_id: 2,
            evidence_document_id: 3,
            handed_over_at: stamp,
            handover_reference: "Proof",
        });
        expect(rmaApi.handoverHistory).not.toHaveBeenCalled();
        await click(w, "rma.ui.new_command");
        w.findComponent(Checkbox).vm.$emit("update:modelValue", true);
        await nextTick();
        await choose(
            w,
            "querySerials",
            { id: 6, serial_number: "1" },
            "handover_correct",
        );
        await choose(w, "queryCorrections", { id: 8 });
        const doc = w
            .findAllComponents(Remote)
            .find((c) => c.props("method") === "queryDocuments");
        expect(doc.props("filters")).toEqual({
            context: "handover_correct",
            serial_id: 6,
            evidence_id: 8,
        });
        await choose(w, "queryDocuments", { id: 4 });
        await submit(w);
        expect(rmaApi.recordHandover).toHaveBeenLastCalledWith(
            6,
            expect.objectContaining({
                supersedes_evidence_id: 8,
                evidence_document_id: 4,
            }),
        );
        expect(rmaApi.handoverHistory).not.toHaveBeenCalled();
    });
    it("resets dependent correction/documents and retrieves authorized handover history", async () => {
        rmaApi.handoverHistory.mockResolvedValue([
            { id: 9, handover_reference: "History", supersedes_evidence_id: 8 },
        ]);
        const w = mount(Handovers, { record: true, history: true });
        await choose(w, "querySerials", { id: 5 }, "handover_record");
        await choose(w, "queryDocuments", { id: 2 });
        await choose(w, "querySerials", { id: 6 }, "handover_record");
        expect(
            w
                .findAllComponents(Remote)
                .find((c) => c.props("method") === "queryDocuments")
                .props("modelValue"),
        ).toBeNull();
        await choose(w, "querySerials", { id: 6 }, "handover_history");
        await click(w, "rma.ui.history");
        expect(rmaApi.handoverHistory).toHaveBeenCalledExactlyOnceWith(6);
        expect(w.text()).toContain("History");
    });
    it("records a manually selected assessment with handover evidence and explicitly selected documented override", async () => {
        rmaApi.assessWarranty.mockResolvedValue({
            id: 5,
            classification: "non_warranty",
            version: 2,
        });
        rmaApi.handoverHistory.mockResolvedValue([
            {
                id: 4,
                handover_reference: "Proof",
                handed_over_at: stamp,
                evidence_document_id: 9,
            },
        ]);
        rmaApi.assessmentHistory.mockResolvedValue([
            { id: 1, classification: "warranty", warranty_end: stamp },
        ]);
        const w = mount(Assessments, {
            assess: true,
            override: true,
            documents: true,
        });
        await choose(w, "queryOrders", { id: 2 });
        expect(w.findComponent(Checkbox).props("modelValue")).toBe(false);
        w.findAllComponents(Select)
            .find((c) => c.props("optionValue") === "value")
            .vm.$emit("update:modelValue", "non_warranty");
        await field(w, "justification", "Manual decision");
        await choose(
            w,
            "querySerials",
            { id: 7, item_id: 9 },
            "handover_history",
        );
        await click(w, "rma.ui.load_evidence");
        await choose(w, "queryDocuments", { id: 9 }, "assessment");
        const evidence = w
            .findAllComponents(Select)
            .find((c) => typeof c.props("optionLabel") === "function");
        evidence.vm.$emit("update:modelValue", {
            id: 4,
            handover_reference: "Proof",
            handed_over_at: stamp,
            evidence_document_id: 9,
        });
        await nextTick();
        w.findComponent(Checkbox).vm.$emit("update:modelValue", true);
        await nextTick();
        await field(w, "override_reason", "Explicit approval");
        await choose(w, "queryDocuments", { id: 6 }, "override");
        await submit(w);
        expect(rmaApi.assessWarranty).toHaveBeenCalledExactlyOnceWith(2, {
            idempotency_key: expect.any(String),
            order_id: 2,
            classification: "non_warranty",
            justification: "Manual decision",
            handover_evidence_id: 4,
            override_reason: "Explicit approval",
            override_document_id: 6,
        });
        await click(w, "rma.ui.assessment_history");
        expect(w.text()).toContain(stamp);
        expect(rmaApi.assessmentHistory).toHaveBeenCalledWith(2);
    });
    it("maps assessment document selection through the actual handover document reference and resets mismatched proof", async () => {
        const proof = {
            id: 4,
            handover_reference: "Proof",
            handed_over_at: stamp,
            evidence_document_id: 9,
        };
        rmaApi.handoverHistory.mockResolvedValue([
            proof,
            { ...proof, id: 5, evidence_document_id: 10 },
        ]);
        rmaApi.assessWarranty.mockResolvedValue({
            id: 6,
            classification: "warranty",
            version: 1,
        });
        const w = mount(Assessments, {
            assess: true,
            documents: true,
            override: false,
        });
        await choose(w, "queryOrders", { id: 2 });
        const documentQuery = w
            .findAllComponents(Remote)
            .find(
                (c) =>
                    c.props("method") === "queryDocuments" &&
                    c.props("filters").context === "assessment",
            );
        expect(documentQuery.props("filters")).toEqual({
            context: "assessment",
            order_id: 2,
        });
        await choose(
            w,
            "querySerials",
            { id: 7, item_id: 8 },
            "handover_history",
        );
        await click(w, "rma.ui.load_evidence");
        await choose(w, "queryDocuments", { id: 9 }, "assessment");
        const choices = w
            .findAllComponents(Select)
            .find((c) => typeof c.props("optionLabel") === "function");
        expect(choices.props("options").map((row) => row.id)).toEqual([4]);
        choices.vm.$emit("update:modelValue", proof);
        w.findAllComponents(Select)
            .find((c) => c.props("optionValue") === "value")
            .vm.$emit("update:modelValue", "warranty");
        await field(w, "justification", "Manual supported decision");
        await submit(w);
        expect(rmaApi.assessWarranty).toHaveBeenCalledExactlyOnceWith(2, {
            idempotency_key: expect.any(String),
            order_id: 2,
            classification: "warranty",
            justification: "Manual supported decision",
            handover_evidence_id: 4,
        });
        expect(rmaApi.assessWarranty.mock.calls[0][1]).not.toHaveProperty(
            "evidence_document_id",
        );
        expect(rmaApi.assessWarranty.mock.calls[0][1]).not.toHaveProperty(
            "override_document_id",
        );
        await click(w, "rma.ui.new_command");
        await choose(w, "queryDocuments", { id: 10 }, "assessment");
        expect(choices.props("modelValue")).toBeNull();
        expect(choices.props("options").map((row) => row.id)).toEqual([5]);
        expect(w.findComponent(Command).props("ready")).toBe(false);
        await choose(w, "queryOrders", { id: 3 });
        expect(documentQuery.props("modelValue")).toBeNull();
    });
    it("distinguishes evidence with identical business references without inferring which record is current", async () => {
        const w = mount(Assessments, { assess: true, documents: true });
        const options = w
            .findAllComponents(Select)
            .find((c) => typeof c.props("optionLabel") === "function");
        const label = options.props("optionLabel");
        const first = {
            id: 7,
            handover_reference: "Same proof",
            handed_over_at: stamp,
            supersedes_evidence_id: null,
        };
        const correction = { ...first, id: 8, supersedes_evidence_id: 7 };
        expect(label(first)).not.toBe(label(correction));
        expect(label(first)).toContain("Same proof");
        expect(label(correction)).toContain(stamp);
        expect(label(correction)).toContain("#8");
        expect(label(correction)).toContain(
            "rma.ui.field.supersedes_evidence_id: #7",
        );
    });
    it("allows evidence-free pending assessment without Document permission and prevents automatic classification or override", async () => {
        rmaApi.assessWarranty.mockResolvedValue({
            id: 1,
            classification: "pending_assessment",
        });
        const w = mount(Assessments, {
            assess: true,
            documents: false,
            override: false,
        });
        await choose(w, "queryOrders", { id: 3 });
        await field(w, "justification", "Evidence missing");
        await submit(w);
        expect(rmaApi.assessWarranty).not.toHaveBeenCalled();
        w.findAllComponents(Select)
            .find((c) => c.props("optionValue") === "value")
            .vm.$emit("update:modelValue", "pending_assessment");
        await nextTick();
        await submit(w);
        expect(rmaApi.assessWarranty).toHaveBeenCalledWith(
            3,
            expect.objectContaining({ classification: "pending_assessment" }),
        );
        expect(w.findComponent(Checkbox).exists()).toBe(false);
        expect(rmaApi.queryDocuments).not.toHaveBeenCalled();
        expect(rmaApi.handoverHistory).not.toHaveBeenCalled();
    });
    it("renders only allowlisted record fields, localized status and exact microsecond values", () => {
        const w = mount(Records, {
            value: [
                {
                    id: 1,
                    classification: "warranty",
                    warranty_end: stamp,
                    storage_path: "SECRET",
                    trace: "SQL",
                },
            ],
        });
        expect(w.text()).toContain(stamp);
        expect(w.text()).toContain("rma.ui.value.warranty");
        expect(w.text()).not.toContain("SECRET");
        expect(w.text()).not.toContain("SQL");
    });
});

describe("RMA independent permission combinations", () => {
    const C = "repair-requests.create",
        V = "repair-requests.view",
        O = "repair-orders.view",
        W = "repair-orders.warranty",
        X = "repair-orders.warranty-override",
        D = "documents.view";
    it.each([
        [[], [], []],
        [[V], [], ["cases"]],
        [[C], [], ["create"]],
        [[O], [], ["orders", "rules"]],
        [[W], [], ["rules"]],
        [[X], [], []],
        [[V, O, W], [], ["cases", "orders", "rules", "assessments"]],
        [
            [V, O, W, X, D],
            [],
            ["cases", "orders", "rules", "handovers", "assessments"],
        ],
        [[W, D], [], ["rules", "handovers"]],
        [
            [],
            ["super-admin"],
            ["create", "cases", "orders", "rules", "handovers", "assessments"],
        ],
    ])(
        "renders only authorized workflow navigation for %j / %j",
        async (permissions, roles, expected) => {
            inertiaPage.props.auth = { permissions, roles };
            const w = mount(
                Index,
                { capabilities: {} },
                {
                    global: {
                        stubs: {
                            AdminLayout: { template: "<main><slot /></main>" },
                        },
                    },
                },
            );
            const labels = {
                create: "rma.entry.open_case",
                cases: "rma.entry.view_cases",
                orders: "rma.ui.order",
                rules: "rma.ui.rules",
                handovers: "rma.ui.handovers",
                assessments: "rma.ui.assessments",
            };
            expect(w.findAll("nav button").map((b) => b.text())).toEqual(
                expected.map((k) => labels[k]),
            );
            const access = rmaCapabilities({ permissions, roles });
            expect(w.findComponent(CaseForm).exists()).toBe(access.create);
            expect(w.findComponent(Assessments).exists()).toBe(
                access.assessmentHistory,
            );
            if (w.findComponent(Assessments).exists())
                expect(w.findComponent(Assessments).props("override")).toBe(
                    access.override,
                );
            expect(
                Object.values(rmaApi).some((fn) => fn.mock.calls.length),
            ).toBe(false);
        },
    );
    it("leaves active Employee rejection to the backend and safely displays its forbidden response", async () => {
        rmaApi.readCase.mockRejectedValue(failure(403));
        const w = mount(Detail, { kind: "case" });
        await choose(w, "queryCases", { id: 1 });
        await click(w, "rma.ui.load");
        expect(w.text()).toContain("notifications.error.forbidden");
        expect(w.text()).not.toContain("SECRET");
    });
});
