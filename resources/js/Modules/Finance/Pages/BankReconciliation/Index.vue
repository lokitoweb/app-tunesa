<script setup>
import { ref, computed, watch } from 'vue';
import axios from 'axios';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import AppModal from '@/Modules/Core/Components/AppModal.vue';
import Pagination from '@/Modules/Core/Components/Pagination.vue';
import { useConfirm } from '@/Modules/Core/Composables/useConfirm';
import { money } from '@/Modules/Core/format';

const props = defineProps({
    accounts: { type: Array, required: true },
    account: { type: Object, default: null },
    lines: { type: Object, default: null },
    filters: { type: Object, required: true },
    statuses: { type: Object, required: true },
    reasons: { type: Object, required: true },
    summary: { type: Object, required: true },
    unseen: { type: Object, required: true },
    can: { type: Object, required: true },
});

const { ask } = useConfirm();
const TONE = { pending: 'tone-amber', matched: 'tone-emerald', explained: 'tone-brand' };
const TYPE_ICON = { payment: 'bi-bank', fixed_cost: 'bi-calendar2-range', petty_cash: 'bi-wallet2' };
const cash = (v) => money(v, props.account?.currency);
const day = (iso) => (iso || '').split('-').reverse().join('/');
const query = (extra = {}) => Object.fromEntries(Object.entries({ account: props.account?.id, month: props.filters.month, status: props.filters.status, ...extra }).filter(([, v]) => v));
const go = (extra) => router.get('/bank-reconciliation', query(extra), { preserveState: true, preserveScroll: true });
const exportUrl = computed(() => `/bank-reconciliation/export?${new URLSearchParams(query())}`);
const options = { preserveScroll: true };

// Subir extracto
const uploading = ref(false);
const upload = useForm({ account: '', file: null });
function openUpload() {
    upload.reset();
    upload.clearErrors();
    upload.account = props.account?.is_active ? props.account.id : '';
    uploading.value = true;
}
const sendFile = () => upload.post('/bank-reconciliation/import', { onSuccess: () => { uploading.value = false; } });
const busy = ref(false);
const post = (url, data = {}, extra = {}) => router.post(url, data, { ...options, onStart: () => { busy.value = true; }, onFinish: () => { busy.value = false; }, ...extra });

// Marcados: justificar o quitar varios a la vez
const ids = ref([]);
const pendingRows = computed(() => (props.lines?.data || []).filter((l) => l.status === 'pending'));
watch(pendingRows, (rows) => { ids.value = ids.value.filter((id) => rows.some((l) => l.id === id)); });
const all = computed({
    get: () => pendingRows.value.length > 0 && ids.value.length === pendingRows.value.length,
    set: (on) => { ids.value = on ? pendingRows.value.map((l) => l.id) : []; },
});
const explaining = ref(false);
const why = useForm({ ids: [], reason: '', notes: '' });
function openExplain(list) {
    why.reset();
    why.clearErrors();
    why.ids = [...list];
    explaining.value = true;
}
const explain = () => why.post('/bank-reconciliation/lines/explain', { ...options, onSuccess: () => { explaining.value = false; } });
async function removeMarked() {
    const ok = await ask({ title: `¿Quitar ${ids.value.length} movimiento(s)?`, message: 'Úsalo si subiste el extracto en otra cuenta. No afecta ningún pago del sistema.', confirmText: 'Sí, quitar', variant: 'danger', icon: 'bi bi-trash' });
    if (ok) post('/bank-reconciliation/lines/delete', { ids: ids.value });
}
async function release(l) {
    const ok = await ask({ title: '¿Liberar este movimiento?', message: 'Vuelve a estar por conciliar. El pago del sistema no cambia.', confirmText: 'Sí, liberar', icon: 'bi bi-unlock' });
    if (ok) post(`/bank-reconciliation/lines/${l.id}/release`);
}

