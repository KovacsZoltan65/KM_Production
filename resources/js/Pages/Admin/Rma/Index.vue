<script setup>
import AdminLayout from "@/Layouts/AdminLayout.vue";
import { Head } from "@inertiajs/vue3";
import { trans } from "laravel-vue-i18n";
import { usePage } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import Button from "primevue/button";
import { rmaCapabilities } from "@/Utils/rmaUi";
import RmaCaseForm from "@/Components/Rma/RmaCaseForm.vue";
import RmaDetail from "@/Components/Rma/RmaDetail.vue";
import RmaRules from "@/Components/Rma/RmaRules.vue";
import RmaHandovers from "@/Components/Rma/RmaHandovers.vue";
import RmaAssessments from "@/Components/Rma/RmaAssessments.vue";

defineProps({ capabilities: { type: Object, required: true } });

const page = usePage();
const access = computed(() => rmaCapabilities(page.props.auth));
const active = ref("");
const areas = computed(() =>
    [
        {
            key: "create",
            label: "rma.entry.open_case",
            allowed: access.value.create,
        },
        {
            key: "cases",
            label: "rma.entry.view_cases",
            allowed: access.value.cases,
        },
        {
            key: "orders",
            label: "rma.ui.order",
            allowed: access.value.orders,
        },
        {
            key: "rules",
            label: "rma.ui.rules",
            allowed: access.value.publish || access.value.orders,
        },
        {
            key: "handovers",
            label: "rma.ui.handovers",
            allowed: access.value.handover || access.value.handoverHistory,
        },
        {
            key: "assessments",
            label: "rma.ui.assessments",
            allowed: access.value.assessmentHistory,
        },
    ].filter((area) => area.allowed),
);
</script>

<template>
    <Head :title="trans('rma.entry.title')" />
    <AdminLayout>
        <section class="space-y-6" aria-labelledby="rma-heading">
            <div>
                <h1
                    id="rma-heading"
                    class="text-2xl font-semibold text-slate-900"
                >
                    {{ $t("rma.entry.heading") }}
                </h1>
                <p class="mt-2 text-sm text-slate-600">
                    {{ $t("rma.entry.description") }}
                </p>
            </div>
            <div
                class="rounded-lg border border-slate-200 bg-white p-5 space-y-4"
            >
                <nav
                    class="flex flex-wrap gap-2"
                    :aria-label="trans('rma.entry.areas')"
                >
                    <Button
                        v-for="area in areas"
                        :key="area.key"
                        type="button"
                        :label="trans(area.label)"
                        :aria-pressed="active === area.key"
                        :severity="
                            active === area.key ? 'primary' : 'secondary'
                        "
                        @click="active = area.key"
                    />
                </nav>
                <p v-if="!areas.length">{{ $t("rma.ui.no_access") }}</p>
                <p class="mt-2 text-sm text-slate-600">
                    {{ $t("rma.entry.employee") }}
                </p>
                <RmaCaseForm
                    v-if="access.create"
                    v-show="active === 'create'"
                />
                <RmaDetail
                    v-if="access.cases"
                    v-show="active === 'cases'"
                    kind="case"
                />
                <RmaDetail
                    v-if="access.orders"
                    v-show="active === 'orders'"
                    kind="order"
                />
                <RmaRules
                    v-if="access.publish || access.orders"
                    v-show="active === 'rules'"
                    :publish="access.publish"
                    :read="access.orders"
                />
                <RmaHandovers
                    v-if="access.handover || access.handoverHistory"
                    v-show="active === 'handovers'"
                    :record="access.handover"
                    :history="access.handoverHistory"
                />
                <RmaAssessments
                    v-if="access.assessmentHistory"
                    v-show="active === 'assessments'"
                    :assess="access.assess"
                    :override="access.override"
                    :documents="access.documents"
                />
            </div>
        </section>
    </AdminLayout>
</template>
