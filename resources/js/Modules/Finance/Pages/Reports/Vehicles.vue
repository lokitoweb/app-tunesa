<script setup>
import { computed } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import { money } from '@/Modules/Core/format';

const props = defineProps({
    lines: { type: Array, required: true },
    excluded: { type: Array, required: true },
    concepts: { type: Array, required: true },
    by_plate: { type: Array, required: true },
    totals: { type: Object, required: true },
    plates: { type: Array, required: true },
    filters: { type: Object, required: true },
});

const fmt = (iso) => iso.split('-').reverse().join('/');
const go = (params) => router.get('/finance-reports/vehicles', { month: props.filters.month, plate: props.filters.plate || undefined, ...params }, { preserveState: true, replace: true });
const exportUrl = computed(() => `/finance-reports/cost_center?${new URLSearchParams({ from: props.filters.from, to: props.filters.to, plate: props.filters.plate || '' })}`);
// Con una placa, en qué gastó; sin placa, cuánto gastó cada una
const summary = computed(() => (props.filters.plate ? props.concepts : props.by_plate));
const total = computed(() => (Object.keys(props.totals).length ? props.totals : { PEN: 0 }));
</script>

<template>
    <AppLayout title="Gasto por vehículo">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Gasto por vehículo</h1>
                <p class="page-subtitle">Almacén, requerimientos, combustible y caja chica de cada placa en el mes.</p>
            </div>
            <div class="page-actions">
                <Link href="/finance-reports" class="btn btn-light border"><i class="bi bi-arrow-left me-1"></i>Reportes</Link>
                <a :href="exportUrl" class="btn btn-light border"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Exportar a Excel</a>
            </div>
        </header>

        <section class="surface mb-3">
            <div class="filter-row border-0">
                <select class="form-select w-auto" :value="filters.plate || ''" aria-label="Placa" @change="go({ plate: $event.target.value || undefined })">
                    <option value="">Todas las placas</option>
                    <option v-for="p in plates" :key="p" :value="p">{{ p }}</option>
                </select>
                <input type="month" class="form-control w-auto" :value="filters.month" aria-label="Mes" @change="go({ month: $event.target.value })" />
                <div class="ms-auto text-end">
                    <div class="dash-kpi-label">Gasto total {{ filters.plate || '' }}</div>
                    <div v-for="(t, c) in total" :key="c" class="cell-amount fs-5">{{ money(t, c) }}</div>
                </div>
            </div>
        </section>

        <section v-if="summary.length" class="surface mb-3">
            <div class="table-responsive">
                <table class="table data-table align-middle mb-0">
                    <thead><tr><th>{{ filters.plate ? 'Concepto' : 'Placa' }}</th><th class="text-end">Gastos</th><th class="text-end">Total</th></tr></thead>
                    <tbody>
                        <tr v-for="s in summary" :key="s.name + s.currency">
                            <td><span v-if="filters.plate" class="fw-medium">{{ s.name }}</span><button v-else type="button" class="btn btn-link p-0 fw-medium font-monospace" @click="go({ plate: s.name })">{{ s.name }}</button></td>
                            <td class="text-end">{{ s.count }}</td>
                            <td class="text-end text-nowrap"><span class="cell-amount">{{ money(s.total, s.currency) }}</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="surface">
            <div class="table-responsive">
                <table class="table data-table table-cards align-middle mb-0">
                    <thead><tr><th>Fecha</th><th v-if="!filters.plate">Placa</th><th>Concepto</th><th>Origen</th><th class="text-end">Monto</th></tr></thead>
                    <tbody>
                        <tr v-for="(l, i) in lines" :key="i">
                            <td data-label="Fecha" class="text-nowrap tabular">{{ fmt(l.date) }}</td>
                            <td v-if="!filters.plate" data-label="Placa" class="font-monospace">{{ l.plate }}</td>
                            <td data-label="Concepto" class="cell-main"><div class="min-w-0"><div class="cell-title fw-medium">{{ l.concept }}</div><div class="cell-sub">{{ l.detail }}</div></div></td>
                            <td data-label="Origen">{{ l.source }}<div v-if="l.document" class="cell-sub font-monospace">{{ l.document }}</div></td>
                            <td data-label="Monto" class="text-end text-nowrap"><span class="cell-amount">{{ money(l.amount, l.currency) }}</span></td>
                        </tr>
                        <tr v-if="!lines.length" class="row-empty">
                            <td colspan="5">
                                <div class="dash-empty">
                                    <span class="dash-empty-icon"><i class="bi bi-bus-front"></i></span>
                                    <p class="dash-empty-title">Sin gastos en este mes</p>
                                    <p class="dash-empty-text">Aparecen los requerimientos, salidas de almacén, combustible y caja chica registrados con su placa.</p>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <details v-if="excluded.length" class="surface surface-pad mt-3">
            <summary class="fw-semibold">No sumado para no contar dos veces ({{ excluded.length }})</summary>
            <ul class="small mb-0 mt-2 ps-3">
                <li v-for="(l, i) in excluded" :key="i">{{ fmt(l.date) }} · {{ l.plate }} · {{ l.concept }} · {{ l.source }} {{ l.document }} · {{ money(l.amount, l.currency) }}: {{ l.reason }}.</li>
            </ul>
        </details>
    </AppLayout>
</template>
