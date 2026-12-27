<script setup>
import { computed, ref } from 'vue';
import axios from 'axios';
import { router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import AppModal from '@/Modules/Core/Components/AppModal.vue';
import Pagination from '@/Modules/Core/Components/Pagination.vue';
import { useConfirm } from '@/Modules/Core/Composables/useConfirm';
import { useTenantPicker } from '@/Modules/Core/Composables/useTenantPicker';
import { money } from '@/Modules/Core/format';

const props = defineProps({
    assets: { type: Object, required: true },
    by_branch: { type: Array, default: () => [] },
    total: { type: Number, default: 0 },
    pending: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    statuses: { type: Object, required: true },
    can: { type: Object, default: () => ({}) },
    branches: { type: Array, default: () => [] },
    departments: { type: Array, default: () => [] },
    people: { type: Array, default: () => [] },
});

const { ask } = useConfirm();
const { ensureTenant } = useTenantPicker();
const today = new Date().toLocaleDateString('en-CA');
const TONE = { active: 'tone-emerald', repair: 'tone-amber', damaged: 'tone-rose', retired: 'tone-neutral' };
const T_STATUS = { pending: ['En camino', 'tone-amber'], received: ['Recibido', 'tone-emerald'], cancelled: ['Anulado', 'tone-neutral'] };

const query = (params = {}) => Object.fromEntries(Object.entries({ branch: props.filters.branch, status: props.filters.status, search: props.filters.search, ...params }).filter(([, v]) => v));
const go = (params) => router.get('/fixed-assets', query(params), { preserveState: true, preserveScroll: true, replace: true });
const exportUrl = computed(() => `/fixed-assets?${new URLSearchParams(query({ export: 1 }))}`);
const search = ref(props.filters.search || '');
let timer;
function onSearch() {
    clearTimeout(timer);
    timer = setTimeout(() => go({ search: search.value }), 350);
}

// Registrar o editar
const showForm = ref(false);
const blank = () => ({ id: null, code: '', name: '', brand: '', model: '', serial: '', status: 'active', branch_id: props.filters.branch || '', department_id: '', employee_id: '', acquired_at: '', cost: '', notes: '' });
const form = useForm(blank());
function openCreate() {
    if (!ensureTenant({ message: 'El activo se registra en una empresa.' })) return;
    Object.assign(form, blank());
    form.clearErrors();
    showForm.value = true;
}
function openEdit(a) {
    Object.assign(form, Object.fromEntries(Object.keys(blank()).map((k) => [k, a[k] ?? ''])));
    form.clearErrors();
    showForm.value = true;
}
function submit() {
    const options = { preserveScroll: true, onSuccess: () => (showForm.value = false) };
    if (form.id) form.put(`/fixed-assets/${form.id}`, options);
    else form.post('/fixed-assets', options);
}
// El responsable que ya no está activo se sigue mostrando mientras no se cambie
const formPeople = computed(() => {
    const current = props.assets.data.find((a) => a.id === form.id);
    return current?.employee_id && !props.people.some((p) => p.id === current.employee_id) ? [...props.people, { id: current.employee_id, name: current.employee }] : props.people;
});

// Trasladar a otra sede
const moving = ref(null);
const move = useForm({ to_branch_id: '', sent_at: today, employee_id: '', notes: '' });
function openMove(a) {
    moving.value = a;
    Object.assign(move, { to_branch_id: '', sent_at: today, employee_id: '', notes: '' });
    move.clearErrors();
}
const submitMove = () => move.post(`/fixed-assets/${moving.value.id}/transfer`, { preserveScroll: true, onSuccess: () => (moving.value = null) });

// Confirmar la recepción
const receiving = ref(null);
const receive = useForm({ closing_notes: '' });
function openReceive(t) {
    receiving.value = t;
    receive.closing_notes = '';
    receive.clearErrors();
}
const submitReceive = () => receive.post(`/fixed-assets/transfers/${receiving.value.id}/receive`, { preserveScroll: true, onSuccess: () => (receiving.value = null) });
async function cancelTransfer(t) {
    const ok = await ask({ title: '¿Anular traslado?', message: `${t.asset.code} · ${t.asset.name} sigue en ${t.from || 'su sede'}.`, confirmText: 'Sí, anular', variant: 'danger', icon: 'bi bi-x-circle' });
    if (ok) router.post(`/fixed-assets/transfers/${t.id}/cancel`, {}, { preserveScroll: true });
}

// Ficha con el historial de traslados
const sheet = ref(null);
const loading = ref(null);
const loadError = ref('');
async function openSheet(a) {
    loading.value = a.id;
    loadError.value = '';
    try {
        sheet.value = (await axios.get(`/fixed-assets/${a.id}`)).data;
    } catch (e) {
        loadError.value = e.response?.data?.message || 'No se pudo abrir la ficha.';
    } finally {
        loading.value = null;
    }
}
const facts = computed(() => (sheet.value ? [
    ['Marca y modelo', [sheet.value.brand, sheet.value.model].filter(Boolean).join(' ')], ['Serie', sheet.value.serial], ['Sede', sheet.value.branch], ['Área', sheet.value.department],
    ['Responsable', sheet.value.employee], ['Placa', sheet.value.plate], ['Adquirido el', sheet.value.acquired_at?.split('-').reverse().join('/')], ['Costo', sheet.value.cost ? money(sheet.value.cost) : ''],
    ['Origen', sheet.value.origin], ['Observaciones', sheet.value.notes],
].filter(([, v]) => v) : []));
</script>

<template>
    <AppLayout title="Activos fijos">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Activos fijos</h1>
                <p class="page-subtitle">Qué hay en cada sede, quién lo tiene a cargo y a dónde se trasladó.</p>
            </div>
            <div class="page-actions">
                <a :href="exportUrl" class="btn btn-light border"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Exportar a Excel</a>
                <button v-if="can.manage" type="button" class="btn btn-primary" @click="openCreate"><i class="bi bi-plus-lg me-1"></i>Registrar activo</button>
            </div>
        </header>

        <section v-if="pending.length" class="surface mb-3">
            <div class="surface-toolbar"><h2 class="h6 mb-0">Traslados por confirmar ({{ pending.length }})</h2></div>
            <div class="table-responsive">
                <table class="table data-table table-cards align-middle mb-0">
                    <thead><tr><th>Activo</th><th>Origen y destino</th><th>Enviado</th><th>Responsable en destino</th><th class="text-end"><span class="visually-hidden">Acciones</span></th></tr></thead>
                    <tbody>
                        <tr v-for="t in pending" :key="t.id">
                            <td data-label="Activo" class="cell-main"><div class="min-w-0"><div class="cell-title fw-medium">{{ t.asset?.name }}</div><div class="cell-sub font-monospace">{{ t.asset?.code }}</div></div></td>
                            <td data-label="Traslado">{{ t.from || '—' }} <i class="bi bi-arrow-right" aria-label="a"></i> {{ t.to }}<div v-if="t.notes" class="cell-sub">{{ t.notes }}</div></td>
                            <td data-label="Enviado">{{ t.sent_at }}<div class="cell-sub">{{ t.sent_by }}</div></td>
                            <td data-label="Responsable">{{ t.employee || '—' }}</td>
                            <td class="cell-actions">
                                <div class="row-actions">
                                    <button v-if="t.can_receive" type="button" class="btn btn-sm btn-success" @click="openReceive(t)"><i class="bi bi-check2 me-1"></i>Confirmar recepción</button>
                                    <span v-else class="small text-body-secondary text-nowrap">Confirma el destino</span>
                                    <button v-if="t.can_cancel" type="button" class="icon-btn icon-btn-danger" title="Anular traslado" aria-label="Anular traslado" @click="cancelTransfer(t)"><i class="bi bi-x-circle"></i></button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="surface">
            <div class="filter-row">
                <div class="search-field">
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input v-model="search" type="search" class="form-control" placeholder="Buscar por código, descripción, marca o serie" aria-label="Buscar" @input="onSearch" />
                </div>
                <select class="form-select w-auto" :value="filters.branch || ''" aria-label="Sede" @change="go({ branch: $event.target.value })">
                    <option value="">Todas las sedes ({{ total }})</option>
                    <option v-if="filters.branch && !by_branch.some((b) => b.id === filters.branch)" :value="filters.branch">{{ branches.find((b) => b.id === filters.branch)?.name }} (0)</option>
                    <option v-for="b in by_branch" :key="b.id" :value="b.id">{{ b.name }} ({{ b.count }})</option>
                </select>
                <select class="form-select w-auto" :value="filters.status || ''" aria-label="Estado" @change="go({ status: $event.target.value })">
                    <option value="">Todos menos los de baja</option>
                    <option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option>
                </select>
            </div>
            <div v-if="loadError" class="dash-notice notice-warning m-3"><i class="bi bi-exclamation-triangle"></i><span>{{ loadError }}</span></div>
            <div class="table-responsive">
                <table class="table data-table table-cards align-middle mb-0">
                    <thead><tr><th>Activo</th><th>Marca y serie</th><th>Sede</th><th>Responsable</th><th>Estado</th><th class="text-end"><span class="visually-hidden">Acciones</span></th></tr></thead>
                    <tbody>
                        <tr v-for="a in assets.data" :key="a.id" :class="{ 'is-muted': a.status === 'retired' }">
                            <td data-label="Activo" class="cell-main"><div class="min-w-0"><div class="cell-title fw-medium">{{ a.name }}</div><div class="cell-sub font-monospace">{{ a.code }}</div></div></td>
                            <td data-label="Marca y serie">{{ [a.brand, a.model].filter(Boolean).join(' ') || '—' }}<div v-if="a.serial" class="cell-sub font-monospace">{{ a.serial }}</div></td>
                            <td data-label="Sede">{{ a.branch || '—' }}<div v-if="a.moving_to" class="cell-sub"><i class="bi bi-truck me-1"></i>En camino a {{ a.moving_to }}</div></td>
                            <td data-label="Responsable">{{ a.employee || '—' }}<div v-if="a.department" class="cell-sub">{{ a.department }}</div></td>
                            <td data-label="Estado"><span class="status-pill" :class="TONE[a.status]">{{ statuses[a.status] }}</span></td>
                            <td class="cell-actions">
                                <div class="row-actions">
                                    <button v-if="can.manage && !a.moving_to && a.status !== 'retired'" type="button" class="btn btn-sm btn-light border" @click="openMove(a)"><i class="bi bi-truck me-1"></i>Trasladar</button>
                                    <button type="button" class="icon-btn" title="Ver ficha e historial" aria-label="Ver ficha e historial" :disabled="loading === a.id" @click="openSheet(a)"><i class="bi bi-eye"></i></button>
                                    <button v-if="can.manage" type="button" class="icon-btn" title="Editar activo" aria-label="Editar activo" @click="openEdit(a)"><i class="bi bi-pencil"></i></button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!assets.data.length" class="row-empty">
                            <td colspan="6">
                                <div class="dash-empty">
                                    <span class="dash-empty-icon"><i class="bi bi-pc-display"></i></span>
                                    <p class="dash-empty-title">No hay activos con estos filtros</p>
                                    <p class="dash-empty-text">Se crean al registrarlos aquí o al sacar un producto del almacén como activo fijo.</p>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <footer class="surface-foot">
                <span class="small text-body-secondary">{{ assets.total }} activo(s)</span>
                <Pagination :paginator="assets" />
            </footer>
        </section>

        <AppModal :show="showForm" :title="form.id ? 'Editar activo' : 'Registrar activo'" :subtitle="form.id ? 'La sede cambia con un traslado.' : 'Para lo que ya tienen las sedes y no salió del almacén.'" size="lg" :busy="form.processing" @close="showForm = false">
            <form id="af-form" class="row g-3" novalidate @submit.prevent="submit">
                <div class="col-sm-8">
                    <label class="form-label" for="af-name">Descripción *</label>
                    <input id="af-name" v-model="form.name" class="form-control" maxlength="150" placeholder="Ej.: CPU Intel Core i5" :class="{ 'is-invalid': form.errors.name }" />
                    <div class="invalid-feedback">{{ form.errors.name }}</div>
                </div>
                <div class="col-sm-4">
                    <label class="form-label" for="af-code">Código{{ form.id ? ' *' : '' }}</label>
                    <input id="af-code" v-model.trim="form.code" class="form-control font-monospace text-uppercase" maxlength="60" :placeholder="form.id ? '' : 'Automático'" :class="{ 'is-invalid': form.errors.code }" />
                    <div class="invalid-feedback">{{ form.errors.code }}</div>
                </div>
                <div class="col-sm-4">
                    <label class="form-label" for="af-brand">Marca</label>
                    <input id="af-brand" v-model="form.brand" class="form-control" maxlength="60" />
                </div>
                <div class="col-sm-4">
                    <label class="form-label" for="af-model">Modelo</label>
                    <input id="af-model" v-model="form.model" class="form-control" maxlength="60" />
                </div>
                <div class="col-sm-4">
                    <label class="form-label" for="af-serial">Serie</label>
                    <input id="af-serial" v-model.trim="form.serial" class="form-control font-monospace" maxlength="100" />
                </div>
                <div v-if="!form.id || !form.branch_id" class="col-sm-6">
                    <label class="form-label" for="af-branch">Sede *</label>
                    <select id="af-branch" v-model="form.branch_id" class="form-select" :class="{ 'is-invalid': form.errors.branch_id }">
                        <option value="" disabled>Elige…</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                    <div class="invalid-feedback">{{ form.errors.branch_id }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="af-emp">Responsable *</label>
                    <select id="af-emp" v-model="form.employee_id" class="form-select" :class="{ 'is-invalid': form.errors.employee_id }">
                        <option value="" disabled>Elige…</option>
                        <option v-for="p in formPeople" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                    <div class="invalid-feedback">{{ form.errors.employee_id }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="af-status">Estado *</label>
                    <select id="af-status" v-model="form.status" class="form-select"><option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option></select>
                </div>
                <div v-if="departments.length" class="col-sm-6">
                    <label class="form-label" for="af-dep">Área</label>
                    <select id="af-dep" v-model="form.department_id" class="form-select">
                        <option value="">— Sin área —</option>
                        <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="af-date">Adquirido el</label>
                    <input id="af-date" v-model="form.acquired_at" type="date" :max="today" class="form-control" :class="{ 'is-invalid': form.errors.acquired_at }" />
                    <div class="invalid-feedback">{{ form.errors.acquired_at }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="af-cost">Costo (S/)</label>
                    <input id="af-cost" v-model="form.cost" type="number" min="0" step="0.01" class="form-control" :class="{ 'is-invalid': form.errors.cost }" />
                    <div class="invalid-feedback">{{ form.errors.cost }}</div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="af-notes">Observaciones</label>
                    <input id="af-notes" v-model="form.notes" class="form-control" maxlength="250" />
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn btn-light border" @click="showForm = false">Cancelar</button>
                <button type="submit" form="af-form" class="btn btn-primary" :disabled="form.processing"><span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span>Guardar</button>
            </template>
        </AppModal>

        <AppModal :show="!!moving" title="Trasladar activo" :subtitle="moving ? `${moving.code} · ${moving.name}` : ''" :busy="move.processing" @close="moving = null">
            <form id="af-move" class="row g-3" novalidate @submit.prevent="submitMove">
                <div class="col-sm-6">
                    <span class="form-label d-block">Origen</span>
                    <div class="form-control-plaintext py-1">{{ moving?.branch || 'Sin sede' }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="am-to">Destino *</label>
                    <select id="am-to" v-model="move.to_branch_id" class="form-select" :class="{ 'is-invalid': move.errors.to_branch_id }">
                        <option value="" disabled>Elige…</option>
                        <option v-for="b in branches.filter((x) => x.id !== moving?.branch_id)" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                    <div class="invalid-feedback">{{ move.errors.to_branch_id }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="am-date">Fecha de envío *</label>
                    <input id="am-date" v-model="move.sent_at" type="date" :max="today" class="form-control" :class="{ 'is-invalid': move.errors.sent_at }" />
                    <div class="invalid-feedback">{{ move.errors.sent_at }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="am-emp">Responsable en el destino *</label>
                    <select id="am-emp" v-model="move.employee_id" class="form-select" :class="{ 'is-invalid': move.errors.employee_id }">
                        <option value="" disabled>Elige…</option>
                        <option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                    <div class="invalid-feedback">{{ move.errors.employee_id }}</div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="am-notes">Observación</label>
                    <input id="am-notes" v-model="move.notes" class="form-control" maxlength="250" placeholder="Motivo, guía o transporte" />
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn btn-light border" @click="moving = null">Cancelar</button>
                <button type="submit" form="af-move" class="btn btn-primary" :disabled="move.processing"><span v-if="move.processing" class="spinner-border spinner-border-sm me-1"></span>Enviar</button>
            </template>
        </AppModal>

        <AppModal :show="!!receiving" title="Confirmar recepción" :subtitle="receiving ? `${receiving.asset.code} · ${receiving.asset.name}` : ''" :busy="receive.processing" @close="receiving = null">
            <form id="af-receive" novalidate @submit.prevent="submitReceive">
                <p class="mb-3">Pasa de {{ receiving?.from || 'sin sede' }} al inventario de <strong>{{ receiving?.to }}</strong>, a cargo de {{ receiving?.employee || 'su responsable actual' }}.</p>
                <label class="form-label" for="ar-notes">Observación</label>
                <input id="ar-notes" v-model="receive.closing_notes" class="form-control" maxlength="250" placeholder="Cómo llegó" />
            </form>
            <template #footer>
                <button type="button" class="btn btn-light border" @click="receiving = null">Cancelar</button>
                <button type="submit" form="af-receive" class="btn btn-success" :disabled="receive.processing"><span v-if="receive.processing" class="spinner-border spinner-border-sm me-1"></span>Lo recibí</button>
            </template>
        </AppModal>

        <AppModal :show="!!sheet" :title="sheet?.name || ''" :subtitle="sheet?.code || ''" size="lg" @close="sheet = null">
            <template v-if="sheet">
                <span class="status-pill mb-3" :class="TONE[sheet.status]">{{ statuses[sheet.status] }}</span>
                <dl class="row small mb-3">
                    <template v-for="[k, v] in facts" :key="k"><dt class="col-sm-4">{{ k }}</dt><dd class="col-sm-8 mb-1">{{ v }}</dd></template>
                </dl>
                <h3 class="h6">Historial de traslados</h3>
                <p v-if="!sheet.transfers.length" class="small text-body-secondary mb-0">Aún no se ha trasladado.</p>
                <ul v-else class="list-unstyled small mb-0">
                    <li v-for="t in sheet.transfers" :key="t.id" class="border-top py-2">
                        <div><span class="fw-medium">{{ t.from || 'Sin sede' }} <i class="bi bi-arrow-right" aria-label="a"></i> {{ t.to }}</span> <span class="status-pill" :class="T_STATUS[t.status][1]">{{ T_STATUS[t.status][0] }}</span></div>
                        <div class="text-body-secondary">Enviado el {{ t.sent_at }} por {{ t.sent_by || '—' }} · Responsable en destino: {{ t.employee || '—' }}</div>
                        <div v-if="t.closed_at" class="text-body-secondary">{{ T_STATUS[t.status][0] }} el {{ t.closed_at }} por {{ t.closed_by || '—' }}</div>
                        <div v-if="t.notes || t.closing_notes">{{ [t.notes, t.closing_notes].filter(Boolean).join(' · ') }}</div>
                    </li>
                </ul>
            </template>
            <template #footer><button type="button" class="btn btn-light border" @click="sheet = null">Cerrar</button></template>
        </AppModal>
    </AppLayout>
</template>
