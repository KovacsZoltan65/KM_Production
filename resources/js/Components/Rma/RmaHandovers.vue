<script setup>
import { ref, watch } from "vue";
import Checkbox from "primevue/checkbox";
import { trans } from "laravel-vue-i18n";
import { rmaApi } from "@/Utils/rmaApi";
import RmaRemoteSelect from "./RmaRemoteSelect.vue";
import RmaField from "./RmaField.vue";
import RmaCommandForm from "./RmaCommandForm.vue";
import RmaReadResult from "./RmaReadResult.vue";
defineProps({ record: Boolean, history: Boolean });
const serial = ref(null);
const customer = ref(null);
const document = ref(null);
const correction = ref(false);
const predecessor = ref(null);
const at = ref("");
const reference = ref("");
const historySerial = ref(null);
watch(correction, () => {
    serial.value = null;
    predecessor.value = null;
    document.value = null;
});
watch(serial, () => {
    predecessor.value = null;
    document.value = null;
});
watch(predecessor, () => {
    document.value = null;
});
function payload() {
    return {
        serial_id: serial.value.id,
        recipient_customer_id: customer.value.id,
        handed_over_at: at.value,
        handover_reference: reference.value,
        evidence_document_id: document.value.id,
        ...(correction.value
            ? { supersedes_evidence_id: predecessor.value.id }
            : {}),
    };
}
</script>
<template>
    <div class="space-y-8">
        <RmaCommandForm
            v-if="record"
            :payload="payload"
            :send="(p) => rmaApi.recordHandover(p.serial_id, p)"
            :ready="
                !!serial &&
                !!customer &&
                !!document &&
                !!at &&
                !!reference &&
                (!correction || !!predecessor)
            "
            v-slot="{ pending }"
        >
            <fieldset :disabled="pending" class="space-y-3">
                <legend class="font-semibold">
                    {{ $t("rma.ui.handover") }}
                </legend>
                <label class="flex items-center gap-2"
                    ><Checkbox
                        v-model="correction"
                        binary
                        :aria-label="trans('rma.ui.correction')"
                    />{{ $t("rma.ui.correction") }}</label
                >
                <RmaRemoteSelect
                    v-model="serial"
                    :label="trans('rma.ui.serial')"
                    method="querySerials"
                    :filters="{
                        context: correction
                            ? 'handover_correct'
                            : 'handover_record',
                    }"
                />
                <RmaRemoteSelect
                    v-if="correction"
                    v-model="predecessor"
                    :label="trans('rma.ui.predecessor')"
                    method="queryCorrections"
                    :filters="{ serial_id: serial?.id }"
                    :disabled="!serial"
                />
                <RmaRemoteSelect
                    v-model="customer"
                    :label="trans('rma.ui.customer')"
                    method="queryCustomers"
                    :filters="{ context: 'handover_record' }"
                />
                <RmaRemoteSelect
                    v-model="document"
                    :label="trans('rma.ui.document')"
                    method="queryDocuments"
                    :filters="{
                        context: correction
                            ? 'handover_correct'
                            : 'handover_record',
                        serial_id: serial?.id,
                        ...(correction ? { evidence_id: predecessor?.id } : {}),
                    }"
                    :disabled="!serial || (correction && !predecessor)"
                />
                <RmaField
                    v-model="at"
                    name="handed_over_at"
                    timestamp
                    required
                />
                <RmaField
                    v-model="reference"
                    name="handover_reference"
                    :max="128"
                    required
                />
                <p class="text-sm">{{ $t("rma.ui.advisory") }}</p>
            </fieldset>
        </RmaCommandForm>
        <section v-if="history" class="space-y-3">
            <h3 class="font-semibold">{{ $t("rma.ui.handover_history") }}</h3>
            <RmaRemoteSelect
                v-model="historySerial"
                :label="trans('rma.ui.serial')"
                method="querySerials"
                :filters="{ context: 'handover_history' }"
            />
            <RmaReadResult
                :ready="!!historySerial"
                :context="historySerial?.id"
                label="rma.ui.history"
                :load="() => rmaApi.handoverHistory(historySerial.id)"
            />
        </section>
    </div>
</template>
