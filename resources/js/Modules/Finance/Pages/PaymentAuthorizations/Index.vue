<script setup>
import { ref, computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import { useConfirm } from '@/Modules/Core/Composables/useConfirm';
import { money } from '@/Modules/Core/format';

const props = defineProps({
    payments: { type: Array, required: true },
    total: { type: Number, default: 0 },
});

const { ask } = useConfirm();
const day = (iso) => (iso ? iso.split('-').reverse().join('/') : '—');
const company = ref('');
const companies = computed(() => [...new Map(props.payments.map((p) => [p.company_id, p.company])).entries()]);
const visible = computed(() => props.payments.filter((p) => !company.value || p.company_id === Number(company.value)));

const form = useForm({ ids: [] });
// Lo que ya no está en la lista (autorizado, o de otra empresa al filtrar) no queda marcado
watch(visible, (rows) => { form.ids = form.ids.filter((id) => rows.some((p) => p.id === id)); });
const all = computed({
    get: () => visible.value.length > 0 && form.ids.length === visible.value.length,
    set: (on) => { form.ids = on ? visible.value.map((p) => p.id) : []; },
});
// Soles y dólares no se suman entre sí
const sum = (rows) => Object.entries(rows.reduce((t, p) => ({ ...t, [p.currency]: (t[p.currency] || 0) + p.amount }), {})).map(([c, v]) => money(v, c)).join(' + ');
const marked = computed(() => visible.value.filter((p) => form.ids.includes(p.id)));

async function authorize(rows) {
    const ok = await ask({
        title: rows.length === 1 ? '¿Autorizar este pago?' : `¿Autorizar ${rows.length} pagos?`,
        message: rows.length === 1 ? `${sum(rows)} a ${rows[0].supplier?.name || 'el beneficiario'} · ${rows[0].company}` : `Suman ${sum(rows)}. Tesorería ya podrá pagarlos.`,
        confirmText: 'Sí, autorizar',
        icon: 'bi bi-patch-check',
    });
    if (ok) form.transform(() => ({ ids: rows.map((p) => p.id) })).post('/payment-authorizations', { preserveScroll: true });
}
</script>

<template>
    <AppLayout title="Autorizar pagos">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Autorizar pagos</h1>
                <p class="page-subtitle">Lo que Tesorería programó y espera tu autorización, de todas las empresas donde autorizas. Es la misma lista de la app.</p>
            </div>
            <div class="page-actions">
                <button type="button" class="btn btn-primary" :disabled="!marked.length || form.processing" @click="authorize(marked)">
                    <span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span><i v-else class="bi bi-patch-check me-1"></i>Autorizar{{ marked.length ? ` ${marked.length} · ${sum(marked)}` : '' }}
                </button>
            </div>
        </header>

        <section class="surface">
            <div v-if="companies.length > 1" class="surface-toolbar">
                <select v-model="company" class="form-select w-auto" aria-label="Empresa">
                    <option value="">Todas las empresas</option>
                    <option v-for="[id, name] in companies" :key="id" :value="id">{{ name }}</option>
                </select>
            </div>
            <div v-if="form.hasErrors" class="alert alert-danger small m-2 py-2">{{ Object.values(form.errors)[0] }}</div>
            <div class="table-responsive">
                <table class="table data-table table-cards align-middle mb-0">
                    <thead><tr>
                        <th style="width: 40px"><input v-model="all" type="checkbox" class="form-check-input" aria-label="Marcar todos" :disabled="!visible.length" /></th>
                        <th>Beneficiario</th><th>Empresa</th><th>Orden</th><th>Fechas</th><th class="text-end">Monto</th><th class="text-end"><span class="visually-hidden">Acciones</span></th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="p in visible" :key="p.id">
                            <td data-label="Marcar"><input v-model="form.ids" type="checkbox" class="form-check-input" :value="p.id" :aria-label="`Marcar ${p.order}`" /></td>
                            <td data-label="Beneficiario" class="cell-main"><div class="min-w-0"><div class="cell-title">{{ p.supplier?.name || 'Beneficiario' }}</div><div class="cell-sub">{{ p.detail }}</div></div></td>
                            <td data-label="Empresa">{{ p.company }}</td>
                            <td data-label="Orden">{{ p.order || p.requisition }}<div class="cell-sub">Cuota {{ p.installment }} de {{ p.of || 1 }}<template v-if="p.invoice"> · Factura {{ p.invoice }}</template></div></td>
                            <td data-label="Fechas" class="text-nowrap">Se paga {{ day(p.scheduled_for) }}<div class="cell-sub">Vence {{ day(p.due_date) }}</div></td>
                            <td data-label="Monto" class="text-end text-nowrap"><span class="cell-amount">{{ money(p.amount, p.currency) }}</span></td>
                            <td class="cell-actions"><button type="button" class="btn btn-sm btn-light border" :disabled="form.processing" @click="authorize([p])">Autorizar</button></td>
                        </tr>
                        <tr v-if="!visible.length" class="row-empty">
                            <td colspan="7"><div class="dash-empty">
                                <span class="dash-empty-icon"><i class="bi bi-patch-check"></i></span>
                                <p class="dash-empty-title">No hay pagos por autorizar</p>
                                <p class="dash-empty-text">Cuando Tesorería programe un pago aparecerá aquí y en la app.</p>
                            </div></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <footer v-if="total > payments.length" class="surface-foot"><span class="small text-body-secondary">Se muestran los {{ payments.length }} más próximos de {{ total }}.</span></footer>
        </section>
    </AppLayout>
</template>
