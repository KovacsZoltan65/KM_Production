<script setup>
import { ref, computed, watch } from "vue";
import Button from "primevue/button";
import { trans } from "laravel-vue-i18n";
import { rmaApi } from "@/Utils/rmaApi";
import RmaRemoteSelect from "./RmaRemoteSelect.vue";
import RmaField from "./RmaField.vue";
import RmaCommandForm from "./RmaCommandForm.vue";
const customer = ref(null);
const reporter = ref("");
const email = ref("");
const phone = ref("");
let rowId = 0;
const row = () => ({ key: ++rowId, serial: null, fault: "" });
const members = ref([row()]);
watch(customer, () => {
    for (const member of members.value) member.serial = null;
});
const ready = computed(
    () =>
        !!customer.value &&
        reporter.value.trim() !== "" &&
        members.value.length > 0 &&
        members.value.every((m) => m.serial && m.fault.trim()) &&
        new Set(members.value.map((m) => m.serial.id)).size ===
            members.value.length,
);
function payload() {
    return {
        owner_customer_id: customer.value.id,
        reporter_name: reporter.value,
        reporter_contact: {
            ...(email.value ? { email: email.value } : {}),
            ...(phone.value ? { phone: phone.value } : {}),
        },
        members: members.value.map((m) => ({
            serial_id: m.serial.id,
            serial_number: m.serial.serial_number,
            reported_fault: m.fault,
        })),
    };
}
</script>
<template>
    <RmaCommandForm
        :payload="payload"
        :send="rmaApi.openCase"
        :ready="ready"
        v-slot="{ errors, pending, locked }"
    >
        <fieldset :disabled="pending" class="space-y-4">
            <legend class="font-semibold">
                {{ $t("rma.entry.open_case") }}
            </legend>
            <RmaRemoteSelect
                v-model="customer"
                :label="trans('rma.ui.customer')"
                method="queryCustomers"
                :filters="{ context: 'case_open' }"
            />
            <RmaField
                v-model="reporter"
                name="reporter_name"
                required
                :max="255"
            />
            <div class="grid gap-3 sm:grid-cols-2">
                <RmaField v-model="email" name="email" :max="255" /><RmaField
                    v-model="phone"
                    name="phone"
                    :max="255"
                />
            </div>
            <div
                v-for="(member, index) in members"
                :key="member.key"
                class="space-y-2 rounded border p-3"
                :data-member="member.key"
            >
                <h3>{{ $t("rma.ui.member") }} {{ index + 1 }}</h3>
                <RmaRemoteSelect
                    v-model="member.serial"
                    :label="trans('rma.ui.serial')"
                    method="querySerials"
                    :filters="{
                        context: 'case_open',
                        customer_id: customer?.id,
                    }"
                    :disabled="!customer"
                    :excluded="
                        members
                            .filter((m) => m.key !== member.key && m.serial)
                            .map((m) => m.serial.id)
                    "
                />
                <RmaField
                    v-model="member.fault"
                    name="reported_fault"
                    multiline
                    required
                />
                <p
                    v-for="field in [
                        'serial_id',
                        'serial_number',
                        'reported_fault',
                    ]"
                    :key="field"
                    class="text-red-700"
                    :data-row-error="`members.${index}.${field}`"
                >
                    {{ errors[`members.${index}.${field}`]?.join(" ") }}
                </p>
                <Button
                    type="button"
                    severity="secondary"
                    :disabled="locked || members.length <= 1"
                    :label="trans('rma.ui.remove_member')"
                    @click="members.splice(index, 1)"
                />
            </div>
            <Button
                type="button"
                :label="trans('rma.ui.add_member')"
                :disabled="locked"
                @click="members.push(row())"
            />
        </fieldset>
    </RmaCommandForm>
</template>
