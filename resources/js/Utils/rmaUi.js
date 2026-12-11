/** Presentation capabilities only. The backend remains the authorization boundary. */
export function rmaCapabilities(auth = {}) {
    const can = (name) =>
        auth.roles?.includes("super-admin") ||
        auth.permissions?.includes(name) === true;
    const cases = can("repair-requests.view");
    const orders = can("repair-orders.view");
    const warranty = can("repair-orders.warranty");
    const documents = can("documents.view");
    return {
        cases,
        orders,
        create: can("repair-requests.create"),
        publish: warranty,
        handover: warranty && documents,
        handoverHistory: orders && documents,
        assessmentHistory: cases && orders,
        assess: cases && orders && warranty,
        override:
            cases &&
            orders &&
            warranty &&
            documents &&
            can("repair-orders.warranty-override"),
        documents,
    };
}

export function rmaSelectionLabel(record) {
    if (!record) return "";
    if (Object.hasOwn(record, "handover_reference")) {
        return [
            record.handover_reference,
            record.handed_over_at,
            `#${record.id}`,
        ].join(" · ");
    }
    return [
        record.serial_number ??
            record.case_number ??
            record.work_order_number ??
            record.code ??
            record.item_number ??
            record.handover_reference ??
            record.title,
        record.name ??
            record.item_name ??
            record.original_filename ??
            record.handed_over_at,
        record.version == null ? null : `v${record.version}`,
    ]
        .filter((value) => value != null && value !== "")
        .join(" · ");
}