// Conciliar a mano: uno o varios pagos que suman el movimiento
const line = ref(null);
const candidates = ref([]);
const loading = ref(false);
const loadError = ref('');
const search = ref('');
const match = useForm({ payments: [] });
async function openMatch(l) {
    line.value = l;
    candidates.value = [];
    search.value = '';
    loadError.value = '';
    match.reset();
    match.clearErrors();
    loading.value = true;
    try {
        candidates.value = (await axios.get(`/bank-reconciliation/lines/${l.id}/candidates`)).data;
    } catch (e) {
        loadError.value = e.response?.data?.message || 'No se pudieron cargar los pagos.';
    } finally {
        loading.value = false;
    }
}
const found = computed(() => {
    const q = search.value.trim().toLowerCase();
    return candidates.value.filter((p) => !q || [p.document, p.payee, p.detail, p.operation, p.amount.toFixed(2)].some((v) => String(v || '').toLowerCase().includes(q)));
});
const chosen = computed(() => candidates.value.filter((p) => match.payments.includes(p.key)).reduce((t, p) => t + p.amount, 0));
const difference = computed(() => Math.round((Math.abs(line.value?.amount || 0) - chosen.value) * 100) / 100);
const saveMatch = () => match.post(`/bank-reconciliation/lines/${line.value.id}/match`, { ...options, onSuccess: () => { line.value = null; } });
</script>

