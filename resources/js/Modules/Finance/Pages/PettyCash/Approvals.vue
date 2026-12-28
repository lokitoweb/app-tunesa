<script setup>
import { ref } from 'vue';
import axios from 'axios';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import AppModal from '@/Modules/Core/Components/AppModal.vue';
import Pagination from '@/Modules/Core/Components/Pagination.vue';
import { useConfirm } from '@/Modules/Core/Composables/useConfirm';
import { money } from '@/Modules/Core/format';

defineProps({
    batches: { type: Object, required: true },
    status: { type: String, default: null },
    statuses: { type: Object, required: true },
    can: { type: Object, default: () => ({}) },
    approvers: { type: Array, default: () => [] },
    departments: { type: Array, default: () => [] },
    users: { type: Array, default: () => [] },
});

const { ask } = useConfirm();
const TONE = { pending: 'tone-amber', authorized: 'tone-emerald', rejected: 'tone-rose' };
const filter = (status) => router.get('/petty-cash-approvals', { status: status || undefined }, { preserveState: true, replace: true });

// Revisar: los movimientos de la importación antes de autorizar o rechazar
const open = ref(null);
const loading = ref(null);
const loadError = ref('');
const review = useForm({ decision: '', reason: '', count: 0, total: 0 });
async function show(b) {
    loading.value = b.id;
    loadError.value = '';
    try {
        const { data } = await axios.get(`/petty-cash-approvals/${b.id}`);
        review.reset();
        review.clearErrors();
        open.value = data;
    } catch (e) {
        loadError.value = e.response?.data?.message || 'No se pudo abrir la importación.';
    } finally {
        loading.value = null;
    }
}
function decide(decision) {
    Object.assign(review, { decision, count: open.value.count, total: open.value.total });
    review.post(`/petty-cash-approvals/${open.value.id}/review`, { preserveScroll: true, onSuccess: () => (open.value = null) });
}

// Responsables por área
const showApprovers = ref(false);
const approver = useForm({ user_id: '', department_id: '' });
const add = () => approver.post('/petty-cash-approvals/approvers', { preserveScroll: true, onSuccess: () => approver.reset() });
async function remove(a) {
    const ok = await ask({ title: '¿Quitar responsable?', message: `${a.name} · ${a.department || 'Todas las áreas'}`, confirmText: 'Sí, quitar', variant: 'danger', icon: 'bi bi-person-dash' });
    if (ok) router.delete(`/petty-cash-approvals/approvers/${a.id}`, { preserveScroll: true });
}
</script>

