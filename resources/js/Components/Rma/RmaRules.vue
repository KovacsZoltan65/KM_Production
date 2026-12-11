<script setup>
import { ref, computed } from "vue";
import Select from "primevue/select";
import { trans } from "laravel-vue-i18n";
import { rmaApi } from "@/Utils/rmaApi";
import RmaRemoteSelect from "./RmaRemoteSelect.vue";
import RmaField from "./RmaField.vue";
import RmaCommandForm from "./RmaCommandForm.vue";
import RmaReadResult from "./RmaReadResult.vue";
defineProps({ publish: Boolean, read: Boolean });
const item = ref(null);
const effective = ref("");
const duration = ref("");
const unit = ref("month");
const reference = ref("");
const readItem = ref(null);
const at = ref("");
const units = computed(() =>
    ["day", "month", "year"].map((value) => ({
        value,
        label: trans(`rma.ui.value.${value}`),
    })),
);
function payload() {
    return {
        item_id: item.value.id,
        effective_from: effective.value,
        duration_value: duration.value,
        duration_unit: unit.value,
        rule_reference: reference.value,
    };
}
</script>
<template>
    <div class="space-y-8">
        <RmaCommandForm
            v-if="publish"
            :payload="payload"
            :send="rmaApi.publishRule"
            :ready="!!item && !!effective && !!duration && !!reference"
            v-slot="{ pending }"
        >
            <fieldset :disabled="pending" class="space-y-3">
                <legend class="font-semibold">
                    {{ $t("rma.ui.publish_rule") }}
                </legend>
                <RmaRemoteSelect
                    v-model="item"
                    :label="trans('rma.ui.item')"
                    method="queryItems"
                    :filters="{ context: 'rule_publish' }"
                />
                <RmaField
                    v-model="effective"
                    name="effective_from"
                    timestamp
                    required
                />
                <RmaField
                    v-model="duration"
                    name="duration_value"
                    numeric
                    required
                />
                <label class="block"
                    >{{ $t("rma.ui.field.duration_unit")
                    }}<Select
                        v-model="unit"
                        :options="units"
                        option-label="label"
                        option-value="value"
                        :aria-label="trans('rma.ui.field.duration_unit')"
                /></label>
                <RmaField
                    v-model="reference"
                    name="rule_reference"
                    multiline
                    required
                />
            </fieldset>
        </RmaCommandForm>
        <section v-if="read" class="space-y-3">
            <h3 class="font-semibold">{{ $t("rma.ui.applicable_rule") }}</h3>
            <RmaRemoteSelect
                v-model="readItem"
                :label="trans('rma.ui.item')"
                method="queryItems"
                :filters="{ context: 'rule_read' }"
            />
            <RmaField v-model="at" name="at" timestamp required />
            <RmaReadResult
                :ready="!!readItem && !!at"
                :context="[readItem?.id, at]"
                :load="() => rmaApi.applicableRule(readItem.id, at)"
            />
        </section>
    </div>
</template>
