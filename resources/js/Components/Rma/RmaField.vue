<script setup>
import { useId } from "vue";
import InputText from "primevue/inputtext";
import Textarea from "primevue/textarea";
const props = defineProps({
    name: { type: String, required: true },
    multiline: Boolean,
    timestamp: Boolean,
    required: Boolean,
    numeric: Boolean,
    max: { type: Number, default: undefined },
});
const model = defineModel({ default: "" });
const id = useId();
</script>
<template>
    <div class="space-y-1">
        <label :for="id" class="block text-sm font-medium">{{
            $t(`rma.ui.field.${props.name}`)
        }}</label>
        <Textarea
            v-if="multiline"
            :id="id"
            v-model="model"
            :required="required"
            :maxlength="max"
            class="w-full"
        />
        <InputText
            v-else
            :id="id"
            v-model="model"
            :type="numeric ? 'number' : 'text'"
            :min="numeric ? 1 : undefined"
            :max="numeric ? 4294967295 : undefined"
            :step="numeric ? 1 : undefined"
            :required="required"
            :maxlength="max"
            :aria-describedby="timestamp ? `${id}-hint` : undefined"
            class="w-full"
        />
        <p v-if="timestamp" :id="`${id}-hint`" class="text-sm text-slate-600">
            {{ $t("rma.ui.timestamp_hint") }}
        </p>
    </div>
</template>
