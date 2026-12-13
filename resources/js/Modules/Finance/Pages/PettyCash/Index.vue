<script setup>
import { computed, ref } from 'vue';
import axios from 'axios';
import { router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import AppModal from '@/Modules/Core/Components/AppModal.vue';
import Pagination from '@/Modules/Core/Components/Pagination.vue';
import { useConfirm } from '@/Modules/Core/Composables/useConfirm';
import { useTenantPicker } from '@/Modules/Core/Composables/useTenantPicker';
import { money } from '@/Modules/Core/format';

const props = defineProps({
    expenses: { type: Object, required: true },
    total: { type: Number, default: 0 },
    by_box: { type: Object, default: () => ({}) },
    filters: { type: Object, default: () => ({}) },
    options: { type: Object, required: true },
    categories: { type: Array, default: () => [] },
    income: { type: Number, default: 0 },
    balances: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    my_branch: { type: Number, default: null },
    employees: { type: Array, default: () => [] },
    authorizers: { type: Array, default: () => [] },
});
const page = usePage();

const { ask } = useConfirm();
const { ensureTenant } = useTenantPicker();
const today = new Date().toLocaleDateString('en-CA') // fecha local (toISOString es UTC: después de las 19:00 en Lima daría mañana);


const showForm = ref(false);
const fileInput = ref(null);
const blank = () => ({
    id: null, date: today, description: '', category: '', beneficiary: '', document_type: 'BOLETA', document_number: '', ruc: '', amount: '', cash_box: props.filters.box || 'CAJA EFECTIVO', voucher: null,
    branch_id: props.filters.branch || props.my_branch || '', movement: 'EGRESO', expense_type: '', payment_method: 'EFECTIVO', beneficiary_type: 'TERCERO', employee_id: '', authorized_by_id: '', currency: 'PEN',
});
const form = useForm(blank());
// ¿Tiene sustento? No = SIN COMPROBANTE (sin número); Sí = tipo y número obligatorios
const supportTypes = computed(() => props.options.document_types.filter((d) => d !== props.options.no_support));
const hasSupport = computed({
    get: () => form.document_type !== props.options.no_support,
    set: (v) => { form.document_type = v ? 'BOLETA' : props.options.no_support; },
});
// Colaborador: se busca por nombre o DNI y se guarda su id
const employeeQuery = ref('');
function pickEmployee() {
    const e = props.employees.find((x) => `${x.name}${x.document ? ' · ' + x.document : ''}` === employeeQuery.value);
    form.employee_id = e ? e.id : '';
}
// Consulta rápida RENIEC (DNI) / SUNAT (RUC)
const looking = ref(false);
const lookupMsg = ref('');
async function lookup() {
    looking.value = true;
    lookupMsg.value = '';
    try {
        const { data } = await axios.get(`/petty-cash/${form.ruc.length === 8 ? 'dni' : 'ruc'}/${form.ruc}`);
        form.beneficiary = data.data?.name || form.beneficiary;
        lookupMsg.value = data.data?.name ? 'Encontrado.' : '';
    } catch (e) {
        lookupMsg.value = e.response?.data?.message || 'No se pudo consultar.';
    } finally {
        looking.value = false;
    }
}

function go(params) {
    router.get('/petty-cash', { month: props.filters.month, box: props.filters.box || undefined, branch: props.filters.branch || undefined, ...params }, { preserveState: true, replace: true });
}

function openCreate() {
    if (!ensureTenant({ message: 'El gasto se registra en una empresa.' })) return;
    showImport.value = false;
    Object.assign(form, blank());
    employeeQuery.value = '';
    lookupMsg.value = '';
    form.clearErrors();
    if (fileInput.value) fileInput.value.value = '';
    showForm.value = true;
}
function openEdit(e) {
    showImport.value = false;
    Object.assign(form, { ...blank(), ...Object.fromEntries(Object.entries(e).map(([k, v]) => [k, v ?? ''])), voucher: null });
    const emp = props.employees.find((x) => x.id === e.employee_id);
    employeeQuery.value = emp ? `${emp.name}${emp.document ? ' · ' + emp.document : ''}` : '';
    lookupMsg.value = '';
    form.clearErrors();
    if (fileInput.value) fileInput.value.value = '';
    showForm.value = true;
}
function submit() {
    const options = { preserveScroll: true, forceFormData: true, onSuccess: () => (showForm.value = false) };
    if (form.id) form.post(`/petty-cash/${form.id}`, options);
    else form.post('/petty-cash', options);
}
// Importación desde Excel
const showImport = ref(false);
const importInput = ref(null);
const importForm = useForm({ file: null, cash_box: props.options.cash_boxes[0] });
const importErrors = computed(() => [importForm.errors.file, importForm.errors.cash_box].filter(Boolean).flatMap((e) => e.split('\n')));
function openImport() {
    if (!ensureTenant({ message: 'Los gastos se importan en una empresa.' })) return;
    showForm.value = false;
    importForm.reset();
    importForm.clearErrors();
    if (importInput.value) importInput.value.value = '';
    preview.value = null;
    showImport.value = true;
}
// Fcaja_chica › Importar Archivo: revisar (# Registros, Total, Válidos, No válidos) antes de Procesar Carga
const preview = ref(null);
const previewing = ref(false);
async function loadPreview() {
    preview.value = null;
    importForm.clearErrors();
    if (!importForm.file) return;
    previewing.value = true;
    const data = new FormData();
    data.append('file', importForm.file);
    data.append('cash_box', importForm.cash_box);
    try {
        preview.value = (await axios.post('/petty-cash/import/preview', data)).data;
    } catch (e) {
        importForm.setError('file', Object.values(e.response?.data?.errors || {}).flat().join('\n') || e.response?.data?.message || 'No se pudo revisar el archivo.');
    } finally {
        previewing.value = false;
    }
}
function submitImport() {
    importForm.post('/petty-cash/import', { preserveScroll: true, forceFormData: true, onSuccess: () => (showImport.value = false) });
}

async function destroy(e) {
    const ok = await ask({ title: '¿Eliminar gasto?', message: `Recibo N.º ${e.receipt_number} · ${money(e.amount, e.currency)}`, confirmText: 'Sí, eliminar', variant: 'danger', icon: 'bi bi-trash3-fill' });
    if (ok) router.delete(`/petty-cash/${e.id}`, { preserveScroll: true });
}
</script>

<template>
    <AppLayout title="Caja chica">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Caja chica</h1>
                <p class="page-subtitle">Ingresos y egresos por agencia, con recibo correlativo, comprobante y saldo.</p>
            </div>
            <div class="page-actions">
                <button type="button" class="btn btn-light border" :aria-expanded="showImport" @click="openImport"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Importar Excel</button>
                <button type="button" class="btn btn-primary" @click="openCreate"><i class="bi bi-plus-lg me-1"></i>Registrar movimiento</button>
            </div>
        </header>

        <!-- Mes, caja y total del mes -->
        <section class="surface mb-3">
            <div class="filter-row border-0">
                <input type="month" class="form-control w-auto" :value="filters.month" aria-label="Mes" @change="go({ month: $event.target.value })" />
                <select class="form-select w-auto" :value="filters.box || ''" aria-label="Caja" @change="go({ box: $event.target.value || undefined })">
                    <option value="">Todas las cajas</option>
                    <option v-for="b in options.cash_boxes" :key="b" :value="b">{{ b }}</option>
                </select>
                <select class="form-select w-auto" :value="filters.branch || ''" aria-label="Agencia" @change="go({ branch: $event.target.value || undefined })">
                    <option value="">Todas las agencias</option>
                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </select>
                <div class="ms-auto text-end">
                    <div class="dash-kpi-label">Ingresos del mes</div>
                    <div class="cell-amount fs-5 text-success">{{ money(income) }}</div>
                </div>
                <div class="text-end">
                    <div class="dash-kpi-label">Egresos del mes</div>
                    <div class="cell-amount fs-5">{{ money(total) }}</div>
                </div>
            </div>
            <div v-if="balances.length" class="surface-foot justify-content-start gap-2 flex-wrap">
                <span class="small fw-semibold">Saldo por agencia:</span>
                <span v-for="b in balances" :key="`${b.branch}-${b.currency}`" class="status-pill" :class="b.balance < 0 ? 'tone-rose' : 'tone-emerald'">{{ b.branch }} · {{ money(b.balance, b.currency) }}</span>
            </div>
            <div v-if="Object.keys(by_box).length > 1" class="surface-foot justify-content-start gap-2">
                <span v-for="(t, b) in by_box" :key="b" class="status-pill tone-neutral">{{ b }} · {{ money(t) }}</span>
            </div>
        </section>

        <section class="surface">
                    <div class="table-responsive">
                        <table class="table data-table table-cards align-middle mb-0">
                            <thead>
                                <tr><th>Recibo</th><th>Glosa / concepto</th><th>Comprobante</th><th class="text-end">Monto</th><th class="text-end"><span class="visually-hidden">Acciones</span></th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="e in expenses.data" :key="e.id">
                                    <td data-label="Recibo" class="text-nowrap"><span class="cell-code">N.º {{ String(e.receipt_number).padStart(5, '0') }}</span><div class="cell-sub tabular">{{ e.date_label }}</div></td>
                                    <td data-label="Concepto" class="cell-main">
                                        <div class="min-w-0">
                                            <div class="cell-title fw-medium text-truncate">{{ e.description }}</div>
                                            <div class="cell-sub text-truncate">{{ e.category || '—' }}<span v-if="e.expense_type"> · {{ e.expense_type }}</span><span v-if="e.beneficiary"> · {{ e.beneficiary }}</span> · {{ e.cash_box }}</div>
                                            <div class="cell-sub text-truncate"><span v-if="e.branch"><i class="bi bi-shop me-1"></i>{{ e.branch }}</span><span v-if="e.payment_method"> · {{ e.payment_method }}</span><span v-if="e.authorized_by_name"> · Autoriza {{ e.authorized_by_name }}</span></div>
                                        </div>
                                    </td>
                                    <td data-label="Comprobante" class="small">{{ e.document_type }} {{ e.document_number }}<div v-if="e.ruc" class="cell-sub font-monospace">{{ e.ruc }}</div></td>
                                    <td data-label="Monto" class="text-end text-nowrap"><span class="cell-amount" :class="{ 'text-success': e.movement === 'INGRESO' }">{{ e.movement === 'INGRESO' ? '+' : '−' }} {{ money(e.amount, e.currency) }}</span></td>
                                    <td class="cell-actions">
                                        <div class="row-actions">
                                            <a v-if="e.has_voucher" :href="`/petty-cash/${e.id}/voucher`" target="_blank" rel="noopener" class="icon-btn" title="Ver comprobante" aria-label="Ver comprobante"><i class="bi bi-file-earmark-arrow-down"></i></a>
                                            <button type="button" class="icon-btn" title="Editar gasto" aria-label="Editar gasto" @click="openEdit(e)"><i class="bi bi-pencil"></i></button>
                                            <button type="button" class="icon-btn icon-btn-danger" title="Eliminar gasto" aria-label="Eliminar gasto" @click="destroy(e)"><i class="bi bi-trash3"></i></button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!expenses.data.length" class="row-empty">
                                    <td colspan="5">
                                        <div class="dash-empty">
                                            <span class="dash-empty-icon"><i class="bi bi-wallet2"></i></span>
                                            <p class="dash-empty-title">No hay movimientos en este mes</p>
                                            <p class="dash-empty-text">Registra un ingreso o gasto, o impórtalos desde Excel.</p>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <footer class="surface-foot">
                        <span class="small text-body-secondary">{{ expenses.total }} movimiento(s)</span>
                        <Pagination :paginator="expenses" />
                    </footer>
        </section>

            <!-- Importación: mismas reglas del registro manual; todo o nada -->
            <AppModal :show="showImport" title="Importar gastos desde Excel" size="lg" :busy="importForm.processing" @close="showImport = false">
                <template #subtitle>Columnas: Fecha, Tipo de Documento, RUC/Proveedor, Descripción del gasto, Categoría/Centro de Costo, Moneda (soles), Monto Total y Número de Comprobante.
                                    <a href="/petty-cash/template" class="text-nowrap"><i class="bi bi-download me-1"></i>Descargar plantilla</a></template>
                    <form id="pc-import-form" class="row g-3" novalidate @submit.prevent="submitImport">
                            <div class="col-12">
                                <label class="form-label" for="pi-box">Caja *</label>
                                <select id="pi-box" v-model="importForm.cash_box" class="form-select" @change="loadPreview"><option v-for="b in options.cash_boxes" :key="b" :value="b">{{ b }}</option></select>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="pi-file">Archivo (.xlsx, .xls o .csv, máx. 5 MB) *</label>
                                <input id="pi-file" ref="importInput" type="file" accept=".xlsx,.xls,.csv" class="form-control" :class="{ 'is-invalid': importForm.errors.file }" @input="importForm.file = $event.target.files[0]; loadPreview()" />
                            </div>
                            <div v-if="previewing" class="col-12 small text-body-secondary"><span class="spinner-border spinner-border-sm me-1"></span>Revisando el archivo…</div>
                            <div v-if="preview" class="col-12">
                                <div class="preview-stats mb-2">
                                    <div class="concept-card"><div class="concept-card-title"># Registros</div><div class="concept-card-value">{{ preview.count }}</div></div>
                                    <div class="concept-card"><div class="concept-card-title">Total</div><div class="concept-card-value">{{ money(preview.total) }}</div></div>
                                    <div class="concept-card"><div class="concept-card-title">Válidos</div><div class="concept-card-value text-success">{{ preview.valid }}</div></div>
                                    <div class="concept-card"><div class="concept-card-title">No válidos</div><div class="concept-card-value" :class="{ 'text-danger': preview.invalid }">{{ preview.invalid }}</div></div>
                                </div>
                                <div class="table-responsive surface" style="max-height: 260px">
                                    <table class="table table-sm data-table small mb-0 align-middle">
                                        <thead><tr><th>Fila</th><th>Fecha</th><th>Comprobante</th><th>RUC / Proveedor</th><th>Glosa</th><th class="text-end">Monto</th></tr></thead>
                                        <tbody>
                                            <tr v-for="r in preview.rows" :key="r.line" :class="{ 'is-overdue': !r.ok }">
                                                <td>{{ r.line }}</td><td class="text-nowrap">{{ String(r.date || '').includes('-') ? String(r.date).slice(0, 10).split('-').reverse().join('/') : r.date }}</td><td class="text-nowrap">{{ r.document }}</td>
                                                <td>{{ r.beneficiary || r.ruc || '—' }}</td><td>{{ r.description }}</td><td class="text-end">{{ r.amount === null ? '—' : money(r.amount) }}</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                                <div v-if="preview.errors.length" class="alert alert-danger small mt-2 mb-0 py-2">
                                    <div class="fw-semibold mb-1">Corrige estas filas y vuelve a elegir el archivo (no se guardará nada hasta que todas estén bien):</div>
                                    <ul class="mb-0 ps-3"><li v-for="(e, i) in preview.errors" :key="i">{{ e }}</li></ul>
                                </div>
                            </div>
                            <div v-if="importErrors.length" class="col-12">
                                <div class="alert alert-danger small mb-0 py-2">
                                    <div class="fw-semibold mb-1">No se importó nada. Corrige y vuelve a subir:</div>
                                    <ul class="mb-0 ps-3"><li v-for="(e, i) in importErrors" :key="i">{{ e }}</li></ul>
                                </div>
                            </div>
                    </form>
                <template #footer>
                    <button type="button" class="btn btn-light border" @click="showImport = false">Cancelar</button>
                    <button type="submit" form="pc-import-form" class="btn btn-primary" :disabled="importForm.processing || previewing || !preview || preview.invalid > 0 || !preview.count">
                                <span v-if="importForm.processing" class="spinner-border spinner-border-sm me-1"></span>Procesar carga
                    </button>
                </template>
            </AppModal>

            <AppModal :show="showForm" :title="form.id ? 'Editar movimiento' : 'Registrar movimiento'" :subtitle="form.id ? `Recibo N.º ${String(form.receipt_number || '').padStart(5, '0')}` : 'El recibo correlativo se asigna al guardar.'" :busy="form.processing" @close="showForm = false">
                    <form id="pc-expense-form" class="row g-3" novalidate @submit.prevent="submit">
                            <div class="col-sm-6">
                                <label class="form-label" for="pc-branch">Agencia *</label>
                                <select id="pc-branch" v-model="form.branch_id" class="form-select" :class="{ 'is-invalid': form.errors.branch_id }">
                                    <option value="" disabled>Elige…</option>
                                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                                </select>
                                <div class="invalid-feedback">{{ form.errors.branch_id }}</div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="pc-date">Fecha *</label>
                                <input id="pc-date" v-model="form.date" type="date" :max="today" class="form-control" :class="{ 'is-invalid': form.errors.date }" />
                                <div class="invalid-feedback">{{ form.errors.date }}</div>
                            </div>
                            <div class="col-sm-6">
                                <span class="form-label d-block">Usuario</span>
                                <div class="form-control-plaintext py-1">{{ form.id ? form.created_by_name || '—' : page.props.auth?.name }}</div>
                            </div>
                            <div class="col-sm-6">
                                <span class="form-label d-block">Movimiento *</span>
                                <div class="btn-group w-100" role="group" aria-label="Movimiento">
                                    <template v-for="m in options.movements" :key="m">
                                        <input :id="`pc-mov-${m}`" v-model="form.movement" type="radio" class="btn-check" :value="m" />
                                        <label class="btn btn-outline-primary" :for="`pc-mov-${m}`">{{ m === 'INGRESO' ? 'Ingreso' : 'Egreso' }}</label>
                                    </template>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="pc-type">Tipo de gasto *</label>
                                <select id="pc-type" v-model="form.expense_type" class="form-select" :class="{ 'is-invalid': form.errors.expense_type }">
                                    <option value="" disabled>Elige…</option>
                                    <option v-for="t in options.expense_types" :key="t" :value="t">{{ t }}</option>
                                </select>
                                <div class="invalid-feedback">{{ form.errors.expense_type }}</div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="pc-cat">Concepto *</label>
                                <input id="pc-cat" v-model="form.category" class="form-control text-uppercase" list="pc-categories" maxlength="100" :class="{ 'is-invalid': form.errors.category }" placeholder="Elige o escribe uno nuevo" />
                                <datalist id="pc-categories"><option v-for="c in categories" :key="c" :value="c" /></datalist>
                                <div class="invalid-feedback">{{ form.errors.category }}</div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="pc-pay">Medio de pago *</label>
                                <select id="pc-pay" v-model="form.payment_method" class="form-select" :class="{ 'is-invalid': form.errors.payment_method }">
                                    <option v-for="m in options.payment_methods" :key="m" :value="m">{{ m }}</option>
                                </select>
                                <div class="invalid-feedback">{{ form.errors.payment_method }}</div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="pc-box">Caja *</label>
                                <select id="pc-box" v-model="form.cash_box" class="form-select"><option v-for="b in options.cash_boxes" :key="b" :value="b">{{ b }}</option></select>
                            </div>
                            <div class="col-12">
                                <div class="form-check form-switch">
                                    <input id="pc-support" v-model="hasSupport" class="form-check-input" type="checkbox" role="switch" />
                                    <label class="form-check-label" for="pc-support">¿Tiene sustento? <span class="text-body-secondary small">{{ hasSupport ? 'Sí: indica el comprobante' : 'No: se guarda sin comprobante (movilidad, gastos menores)' }}</span></label>
                                </div>
                            </div>
                            <template v-if="hasSupport">
                                <div class="col-sm-5">
                                    <label class="form-label" for="pc-doc">Tipo de documento *</label>
                                    <select id="pc-doc" v-model="form.document_type" class="form-select"><option v-for="d in supportTypes" :key="d" :value="d">{{ d }}</option></select>
                                </div>
                                <div class="col-sm-7">
                                    <label class="form-label" for="pc-docn">Documento (serie y número) *</label>
                                    <input id="pc-docn" v-model.trim="form.document_number" class="form-control font-monospace" maxlength="50" placeholder="001-545646" :class="{ 'is-invalid': form.errors.document_number }" />
                                    <div class="invalid-feedback">{{ form.errors.document_number }}</div>
                                </div>
                            </template>
                            <div class="col-sm-6">
                                <span class="form-label d-block">Cliente / beneficiario</span>
                                <div class="btn-group w-100" role="group" aria-label="Tipo de beneficiario">
                                    <template v-for="t in options.beneficiary_types" :key="t">
                                        <input :id="`pc-ben-${t}`" v-model="form.beneficiary_type" type="radio" class="btn-check" :value="t" />
                                        <label class="btn btn-outline-secondary" :for="`pc-ben-${t}`">{{ t === 'COLABORADOR' ? 'Colaborador' : 'Tercero' }}</label>
                                    </template>
                                </div>
                            </div>
                            <div v-if="form.beneficiary_type === 'COLABORADOR'" class="col-sm-6">
                                <label class="form-label" for="pc-emp">Colaborador *</label>
                                <input id="pc-emp" v-model="employeeQuery" class="form-control" list="pc-employees" placeholder="Busca por nombre o DNI" :class="{ 'is-invalid': form.errors.employee_id }" @change="pickEmployee" />
                                <datalist id="pc-employees"><option v-for="e in employees" :key="e.id" :value="`${e.name}${e.document ? ' · ' + e.document : ''}`" /></datalist>
                                <div class="invalid-feedback">{{ form.errors.employee_id }}</div>
                            </div>
                            <template v-else>
                                <div class="col-sm-6">
                                    <label class="form-label" for="pc-ruc">DNI / RUC</label>
                                    <div class="input-group">
                                        <input id="pc-ruc" v-model.trim="form.ruc" class="form-control font-monospace" :class="{ 'is-invalid': form.errors.ruc }" inputmode="numeric" maxlength="11" />
                                        <button type="button" class="btn btn-outline-secondary" :disabled="looking || ![8, 11].includes(form.ruc.length)" title="Consultar en RENIEC / SUNAT" @click="lookup"><i class="bi bi-search"></i></button>
                                    </div>
                                    <div v-if="form.errors.ruc" class="small text-danger">{{ form.errors.ruc }}</div>
                                    <div v-else-if="lookupMsg" class="small text-body-secondary">{{ lookupMsg }}</div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="pc-ben">Nombre o razón social</label>
                                    <input id="pc-ben" v-model="form.beneficiary" class="form-control" maxlength="150" />
                                </div>
                            </template>
                            <div class="col-12">
                                <label class="form-label" for="pc-desc">Glosa *</label>
                                <textarea id="pc-desc" v-model="form.description" rows="2" class="form-control" :class="{ 'is-invalid': form.errors.description }" maxlength="250" placeholder="Motivo del ingreso o gasto"></textarea>
                                <div class="invalid-feedback">{{ form.errors.description }}</div>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="pc-auth">Autorizado por</label>
                                <select id="pc-auth" v-model="form.authorized_by_id" class="form-select" :class="{ 'is-invalid': form.errors.authorized_by_id }">
                                    <option value="">—</option>
                                    <option v-for="a in authorizers" :key="a.id" :value="a.id">{{ a.name }}</option>
                                </select>
                                <div class="invalid-feedback">{{ form.errors.authorized_by_id }}</div>
                                <div v-if="!authorizers.length" class="form-text">Se configuran en Firmas (apoderados que autorizan pagos).</div>
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label" for="pc-cur">Moneda *</label>
                                <select id="pc-cur" v-model="form.currency" class="form-select"><option v-for="(label, code) in options.currencies" :key="code" :value="code">{{ label }}</option></select>
                            </div>
                            <div class="col-sm-8">
                                <label class="form-label" for="pc-amount">Monto *</label>
                                <input id="pc-amount" v-model="form.amount" type="number" min="0" step="0.01" class="form-control" :class="{ 'is-invalid': form.errors.amount }" />
                                <div class="invalid-feedback">{{ form.errors.amount }}</div>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="pc-file">Foto o PDF del comprobante (máx. 5 MB){{ form.id ? ' — reemplaza el actual' : '' }}</label>
                                <input id="pc-file" ref="fileInput" type="file" accept=".pdf,image/*" class="form-control" :class="{ 'is-invalid': form.errors.voucher }" @input="form.voucher = $event.target.files[0]" />
                                <div class="invalid-feedback">{{ form.errors.voucher }}</div>
                            </div>
                    </form>
                <template #footer>
                    <button type="button" class="btn btn-light border" @click="showForm = false">Cancelar</button>
                    <button type="submit" form="pc-expense-form" class="btn btn-primary" :disabled="form.processing">
                                <span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span>{{ form.id ? 'Guardar cambios' : 'Registrar' }}
                    </button>
                </template>
            </AppModal>
    </AppLayout>
</template>
