<script setup>
import { ref, watch, computed } from "vue";
import Select from "primevue/select";
import Checkbox from "primevue/checkbox";
import Button from "primevue/button";
import { trans } from "laravel-vue-i18n";
import { rmaApi } from "@/Utils/rmaApi";
import { resolveRmaError } from "@/Utils/rmaRequestError";
import { rmaSelectionLabel } from "@/Utils/rmaUi";
import RmaRemoteSelect from "./RmaRemoteSelect.vue";
import RmaField from "./RmaField.vue";
import RmaCommandForm from "./RmaCommandForm.vue";
import RmaReadResult from "./RmaReadResult.vue";
const props = defineProps({
    assess: Boolean,
    override: Boolean,
    documents: Boolean,
});
const order = ref(null);
const serial = ref(null);
const evidence = ref(null);
const evidenceDocument = ref(null);
const choices = ref([]);
const loading = ref(false);
const error = ref("");
const classification = ref(null);
const justification = ref("");
const override = ref(false);
const reason = ref("");
const document = ref(null);
let sequence = 0;
const classifications = computed(() =>
    ["warranty", "non_warranty", "pending_assessment"].map((value) => ({
        value,
        label: trans(`rma.ui.value.${value}`),
    })),
);
const matchingEvidence = computed(() =>
    evidenceDocument.value
        ? choices.value.filter(
              (record) =>
                  record.evidence_document_id === evidenceDocument.value.id,
          )
        : [],
);
const ready = computed(
    () =>
        !!order.value &&
        !!classification.value &&
        !!justification.value &&
        (classification.value === "pending_assessment" || !!evidence.value) &&
        (evidence.value
            ? evidenceDocument.value?.id === evidence.value.evidence_document_id
            : !evidenceDocument.value) &&
        (!override.value || (!!reason.value && !!document.value)),
);
watch(order, () => {
    serial.value = null;
    evidence.value = null;
    document.value = null;
    evidenceDocument.value = null;
});
watch(serial, () => {
    sequence++;
    evidence.value = null;
    evidenceDocument.value = null;
    choices.value = [];
    error.value = "";
    loading.value = false;
});
watch(evidenceDocument, () => {
    evidence.value = null;
});
watch(override, () => {
    document.value = null;
});
watch(
    () => props.override,
    (allowed) => {
        if (!allowed) override.value = false;
    },
);
async function loadEvidence() {
    if (!serial.value || loading.value) return;
    const request = ++sequence;
    loading.value = true;
    error.value = "";
    try {
        const data = await rmaApi.handoverHistory(serial.value.id);
        if (sequence === request) choices.value = data;
    } catch (failure) {
        if (sequence === request)
            error.value = resolveRmaError(failure).summary;
    } finally {
        if (sequence === request) loading.value = false;
    }
}
function evidenceLabel(record) {
    return [
        rmaSelectionLabel(record),
        ...(record.supersedes_evidence_id == null
            ? []
            : [
                  `${trans("rma.ui.field.supersedes_evidence_id")}: #${record.supersedes_evidence_id}`,
              ]),
    ].join(" · ");
}
function payload() {
    return {
        order_id: order.value.id,
        classification: classification.value,
        justification: justification.value,
        ...(evidence.value ? { handover_evidence_id: evidence.value.id } : {}),
        ...(override.value
            ? {
                  override_reason: reason.value,
                  override_document_id: document.value.id,
              }
            : {}),
    };
}
</script>
<template>
    <div class="space-y-5">
        <RmaRemoteSelect
            v-model="order"
            :label="trans('rma.ui.order')"
            method="queryOrders"
        />
        <RmaCommandForm
            v-if="assess"
            :payload="payload"
            :send="(p) => rmaApi.assessWarranty(p.order_id, p)"
            :ready="ready"
            v-slot="{ pending }"
        >
            <fieldset :disabled="pending" class="space-y-3">
                <legend class="font-semibold">
                    {{ $t("rma.ui.assessment") }}
                </legend>
                <label class="block"
                    >{{ $t("rma.ui.field.classification")
                    }}<Select
                        v-model="classification"
                        :options="classifications"
                        option-label="label"
                        option-value="value"
                        :aria-label="trans('rma.ui.field.classification')"
                /></label>
                <RmaField
                    v-model="justification"
                    name="justification"
                    multiline
                    required
                />
                <section v-if="documents" class="space-y-3 rounded border p-3">
                    <p>{{ $t("rma.ui.evidence_subject") }}</p>
                    <RmaRemoteSelect
                        v-model="serial"
                        :label="trans('rma.ui.serial')"
                        method="querySerials"
                        :filters="{ context: 'handover_history' }"
                        :disabled="!order"
                    />
                    <Button
                        type="button"
                        :label="trans('rma.ui.load_evidence')"
                        :disabled="!serial || loading"
                        :loading="loading"
                        @click="loadEvidence"
                    />
                    <p v-if="loading" role="status">
                        {{ $t("rma.ui.loading") }}
                    </p>
                    <p v-if="error" role="alert">{{ error }}</p>
                    <RmaRemoteSelect
                        v-model="evidenceDocument"
                        :label="trans('rma.ui.field.evidence_document_id')"
                        method="queryDocuments"
                        :filters="{
                            context: 'assessment',
                            order_id: order?.id,
                        }"
                        :disabled="!order"
                    />
                    <label class="block"
                        >{{ $t("rma.ui.evidence")
                        }}<Select
                            v-model="evidence"
                            :options="matchingEvidence"
                            :disabled="!evidenceDocument"
                            :option-label="evidenceLabel"
                            :aria-label="trans('rma.ui.evidence')"
                            :empty-message="trans('rma.ui.empty')"
                            show-clear
                    /></label>
                    <RmaReadResult
                        v-if="evidence && serial"
                        :ready="true"
                        :context="[serial.id, evidence.id]"
                        label="rma.ui.applicable_rule"
                        :load="
                            () =>
                                rmaApi.applicableRule(
                                    serial.item_id,
                                    evidence.handed_over_at,
                                )
                        "
                    />
                </section>
                <p v-else>{{ $t("rma.ui.pending_without_documents") }}</p>
                <label v-if="props.override" class="flex items-center gap-2"
                    ><Checkbox
                        v-model="override"
                        binary
                        :aria-label="trans('rma.ui.override')"
                    />{{ $t("rma.ui.override") }}</label
                >
                <template v-if="override && props.override">
                    <RmaField
                        v-model="reason"
                        name="override_reason"
                        multiline
                        required
                    />
                    <RmaRemoteSelect
                        v-model="document"
                        :label="trans('rma.ui.field.override_document_id')"
                        method="queryDocuments"
                        :filters="{ context: 'override', order_id: order?.id }"
                        :disabled="!order"
                    />
                </template>
            </fieldset>
        </RmaCommandForm>
        <RmaReadResult
            :ready="!!order"
            :context="order?.id"
            label="rma.ui.assessment_history"
            :load="() => rmaApi.assessmentHistory(order.id)"
        />
    </div>
</template>
