<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from "vue";
import { router } from "@inertiajs/vue3";
import { trans } from "laravel-vue-i18n";
import Button from "primevue/button";
import { createRmaCommand } from "@/Utils/rmaCommand";
import { resolveRmaError } from "@/Utils/rmaRequestError";
import RmaRecords from "./RmaRecords.vue";
const props = defineProps({
    payload: { type: Function, required: true },
    send: { type: Function, required: true },
    ready: Boolean,
});
const pending = ref(false);
const command = ref(null);
const error = ref(null);
const result = ref(null);
const uncertain = ref(false);
const confirmDiscard = ref(false);
const locked = computed(() => pending.value || command.value !== null);
async function execute() {
    if (pending.value || !command.value) return;
    pending.value = true;
    error.value = null;
    try {
        result.value = await props.send(command.value.payload);
        uncertain.value = false;
    } catch (failure) {
        error.value = resolveRmaError(failure);
        uncertain.value ||= !error.value.status || error.value.status >= 500;
    } finally {
        pending.value = false;
    }
}
function submit() {
    if (locked.value || !props.ready) return;
    try {
        command.value = createRmaCommand(props.payload());
        result.value = null;
        execute();
    } catch (failure) {
        error.value = resolveRmaError(failure);
    }
}
function reset() {
    if (pending.value) return;
    command.value = null;
    error.value = null;
    result.value = null;
    uncertain.value = false;
    confirmDiscard.value = false;
}
function discard() {
    if (uncertain.value) confirmDiscard.value = true;
    else reset();
}
function beforeUnload(event) {
    if (pending.value || uncertain.value) {
        event.preventDefault();
        event.returnValue = "";
    }
}
let removeNavigation;
onMounted(() => {
    window.addEventListener("beforeunload", beforeUnload);
    removeNavigation = router.on("before", (event) => {
        if (
            pending.value ||
            (uncertain.value &&
                !window.confirm(trans("rma.ui.discard_warning")))
        )
            event.preventDefault();
    });
});
onBeforeUnmount(() => {
    window.removeEventListener("beforeunload", beforeUnload);
    removeNavigation?.();
});
</script>
<template>
    <form class="space-y-4" @submit.prevent="submit">
        <slot
            :errors="error?.fieldErrors ?? {}"
            :pending="pending"
            :locked="locked"
        />
        <div
            v-if="error"
            role="alert"
            class="space-y-2 rounded border border-red-300 p-3"
        >
            <p>{{ error.summary }}</p>
            <ul>
                <li
                    v-for="(messages, field) in error.fieldErrors"
                    :key="field"
                    :data-field-error="field"
                >
                    <strong
                        >{{
                            $t(
                                `rma.ui.field.${field.replace(/^members\.\d+\./, "")}`,
                            )
                        }}
                        ({{ field }}):</strong
                    >
                    {{ messages.join(" ") }}
                </li>
            </ul>
        </div>
        <p v-if="uncertain" role="alert">{{ $t("rma.ui.uncertain") }}</p>
        <div
            v-if="confirmDiscard"
            role="alert"
            class="rounded border border-amber-400 p-3"
        >
            <p>{{ $t("rma.ui.discard_warning") }}</p>
            <Button
                type="button"
                :label="trans('rma.ui.confirm_discard')"
                @click="reset"
            />
            <Button
                type="button"
                severity="secondary"
                :label="trans('rma.ui.cancel')"
                @click="confirmDiscard = false"
            />
        </div>
        <div class="flex flex-wrap gap-2">
            <Button
                type="submit"
                :label="trans('rma.ui.submit')"
                :loading="pending"
                :disabled="locked || !ready"
            />
            <Button
                v-if="command && !result"
                type="button"
                :label="trans('rma.ui.retry')"
                :disabled="pending"
                @click="execute"
            />
            <Button
                v-if="command"
                type="button"
                severity="secondary"
                :label="trans(result ? 'rma.ui.new_command' : 'rma.ui.abandon')"
                :disabled="pending"
                @click="discard"
            />
        </div>
        <p class="text-sm text-slate-600">{{ $t("rma.ui.memory_only") }}</p>
        <template v-if="result"
            ><p role="status">{{ $t("rma.ui.success") }}</p>
            <RmaRecords :value="result"
        /></template>
    </form>
</template>
