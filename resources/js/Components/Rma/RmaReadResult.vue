<script setup>
import { ref, watch, onBeforeUnmount } from "vue";
import Button from "primevue/button";
import { trans } from "laravel-vue-i18n";
import { resolveRmaError } from "@/Utils/rmaRequestError";
import RmaRecords from "./RmaRecords.vue";
const props = defineProps({
    load: { type: Function, required: true },
    context: { default: null },
    ready: Boolean,
    label: { type: String, default: "rma.ui.load" },
});
const loading = ref(false);
const error = ref(null);
const value = ref(null);
const loaded = ref(false);
let sequence = 0;
function clear() {
    sequence++;
    loading.value = false;
    error.value = null;
    value.value = null;
    loaded.value = false;
}
watch(() => JSON.stringify(props.context), clear);
onBeforeUnmount(clear);
async function load() {
    if (!props.ready || loading.value) return;
    const request = ++sequence;
    loading.value = true;
    error.value = null;
    value.value = null;
    loaded.value = false;
    try {
        const data = await props.load();
        if (sequence === request) {
            value.value = data;
            loaded.value = true;
        }
    } catch (failure) {
        if (sequence === request) error.value = resolveRmaError(failure);
    } finally {
        if (sequence === request) loading.value = false;
    }
}
</script>
<template>
    <div class="space-y-3" :aria-busy="loading">
        <Button
            type="button"
            :label="trans(label)"
            :disabled="!ready || loading"
            :loading="loading"
            @click="load"
        />
        <p v-if="loading" role="status">{{ $t("rma.ui.loading") }}</p>
        <div v-if="error" role="alert">
            <p>{{ error.summary }}</p>
            <p v-for="(messages, field) in error.fieldErrors" :key="field">
                {{ $t(`rma.ui.field.${field}`) }}: {{ messages.join(" ") }}
            </p>
        </div>
        <RmaRecords v-if="loaded" :value="value" />
    </div>
</template>
