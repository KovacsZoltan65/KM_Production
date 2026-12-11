<script setup>
import { ref, watch, onBeforeUnmount, useId } from "vue";
import { trans } from "laravel-vue-i18n";
import Button from "primevue/button";
import InputText from "primevue/inputtext";
import Select from "primevue/select";
import { rmaApi } from "@/Utils/rmaApi";
import { resolveRmaError } from "@/Utils/rmaRequestError";
import { rmaSelectionLabel } from "@/Utils/rmaUi";

const props = defineProps({
    label: { type: String, required: true },
    method: { type: String, required: true },
    filters: { type: Object, default: () => ({}) },
    disabled: Boolean,
    excluded: { type: Array, default: () => [] },
});
const model = defineModel({ default: null });
const id = useId();
const search = ref("");
const size = ref(10);
const page = ref(1);
const result = ref(null);
const loading = ref(false);
const error = ref("");
let sequence = 0;
let timer;
function invalidate() {
    clearTimeout(timer);
    sequence++;
    loading.value = false;
    result.value = null;
    error.value = "";
}
async function load(next = 1) {
    clearTimeout(timer);
    const request = ++sequence;
    page.value = next;
    error.value = "";
    result.value = null;
    if (props.disabled || search.value === "") {
        loading.value = false;
        return;
    }
    loading.value = true;
    try {
        const data = await rmaApi[props.method]({
            ...props.filters,
            search: search.value,
            page: next,
            per_page: size.value,
        });
        if (sequence === request) result.value = data;
    } catch (failure) {
        if (sequence === request)
            error.value = resolveRmaError(failure).summary;
    } finally {
        if (sequence === request) loading.value = false;
    }
}
watch(search, () => {
    invalidate();
    timer = setTimeout(() => load(), 300);
});
watch(size, () => load());
watch(
    () => JSON.stringify([props.method, props.filters, props.disabled]),
    () => {
        invalidate();
        search.value = "";
        model.value = null;
    },
);
onBeforeUnmount(invalidate);
</script>
<template>
    <div class="space-y-2" :aria-busy="loading">
        <label :for="id" class="block text-sm font-medium">{{ label }}</label>
        <div class="flex flex-wrap gap-2">
            <InputText
                :id="id"
                v-model="search"
                :disabled="disabled"
                :maxlength="128"
                :placeholder="trans('rma.ui.prefix')"
                @keydown.enter.prevent="load()"
            />
            <Button
                type="button"
                :label="trans('rma.ui.search')"
                :disabled="disabled || !search"
                @click="load()"
            />
            <Select
                v-model="size"
                :options="[10, 25, 50, 100]"
                :aria-label="trans('rma.ui.page_size')"
                :disabled="disabled"
            />
        </div>
        <p v-if="model" class="rounded bg-slate-100 p-2 text-sm" data-selected>
            {{ $t("rma.ui.selected") }}: {{ rmaSelectionLabel(model) }}
            <Button
                type="button"
                severity="secondary"
                :label="trans('rma.ui.clear')"
                @click="model = null"
            />
        </p>
        <p v-if="loading" role="status">{{ $t("rma.ui.loading") }}</p>
        <p v-if="error" role="alert">{{ error }}</p>
        <p v-if="result && result.data.length === 0" role="status">
            {{ $t("rma.ui.empty") }}
        </p>
        <ul v-if="result" class="space-y-1" :aria-label="label">
            <li v-for="record in result.data" :key="record.id">
                <Button
                    type="button"
                    severity="secondary"
                    :label="rmaSelectionLabel(record)"
                    :disabled="excluded.includes(record.id)"
                    @click="model = record"
                />
            </li>
        </ul>
        <div v-if="result" class="flex items-center gap-3">
            <Button
                type="button"
                :label="trans('rma.ui.previous')"
                :disabled="page <= 1"
                @click="load(page - 1)"
            />
            <span
                >{{ page }} / {{ result.last_page }} ({{ result.total }})</span
            >
            <Button
                type="button"
                :label="trans('rma.ui.next')"
                :disabled="page >= result.last_page || page >= 1000"
                @click="load(page + 1)"
            />
        </div>
    </div>
</template>
