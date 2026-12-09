import axios from "axios";
import { route } from "@/Utils/routes";
import { validateRmaKey } from "@/Utils/rmaCommand";
import { RmaRequestError } from "@/Utils/rmaRequestError";

const pick = (payload, fields) =>
    Object.fromEntries(
        fields
            .filter((field) => Object.hasOwn(payload, field))
            .map((field) => [field, structuredClone(payload[field])]),
    );

async function request(method, name, parameters = {}, data, params) {
    try {
        const response = await axios.request({
            method,
            url: route(name, parameters),
            data,
            params,
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            withCredentials: true,
            withXSRFToken: true,
        });
        if (!response.data || !Object.hasOwn(response.data, "data")) {
            throw new TypeError("Unexpected RMA response envelope.");
        }
        return response.data.data;
    } catch (error) {
        throw new RmaRequestError(error);
    }
}

function command(payload, fields) {
    validateRmaKey(payload.idempotency_key);
    return pick(payload, ["idempotency_key", ...fields]);
}

export const rmaApi = Object.freeze({
    queryCustomers(filters = {}) {
        return request(
            "get",
            "admin.rma.queries.customers",
            {},
            undefined,
            pick(filters, ["search", "page", "per_page", "context"]),
        );
    },
    queryItems(filters = {}) {
        return request(
            "get",
            "admin.rma.queries.items",
            {},
            undefined,
            pick(filters, ["search", "page", "per_page", "context"]),
        );
    },
    querySerials(filters = {}) {
        return request(
            "get",
            "admin.rma.queries.serials",
            {},
            undefined,
            pick(filters, [
                "search",
                "page",
                "per_page",
                "context",
                "customer_id",
            ]),
        );
    },
    queryCases(filters = {}) {
        return request(
            "get",
            "admin.rma.queries.cases",
            {},
            undefined,
            pick(filters, ["search", "page", "per_page"]),
        );
    },
    queryOrders(filters = {}) {
        return request(
            "get",
            "admin.rma.queries.orders",
            {},
            undefined,
            pick(filters, ["search", "page", "per_page"]),
        );
    },
    queryDocuments(filters = {}) {
        return request(
            "get",
            "admin.rma.queries.documents",
            {},
            undefined,
            pick(filters, [
                "search",
                "page",
                "per_page",
                "context",
                "serial_id",
                "order_id",
                "evidence_id",
            ]),
        );
    },
    queryCorrections(filters = {}) {
        return request(
            "get",
            "admin.rma.queries.corrections",
            {},
            undefined,
            pick(filters, ["search", "page", "per_page", "serial_id"]),
        );
    },
    openCase(payload) {
        const data = command(payload, [
            "owner_customer_id",
            "reporter_name",
            "reporter_contact",
            "reporter_employee_id",
            "members",
        ]);
        if (Array.isArray(data.members)) {
            data.members = data.members.map((member) =>
                member && typeof member === "object" && !Array.isArray(member)
                    ? pick(member, [
                          "serial_id",
                          "serial_number",
                          "reported_fault",
                      ])
                    : member,
            );
        }
        return request("post", "admin.rma.cases.store", {}, data);
    },
    readCase(caseId) {
        return request("get", "admin.rma.cases.show", { case: caseId });
    },
    readCaseHistory(caseId) {
        return request("get", "admin.rma.cases.history", { case: caseId });
    },
    readOrder(order) {
        return request("get", "admin.rma.orders.show", { order });
    },
    readOrderHistory(order) {
        return request("get", "admin.rma.orders.history", { order });
    },
    publishRule(payload) {
        return request(
            "post",
            "admin.rma.warranty-rules.store",
            {},
            command(payload, [
                "item_id",
                "effective_from",
                "duration_value",
                "duration_unit",
                "rule_reference",
            ]),
        );
    },
    applicableRule(item, at) {
        return request(
            "get",
            "admin.rma.items.warranty-rule",
            { item },
            undefined,
            { at },
        );
    },
    recordHandover(serial, payload) {
        return request(
            "post",
            "admin.rma.serials.handovers.store",
            { serial },
            command(payload, [
                "recipient_customer_id",
                "handed_over_at",
                "handover_reference",
                "evidence_document_id",
                "supersedes_evidence_id",
            ]),
        );
    },
    handoverHistory(serial) {
        return request("get", "admin.rma.serials.handovers.index", { serial });
    },
    assessWarranty(order, payload) {
        return request(
            "post",
            "admin.rma.orders.warranty-assessments.store",
            { order },
            command(payload, [
                "classification",
                "justification",
                "handover_evidence_id",
                "product_warranty_rule_id",
                "override_reason",
                "override_document_id",
            ]),
        );
    },
    assessmentHistory(order) {
        return request("get", "admin.rma.orders.warranty-assessments.index", {
            order,
        });
    },
});
