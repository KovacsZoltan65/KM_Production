<script setup>
import { ref } from "vue";
import { trans } from "laravel-vue-i18n";
import { rmaApi } from "@/Utils/rmaApi";
import RmaRemoteSelect from "./RmaRemoteSelect.vue";
import RmaReadResult from "./RmaReadResult.vue";
defineProps({ kind: { type: String, required: true } });
const selected = ref(null);
</script>
<template>
    <div class="space-y-4">
        <RmaRemoteSelect
            v-model="selected"
            :label="trans(kind === 'case' ? 'rma.ui.case' : 'rma.ui.order')"
            :method="kind === 'case' ? 'queryCases' : 'queryOrders'"
        />
        <RmaReadResult
            :ready="!!selected"
            :context="[kind, selected?.id]"
            :load="
                () =>
                    kind === 'case'
                        ? rmaApi.readCase(selected.id)
                        : rmaApi.readOrder(selected.id)
            "
        />
        <RmaReadResult
            :ready="!!selected"
            :context="[kind, selected?.id]"
            label="rma.ui.history"
            :load="
                () =>
                    kind === 'case'
                        ? rmaApi.readCaseHistory(selected.id)
                        : rmaApi.readOrderHistory(selected.id)
            "
        />
    </div>
</template>