<template>
    <AppLayout title="Conciliación bancaria">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Conciliación bancaria</h1>
                <p class="page-subtitle">Sube el extracto del banco y el sistema lo cruza con lo pagado desde esa cuenta: pagos de Tesorería, planilla, costos fijos y caja chica por banco.</p>
            </div>
            <div v-if="account" class="page-actions">
                <a :href="exportUrl" class="btn btn-light border"><i class="bi bi-file-earmark-excel me-1"></i>Excel</a>
                <template v-if="can.reconcile">
                    <button type="button" class="btn btn-light border" :disabled="busy" @click="post(`/bank-reconciliation/accounts/${account.id}/auto`)"><i class="bi bi-magic me-1"></i>Conciliar automático</button>
                    <button type="button" class="btn btn-primary" @click="openUpload"><i class="bi bi-upload me-1"></i>Subir extracto</button>
                </template>
            </div>
        </header>

        <section v-if="!account" class="surface">
            <div class="dash-empty">
                <span class="dash-empty-icon"><i class="bi bi-bank"></i></span>
                <p class="dash-empty-title">Esta empresa no tiene cuentas bancarias</p>
                <p class="dash-empty-text">Regístralas en Tesorería, en «Cuentas de origen»: son las mismas desde las que se paga.</p>
                <Link v-if="can.accounts" href="/treasury" class="btn btn-primary btn-sm mt-2">Ir a Tesorería</Link>
            </div>
        </section>

        <template v-else>
            <div class="row g-2 mb-3">
                <div v-for="(label, key) in statuses" :key="key" class="col-6 col-lg-3">
                    <div class="surface surface-pad h-100">
                        <span class="status-pill" :class="TONE[key]">{{ label }}</span>
                        <div class="cell-title mt-2">{{ summary[key].count }} movimiento(s)</div>
                        <div class="cell-sub">Salió {{ cash(summary[key].debit) }}</div>
                        <div class="cell-sub">Entró {{ cash(summary[key].credit) }}</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="surface surface-pad h-100">
                        <span class="status-pill tone-rose">Falta en el banco</span>
                        <div class="cell-title mt-2">{{ unseen.count }} pago(s)</div>
                        <div class="cell-sub">{{ cash(unseen.total) }} pagado en el sistema</div>
                    </div>
                </div>
            </div>

            <section class="surface">
                <div class="surface-toolbar">
                    <select class="form-select w-auto" style="max-width: 100%" :value="account.id" aria-label="Cuenta" @change="go({ account: $event.target.value })">
                        <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.label }}{{ a.active ? '' : ' · inactiva' }}{{ a.pending ? ` · ${a.pending} por conciliar` : '' }}</option>
                    </select>
                    <input type="month" class="form-control w-auto" :value="filters.month" aria-label="Mes" @change="go({ month: $event.target.value })" />
                    <div class="seg-tabs" role="tablist" aria-label="Estado">
                        <button type="button" role="tab" class="seg-tab" :class="{ 'is-active': !filters.status }" :aria-selected="!filters.status" @click="go({ status: null })">Todos</button>
                        <button v-for="(label, key) in statuses" :key="key" type="button" role="tab" class="seg-tab" :class="{ 'is-active': filters.status === key }" :aria-selected="filters.status === key" @click="go({ status: key })">{{ label }}</button>
                    </div>
                </div>
                <div v-if="can.reconcile && ids.length" class="surface-toolbar">
                    <span class="small">{{ ids.length }} marcado(s)</span>
                    <button type="button" class="btn btn-sm btn-primary" @click="openExplain(ids)">Justificar</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" :disabled="busy" @click="removeMarked">Quitar</button>
                </div>
                <div class="table-responsive">
                    <table class="table data-table table-cards align-middle mb-0">
                        <thead><tr>
                            <th v-if="can.reconcile" style="width: 40px"><input v-model="all" type="checkbox" class="form-check-input" aria-label="Marcar los que están por conciliar" :disabled="!pendingRows.length" /></th>
                            <th>Movimiento del banco</th><th class="text-end">Monto</th><th>Estado</th><th>En el sistema</th><th class="text-end"><span class="visually-hidden">Acciones</span></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="l in lines.data" :key="l.id">
                                <td v-if="can.reconcile" data-label="Marcar"><input v-if="l.status === 'pending'" v-model="ids" type="checkbox" class="form-check-input" :value="l.id" :aria-label="`Marcar ${l.description || l.date}`" /></td>
                                <td data-label="Movimiento" class="cell-main"><div class="min-w-0"><div class="cell-title">{{ l.description || 'Sin descripción' }}</div><div class="cell-sub">{{ l.date }}<template v-if="l.operation_number"> · op. {{ l.operation_number }}</template></div></div></td>
                                <td data-label="Monto" class="text-end text-nowrap"><span class="cell-amount" :class="{ 'text-success': l.amount > 0 }">{{ l.amount > 0 ? '+ ' : '− ' }}{{ cash(Math.abs(l.amount)) }}</span></td>
                                <td data-label="Estado"><span class="status-pill" :class="TONE[l.status]">{{ statuses[l.status] }}</span><div v-if="l.status !== 'pending'" class="cell-sub">{{ l.is_automatic ? 'Automático' : l.resolved_by }} · {{ l.resolved_at }}</div></td>
                                <td data-label="En el sistema">
                                    <div v-for="p in l.payments" :key="p.key" class="small"><i class="bi me-1" :class="TYPE_ICON[p.type]"></i>{{ p.document }}<span v-if="p.payee"> · {{ p.payee }}</span></div>
                                    <template v-if="l.reason">{{ l.reason }}<div v-if="l.notes" class="cell-sub">{{ l.notes }}</div></template>
                                    <span v-if="!l.payments.length && !l.reason" class="text-body-secondary">—</span>
                                </td>
                                <td class="cell-actions text-nowrap">
                                    <template v-if="can.reconcile">
                                        <template v-if="l.status === 'pending'">
                                            <button type="button" class="btn btn-sm btn-primary me-1" @click="openMatch(l)">Conciliar</button>
                                            <button type="button" class="btn btn-sm btn-light border" @click="openExplain([l.id])">Justificar</button>
                                        </template>
                                        <button v-else type="button" class="btn btn-sm btn-light border" :disabled="busy" @click="release(l)">Liberar</button>
                                    </template>
                                </td>
                            </tr>
                            <tr v-if="!lines.data.length" class="row-empty">
                                <td :colspan="can.reconcile ? 6 : 5"><div class="dash-empty">
                                    <span class="dash-empty-icon"><i class="bi bi-journal-check"></i></span>
                                    <p class="dash-empty-title">No hay movimientos en este mes</p>
                                    <p class="dash-empty-text">Descarga el extracto de tu banca por internet en Excel o CSV y súbelo tal como sale.</p>
                                </div></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <footer class="surface-foot"><span class="small text-body-secondary">{{ lines.total }} movimiento(s)</span><Pagination :paginator="lines" /></footer>
            </section>

            <section v-if="unseen.count" class="surface mt-3">
                <header class="surface-head"><div><h2 class="surface-title">Pagado en el sistema y falta en el banco</h2><p class="surface-sub">Pagos registrados desde esta cuenta en el mes que aún no tienen movimiento del extracto.</p></div></header>
                <div class="table-responsive">
                    <table class="table data-table table-cards align-middle mb-0">
                        <thead><tr><th>Pago</th><th>Fecha</th><th>Operación</th><th class="text-end">Monto</th></tr></thead>
                        <tbody>
                            <tr v-for="p in unseen.rows" :key="p.key">
                                <td data-label="Pago" class="cell-main"><div class="min-w-0"><div class="cell-title"><i class="bi me-1" :class="TYPE_ICON[p.type]"></i>{{ p.document }}</div><div class="cell-sub">{{ [p.payee, p.detail].filter(Boolean).join(' · ') }}</div></div></td>
                                <td data-label="Fecha" class="text-nowrap">{{ day(p.date) }}</td><td data-label="Operación">{{ p.operation || '—' }}</td>
                                <td data-label="Monto" class="text-end text-nowrap"><span class="cell-amount">{{ cash(p.amount) }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <footer v-if="unseen.count > unseen.rows.length" class="surface-foot"><span class="small text-body-secondary">Se muestran {{ unseen.rows.length }} de {{ unseen.count }}; el Excel los trae todos.</span></footer>
            </section>
        </template>

        <AppModal :show="uploading" title="Subir extracto del banco" subtitle="En Excel o CSV, tal como lo descargas. Lo que ya se subió antes no entra dos veces." :busy="upload.processing" @close="uploading = false">
            <form id="bank-upload" class="row g-3" novalidate @submit.prevent="sendFile">
                <div class="col-12">
                    <label class="form-label" for="bk-account">Cuenta</label>
                    <select id="bk-account" v-model="upload.account" class="form-select" :class="{ 'is-invalid': upload.errors.account }">
                        <option value="" disabled>Elige la cuenta del extracto</option>
                        <option v-for="a in accounts.filter((x) => x.active)" :key="a.id" :value="a.id">{{ a.label }}</option>
                    </select>
                    <div class="invalid-feedback">{{ upload.errors.account }}</div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="bk-file">Archivo</label>
                    <input id="bk-file" type="file" class="form-control" :class="{ 'is-invalid': upload.errors.file }" accept=".xlsx,.xls,.csv" @change="upload.file = $event.target.files[0]" />
                    <div class="invalid-feedback">{{ upload.errors.file }}</div>
                    <div class="form-text">Debe traer la fecha y el monto (con signo menos si salió dinero) o columnas de cargo y abono. El n.º de operación ayuda a conciliar solo.</div>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn btn-light border" @click="uploading = false">Cancelar</button>
                <button type="submit" form="bank-upload" class="btn btn-primary" :disabled="upload.processing || !upload.file || !upload.account"><span v-if="upload.processing" class="spinner-border spinner-border-sm me-1"></span>Subir y conciliar</button>
            </template>
        </AppModal>

        <AppModal :show="explaining" title="Justificar sin pago en el sistema" subtitle="Para lo que solo está en el banco: comisiones, ingresos de clientes, transferencias entre cuentas." :busy="why.processing" @close="explaining = false">
            <form id="bank-why" class="row g-3" novalidate @submit.prevent="explain">
                <div class="col-12">
                    <label class="form-label" for="bk-reason">Motivo</label>
                    <select id="bk-reason" v-model="why.reason" class="form-select" :class="{ 'is-invalid': why.errors.reason }">
                        <option value="" disabled>Elige el motivo</option>
                        <option v-for="(label, key) in reasons" :key="key" :value="key">{{ label }}</option>
                    </select>
                    <div class="invalid-feedback">{{ why.errors.reason }}</div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="bk-notes">Observación <span v-if="why.reason !== 'other'" class="text-body-secondary fw-normal">(opcional)</span></label>
                    <input id="bk-notes" v-model="why.notes" class="form-control" maxlength="255" :class="{ 'is-invalid': why.errors.notes }" />
                    <div class="invalid-feedback">{{ why.errors.notes }}</div>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn btn-light border" @click="explaining = false">Cancelar</button>
                <button type="submit" form="bank-why" class="btn btn-primary" :disabled="why.processing || !why.reason">Justificar {{ why.ids.length > 1 ? why.ids.length : '' }}</button>
            </template>
        </AppModal>

        <AppModal :show="!!line" title="Conciliar movimiento" size="xl" :busy="match.processing" @close="line = null">
            <template v-if="line" #subtitle>{{ line.date }} · {{ line.description }} · {{ cash(Math.abs(line.amount)) }}</template>
            <div class="search-field mb-2"><i class="bi bi-search" aria-hidden="true"></i><input v-model="search" type="search" class="form-control" placeholder="Buscar por proveedor, orden, operación o monto…" aria-label="Buscar pago" /></div>
            <div v-if="loadError" class="alert alert-danger small py-2">{{ loadError }}</div>
            <p v-else-if="loading" class="text-body-secondary mb-0"><span class="spinner-border spinner-border-sm me-1"></span>Buscando pagos…</p>
            <p v-else-if="!found.length" class="text-body-secondary mb-0">No hay pagos del sistema sin conciliar que puedan ser este movimiento. Si no corresponde a un pago, usa «Justificar».</p>
            <div v-else class="table-responsive surface" style="max-height: 380px">
                <table class="table table-sm data-table small align-middle mb-0">
                    <thead><tr><th></th><th>Pago</th><th>Fecha</th><th>Operación</th><th class="text-end">Monto</th></tr></thead>
                    <tbody>
                        <tr v-for="p in found" :key="p.key">
                            <td><input :id="`mt-${p.key}`" v-model="match.payments" type="checkbox" class="form-check-input" :value="p.key" /></td>
                            <td><label :for="`mt-${p.key}`"><i class="bi me-1" :class="TYPE_ICON[p.type]"></i>{{ p.document }}<span v-if="p.payee"> · {{ p.payee }}</span>
                                <span v-if="p.same_operation" class="status-pill tone-emerald ms-1">Misma operación</span><span v-else-if="p.same_amount" class="status-pill tone-brand ms-1">Mismo monto</span></label><div class="cell-sub">{{ p.detail }}</div></td>
                            <td class="text-nowrap">{{ day(p.date) }}</td><td>{{ p.operation || '—' }}</td><td class="text-end text-nowrap">{{ cash(p.amount) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="match.errors.payments" class="alert alert-danger small mt-2 mb-0 py-2">{{ match.errors.payments }}</div>
            <template #footer>
                <span class="me-auto small" :class="difference === 0 ? 'text-success' : 'text-body-secondary'">Elegido {{ cash(chosen) }} · {{ difference === 0 ? 'calza exacto' : `diferencia ${cash(difference)}` }}</span>
                <button type="button" class="btn btn-light border" @click="line = null">Cancelar</button>
                <button type="button" class="btn btn-primary" :disabled="match.processing || !match.payments.length || difference !== 0" @click="saveMatch">Conciliar</button>
            </template>
        </AppModal>
    </AppLayout>
</template>