<template>
    <AppLayout title="Autorizar caja chica">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Autorizar caja chica</h1>
                <p class="page-subtitle">Cada importación espera al responsable de su área. Lo pendiente o rechazado no suma en saldos ni reportes.</p>
            </div>
            <div class="page-actions">
                <Link v-if="can.petty_cash" href="/petty-cash" class="btn btn-light border"><i class="bi bi-wallet2 me-1"></i>Caja chica</Link>
                <button v-if="can.configure" type="button" class="btn btn-primary" @click="showApprovers = true"><i class="bi bi-person-check me-1"></i>Responsables</button>
            </div>
        </header>

        <section class="surface">
            <div class="surface-toolbar">
                <div class="seg-tabs" role="tablist" aria-label="Estado">
                    <button type="button" role="tab" class="seg-tab" :class="{ 'is-active': !status }" :aria-selected="!status" @click="filter(null)">Todas</button>
                    <button v-for="(label, key) in statuses" :key="key" type="button" role="tab" class="seg-tab" :class="{ 'is-active': status === key }" :aria-selected="status === key" @click="filter(key)">{{ label }}</button>
                </div>
            </div>
            <div v-if="loadError" class="alert alert-danger small m-2 py-2">{{ loadError }}</div>
            <div class="table-responsive">
                <table class="table data-table table-cards align-middle mb-0">
                    <thead><tr><th>Importación</th><th>Área</th><th>Agencia y caja</th><th class="text-end">Total</th><th>Estado</th><th class="text-end"><span class="visually-hidden">Acciones</span></th></tr></thead>
                    <tbody>
                        <tr v-for="b in batches.data" :key="b.id">
                            <td data-label="Importación" class="cell-main"><div class="min-w-0"><div class="cell-title text-truncate">{{ b.file || 'Excel' }}</div><div class="cell-sub">{{ b.created_by }} · {{ b.created_at }}</div></div></td>
                            <td data-label="Área">{{ b.department || '—' }}</td>
                            <td data-label="Agencia y caja">{{ b.branch || '—' }}<div class="cell-sub">{{ b.cash_box }}</div></td>
                            <td data-label="Total" class="text-end text-nowrap"><span class="cell-amount">{{ money(b.total) }}</span><div class="cell-sub">{{ b.count }} gasto(s)</div></td>
                            <td data-label="Estado">
                                <span class="status-pill" :class="TONE[b.status]">{{ statuses[b.status] }}</span>
                                <div v-if="b.status === 'pending'" class="cell-sub">{{ b.waiting_for.length ? `Espera a ${b.waiting_for.join(', ')}` : 'Sin responsable: designa uno' }}</div>
                                <div v-else class="cell-sub">{{ b.reviewed_by }} · {{ b.reviewed_at }}</div>
                                <div v-if="b.reason" class="cell-sub">Motivo: {{ b.reason }}</div>
                            </td>
                            <td class="cell-actions"><button type="button" class="btn btn-sm text-nowrap" :class="b.can_review ? 'btn-primary' : 'btn-light border'" :disabled="loading === b.id" @click="show(b)">{{ b.can_review ? 'Revisar' : 'Ver' }}</button></td>
                        </tr>
                        <tr v-if="!batches.data.length" class="row-empty">
                            <td colspan="6">
                                <div class="dash-empty">
                                    <span class="dash-empty-icon"><i class="bi bi-wallet2"></i></span>
                                    <p class="dash-empty-title">No hay importaciones</p>
                                    <p class="dash-empty-text">Cuando se importe un Excel de caja chica aparecerá aquí para autorizarlo.</p>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <footer class="surface-foot"><span class="small text-body-secondary">{{ batches.total }} importación(es)</span><Pagination :paginator="batches" /></footer>
        </section>

        <AppModal :show="!!open" :title="open?.can_review ? 'Revisar importación' : 'Importación de caja chica'" size="xl" :busy="review.processing" @close="open = null">
            <template v-if="open" #subtitle>{{ [open.department, open.branch, open.cash_box, open.file].filter(Boolean).join(' · ') }}</template>
            <template v-if="open">
                <p class="mb-2">{{ open.count }} gasto(s) por <strong>{{ money(open.total) }}</strong>, importados por {{ open.created_by }} el {{ open.created_at }}.</p>
                <div class="table-responsive surface" style="max-height: 360px">
                    <table class="table table-sm data-table small mb-0 align-middle">
                        <thead><tr><th>Recibo</th><th>Fecha</th><th>Glosa</th><th>Comprobante</th><th>Tipo de gasto</th><th>Medio</th><th>Responsable</th><th>Empresa facturada</th><th class="text-end">Monto</th></tr></thead>
                        <tbody>
                            <tr v-for="r in open.rows" :key="r.id">
                                <td class="text-nowrap">{{ String(r.receipt_number).padStart(5, '0') }}</td><td class="text-nowrap">{{ r.date }}</td><td>{{ r.description }}<div class="cell-sub">{{ [r.plate, r.beneficiary].filter(Boolean).join(' · ') }}</div></td>
                                <td>{{ r.document }}</td><td>{{ r.expense_type }}<div class="cell-sub">{{ r.category }}</div></td><td>{{ r.payment_method }}</td><td>{{ r.responsible || '—' }}</td><td>{{ r.billed_company || '—' }}</td>
                                <td class="text-end text-nowrap">{{ money(r.amount) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <template v-if="open.can_review">
                    <label class="form-label mt-3" for="pa-reason">Motivo (obligatorio si la rechazas)</label>
                    <input id="pa-reason" v-model="review.reason" class="form-control" maxlength="255" :class="{ 'is-invalid': review.errors.reason }" />
                    <div class="invalid-feedback">{{ review.errors.reason }}</div>
                    <div v-if="review.errors.decision || review.errors.count || review.errors.total" class="alert alert-danger small mt-2 mb-0 py-2">{{ review.errors.decision || review.errors.count || review.errors.total }}</div>
                </template>
                <p v-else-if="open.reason" class="mt-3 mb-0">Motivo: {{ open.reason }}</p>
            </template>
            <template #footer>
                <button v-if="open?.can_review" type="button" class="btn btn-outline-danger me-auto" :disabled="review.processing" @click="decide('rejected')">Rechazar</button>
                <button type="button" class="btn btn-light border" @click="open = null">Cerrar</button>
                <button v-if="open?.can_review" type="button" class="btn btn-primary" :disabled="review.processing || !open.count" @click="decide('authorized')">Autorizar</button>
            </template>
        </AppModal>

        <AppModal :show="showApprovers" title="Responsables de caja chica" :busy="approver.processing" @close="showApprovers = false">
            <template #subtitle>Quién autoriza lo importado de cada área en esta empresa. Si un área no tiene, autoriza el de «Todas las áreas»; si tampoco hay, los apoderados que autorizan pagos.</template>
            <form class="row g-2 align-items-start mb-3" novalidate @submit.prevent="add">
                <div class="col-sm-5">
                    <label class="form-label small" for="pa-dep">Área</label>
                    <select id="pa-dep" v-model="approver.department_id" class="form-select" :class="{ 'is-invalid': approver.errors.department_id }">
                        <option value="">Todas las áreas</option>
                        <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                    <div class="invalid-feedback">{{ approver.errors.department_id }}</div>
                </div>
                <div class="col-sm-7">
                    <label class="form-label small" for="pa-user">Persona *</label>
                    <div class="input-group">
                        <select id="pa-user" v-model="approver.user_id" class="form-select">
                            <option value="" disabled>Elige…</option>
                            <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
                        </select>
                        <button type="submit" class="btn btn-primary" :disabled="approver.processing || !approver.user_id">Agregar</button>
                    </div>
                    <div v-if="approver.errors.user_id" class="small text-danger">{{ approver.errors.user_id }}</div>
                    <div class="form-text">Solo aparecen quienes tienen «Autorizar o rechazar la caja chica importada» en Roles y permisos.</div>
                </div>
            </form>
            <ul class="list-group">
                <li v-for="a in approvers" :key="a.id" class="list-group-item d-flex align-items-center gap-2">
                    <div class="min-w-0"><div class="fw-semibold">{{ a.name }}</div><div class="cell-sub">{{ a.department || 'Todas las áreas' }}</div></div>
                    <button type="button" class="icon-btn icon-btn-danger ms-auto" :title="`Quitar a ${a.name}`" :aria-label="`Quitar a ${a.name}`" @click="remove(a)"><i class="bi bi-trash3"></i></button>
                </li>
                <li v-if="!approvers.length" class="list-group-item small text-body-secondary">Sin responsables: por ahora autorizan los apoderados que autorizan pagos.</li>
            </ul>
            <template #footer><button type="button" class="btn btn-light border" @click="showApprovers = false">Cerrar</button></template>
        </AppModal>
    </AppLayout>
</template>
