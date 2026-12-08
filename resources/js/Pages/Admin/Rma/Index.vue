<script setup>
import AdminLayout from "@/Layouts/AdminLayout.vue";
import { Head } from "@inertiajs/vue3";
import { trans } from "laravel-vue-i18n";

defineProps({ capabilities: { type: Object, required: true } });

const areas = {
    viewCases: "rma.entry.view_cases",
    openCase: "rma.entry.open_case",
    viewOrders: "rma.entry.view_orders",
    warranty: "rma.entry.warranty",
};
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
            <div class="rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="font-semibold">{{ $t("rma.entry.areas") }}</h2>
                <ul
                    class="mt-3 list-disc space-y-2 pl-5 text-sm text-slate-700"
                >
                    <template
                        v-for="(label, capability) in areas"
                        :key="capability"
                    >
                        <li v-if="capabilities[capability] === true">
                            {{ $t(label) }}
                        </li>
                    </template>
                </ul>
                <p class="mt-4 text-sm text-slate-600">
                    {{ $t("rma.entry.availability") }}
                </p>
                <p class="mt-2 text-sm text-slate-600">
                    {{ $t("rma.entry.employee") }}
                </p>
            </div>
        </section>
    </AdminLayout>
</template>
