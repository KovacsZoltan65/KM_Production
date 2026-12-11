<script setup>
import { computed } from "vue";
defineOptions({ name: "RmaRecords" });
const props = defineProps({
    value: { default: null },
    title: { type: String, default: "" },
});
const records = computed(() =>
    Array.isArray(props.value)
        ? props.value
        : props.value == null
          ? []
          : [props.value],
);
// Only committed DTO fields; never render arbitrary response properties.
const fields = [
    "id",
    "number",
    "case_number",
    "work_order_number",
    "status",
    "execution_status",
    "current_attempt_number",
    "created_at",
    "repair_request_id",
    "repair_order_id",
    "repair_request_item_id",
    "item_instance_id",
    "state_dimension",
    "from_state",
    "to_state",
    "occurred_at",
    "reason",
    "event_sequence",
    "item_id",
    "version",
    "effective_from",
    "duration_value",
    "duration_unit",
    "rule_reference",
    "approved_at",
    "recipient_customer_id",
    "handed_over_at",
    "handover_reference",
    "evidence_document_id",
    "verified_at",
    "supersedes_evidence_id",
    "subject_item_id",
    "classification",
    "handover_evidence_id",
    "product_warranty_rule_id",
    "warranty_start",
    "warranty_end",
    "assessed_at",
    "justification",
    "is_override",
    "override_reason",
];
const enums = [
    "status",
    "execution_status",
    "state_dimension",
    "from_state",
    "to_state",
    "classification",
    "duration_unit",
];
</script>
<template>
    <section class="space-y-3" aria-live="polite">
        <h3 v-if="title" class="font-semibold">{{ title }}</h3>
        <p v-if="records.length === 0">{{ $t("rma.ui.empty") }}</p>
        <article
            v-for="(record, index) in records"
            :key="record.id ?? index"
            class="rounded border border-slate-200 p-3"
        >
            <dl class="grid gap-2 sm:grid-cols-2">
                <template v-for="field in fields" :key="field">
                    <div v-if="Object.hasOwn(record, field)" class="min-w-0">
                        <dt class="text-sm text-slate-600">
                            {{ $t(`rma.ui.field.${field}`) }}
                        </dt>
                        <dd class="break-words whitespace-pre-wrap">
                            {{
                                record[field] == null
                                    ? "—"
                                    : typeof record[field] === "boolean"
                                      ? $t(
                                            record[field]
                                                ? "rma.ui.yes"
                                                : "rma.ui.no",
                                        )
                                      : enums.includes(field)
                                        ? $t(`rma.ui.value.${record[field]}`)
                                        : record[field]
                            }}
                        </dd>
                    </div>
                </template>
            </dl>
            <RmaRecords
                v-if="Array.isArray(record.orders)"
                :value="record.orders"
                :title="$t('rma.ui.order')"
            />
        </article>
    </section>
</template>
