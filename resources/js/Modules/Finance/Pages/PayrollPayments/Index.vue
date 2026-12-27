<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import AppModal from '@/Modules/Core/Components/AppModal.vue';
import { useConfirm } from '@/Modules/Core/Composables/useConfirm';
import { useTenantPicker } from '@/Modules/Core/Composables/useTenantPicker';
import { money } from '@/Modules/Core/format';

const props = defineProps({
    period: { type: String, required: true },
    payments: { type: Array, default: () => [] },
    summary: { type: Object, default: () => ({ employees: 0, accumulated: 0, to_pay: 0 }) },
    can: { type: Object, default: () => ({}) },
    totals: { type: Object, default: () => ({}) },
    missing: { type: Array, default: () => [] },
    concepts: { type: Object, required: true },
    periods: { type: Array, default: () => [] },
    today: { type: String, required: true },
    staff: { type: Array, default: () => [] },
    concept: { type: String, default: 'HABERES' },
    draft: { type: Object, default: () => ({ version: 0, saved: null }) },
    cuts: { type: Array, default: () => [] },
});

const { ensureTenant } = useTenantPicker();
const { ask } = useConfirm();

// Estado de cada pago con los tonos del sistema
const tone = { 'Por programar': 'tone-neutral', Programado: 'tone-brand', Autorizado: 'tone-blue', Amortizado: 'tone-amber', Pagado: 'tone-emerald' };

const showImport = ref(false);
const fileInput = ref(null);
const form = useForm({ file: null, period: props.period, concept: 'HABERES' });
const errors = computed(() => [form.errors.file, form.errors.period, form.errors.concept].filter(Boolean).flatMap((e) => e.split('\n')));
function open() {
    if (!ensureTenant({ message: 'La planilla se importa en una empresa.' })) return;
    form.reset();
    form.period = props.period;
    form.concept = props.concept;
    form.clearErrors();
    if (fileInput.value) fileInput.value.value = '';
    showImport.value = true;
}
function submit() {
    form.post('/payroll-payments/import', { preserveScroll: true, forceFormData: true, onSuccess: () => (showImport.value = false) });
}
const go = (period, concept = props.concept) => router.get('/payroll-payments', { period, concept }, { preserveState: true, replace: true });

// ---------------------------------------------------------------- grilla ADJ1: editar, generar y programar
// Personal sin el pago del periodo: monto, banco, cuenta y CCI editables (en blanco no cambia la cuenta del legajo)
const picked = ref([]);
const grid = useForm({ period: props.period, concept: props.concept, version: 0, rows: [] });
// Al aprobar una cuenta llega la lista otra vez: lo que ya se escribió en la grilla no se pierde (si la planilla cambió, mandan los montos guardados)
const toLines = (staff, typed = {}) => staff.map((s) => ({ ...s, bank_name: '', bank_account_number: '', interbank_code: '', amount: s.amount ?? '', ...typed[s.employee_id] }));
const lines = ref(toLines(props.staff));
const sheetKey = () => `${props.period}|${props.concept}|${props.draft.version}|${props.cuts.map((c) => c.id + c.status)}`;
let shown = sheetKey();
// Al generar, cambiar de periodo o de concepto llegan otros datos: la grilla y lo marcado se rehacen
watch(() => props.staff, (staff) => {
    const now = sheetKey();
    const typed = now === shown ? Object.fromEntries(lines.value.map((l) => [l.employee_id, { amount: l.amount, bank_name: l.bank_name, bank_account_number: l.bank_account_number, interbank_code: l.interbank_code }])) : {};
    if (now !== shown) grid.clearErrors();
    shown = now;
    lines.value = toLines(staff, typed);
});
watch(() => props.payments, () => { picked.value = []; });
const toGenerate = computed(() => lines.value.filter((l) => Number(l.amount) > 0));
const gridTotal = computed(() => toGenerate.value.reduce((s, l) => s + Number(l.amount), 0));
// Hoja de planilla: guardar el borrador, cortar (se cierra) y generar los pagos con los montos cortados
async function saveSheet(cut) {
    if (!ensureTenant({ message: 'La planilla se prepara en una empresa.' })) return;
    if (cut && !(await ask({ title: '¿Hacer el corte?', message: `${toGenerate.value.length} colaborador(es) por ${money(gridTotal.value)}. La planilla se cierra con estos montos; lo que cambies después va al siguiente corte.`, confirmText: 'Sí, cortar', icon: 'bi bi-scissors' }))) return;
    grid.period = props.period;
    grid.concept = props.concept;
    grid.version = props.draft.version;
    grid.rows = lines.value.map((l) => ({ employee_id: l.employee_id, amount: l.amount, bank_name: l.bank_name, bank_account_number: l.bank_account_number, interbank_code: l.interbank_code }));
    grid.post(cut ? '/payroll-payments/sheets/cut' : '/payroll-payments/sheets', { preserveScroll: true });
}
const opened = ref([]);
const generating = ref(null);
const generation = useForm({ due_date: props.today });
function openGenerate(c) {
    generation.reset();
    generation.clearErrors();
    generating.value = c;
}
const generate = () => generation.post(`/payroll-payments/sheets/${generating.value.id}/generate`, { preserveScroll: true, onSuccess: () => (generating.value = null) });
const reopening = ref(null);
const reopen = useForm({ reason: '' });
function openReopen(c) {
    reopen.reset();
    reopen.clearErrors();
    reopening.value = c;
}
const submitReopen = () => reopen.post(`/payroll-payments/sheets/${reopening.value.id}/reopen`, { preserveScroll: true, onSuccess: () => (reopening.value = null) });
// El error es de quien se envió en esa posición, aunque después cambien los montos y con ellos la lista
const rowError = (l) => {
    const i = grid.rows.findIndex((r) => r.employee_id === l.employee_id);
    return i < 0 ? null : ['employee_id', 'amount', 'bank_account_number', 'interbank_code'].map((f) => grid.errors[`rows.${i}.${f}`]).find(Boolean);
};
// Cuenta del legajo: RR. HH. la aprueba u observa aquí mismo (misma revisión que en el legajo); aprobada, no se vuelve a pedir mientras no cambie
const ACCOUNT = { none: ['Sin cuenta', 'tone-rose'], pending: ['Cuenta por aprobar', 'tone-amber'], rejected: ['Cuenta observada', 'tone-rose'], verified: ['Cuenta aprobada', 'tone-emerald'] };
const reviewing = ref(null);
const accountReview = useForm({ decision: 'verified', reason: '' });
function openReview(l) {
    accountReview.reset();
    accountReview.clearErrors();
    reviewing.value = l;
}
function reviewAccount(decision) {
    accountReview.decision = decision;
    accountReview.post(`/employees/${reviewing.value.employee_id}/file/payment-review`, { preserveScroll: true, preserveState: true,
        onSuccess: () => {
            grid.clearErrors(`rows.${grid.rows.findIndex((r) => r.employee_id === reviewing.value.employee_id)}.employee_id`);
            reviewing.value = null;
        } });
}
// Selección de a quién pagar: SUELDOS A PAGAR es la suma en vivo de los marcados
const schedulable = computed(() => props.payments.filter((p) => p.can_schedule));
const toPay = computed(() => props.payments.filter((p) => picked.value.includes(p.installment_id)).reduce((s, p) => s + p.amount - p.paid, 0));
const allPicked = computed({
    get: () => schedulable.value.length > 0 && schedulable.value.every((p) => picked.value.includes(p.installment_id)),
    set: (v) => { picked.value = v ? schedulable.value.map((p) => p.installment_id) : []; },
});
const showSchedule = ref(false);
const scheduling = useForm({ ids: [] });
function schedule() {
    scheduling.ids = picked.value;
    scheduling.post('/payroll-payments/schedule', { preserveScroll: true, onSuccess: () => { showSchedule.value = false; picked.value = []; } });
}

// MES y AÑO como en sisgere FrmRegrrhh › Planilla
const MONTHS = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SETIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];
const year = computed(() => Number(props.period.slice(0, 4)));
const month = computed(() => props.period.slice(5, 7));
const years = computed(() => {
    const now = Number(props.today.slice(0, 4));
    const list = new Set([...props.periods.map((p) => Number(p.slice(0, 4))), now - 1, now, now + 1, year.value]);
    return [...list].sort((a, b) => b - a);
});
const setPeriod = (y, m) => go(`${y}-${m}`);
</script>

<template>
    <AppLayout title="Pagos de RRHH">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Pagos de RRHH</h1>
                <p class="page-subtitle">Prepara la planilla o impórtala, haz el corte y genera los pagos: cada colaborador pasa a Tesorería como una orden de pago, a la cuenta verificada de su legajo.</p>
            </div>
            <div class="page-actions">
                <Link v-if="can.employees" href="/employees" class="btn btn-light border"><i class="bi bi-people me-1"></i>Colaboradores</Link>
                <a v-if="can.employees" :href="`/finance-reports/employees?from=${today}&to=${today}&regime=all`" class="btn btn-light border" title="Listado de colaboradores en Excel (Crcolaboradores)"><i class="bi bi-printer me-1"></i>Reportes</a>
                <Link v-if="can.requisitions" href="/requisitions?kind=payment" class="btn btn-light border"><i class="bi bi-journal-text me-1"></i>Requerimientos</Link>
                <Link v-if="can.requisitions" href="/requisitions/create?kind=SEGUROS" class="btn btn-light border" title="Seguros y otros pagos: sin productos ni cotización"><i class="bi bi-plus-lg me-1"></i>Requerimiento de pago</Link>
                <button type="button" class="btn btn-primary" @click="open"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Importar planilla</button>
            </div>
        </header>

        <!-- Periodo: MES y AÑO como en sisgere FrmRegrrhh › Planilla, más los periodos con datos -->
        <section class="surface mb-3">
            <div class="filter-row border-0">
                <div class="period-field">
                    <label class="form-label mb-1" for="pp-month">Mes</label>
                    <select id="pp-month" class="form-select" :value="month" @change="setPeriod(year, $event.target.value)">
                        <option v-for="(m, i) in MONTHS" :key="m" :value="String(i + 1).padStart(2, '0')">{{ m }}</option>
                    </select>
                </div>
                <div class="period-field">
                    <label class="form-label mb-1" for="pp-year">Año</label>
                    <select id="pp-year" class="form-select" :value="year" @change="setPeriod($event.target.value, month)">
                        <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
                    </select>
                </div>
                <div class="period-field">
                    <label class="form-label mb-1" for="pp-concept-filter">Concepto</label>
                    <select id="pp-concept-filter" class="form-select" :value="concept" @change="go(period, $event.target.value)">
                        <option v-for="(label, key) in concepts" :key="key" :value="key">{{ label }}</option>
                    </select>
                </div>
                <div v-if="periods.length" class="seg-tabs align-self-end" role="tablist" aria-label="Periodos con planilla">
                    <button v-for="p in periods" :key="p" type="button" role="tab" class="seg-tab" :class="{ 'is-active': p === period }" :aria-selected="p === period" @click="go(p)">{{ p }}</button>
                </div>
                <Link v-if="can.treasury" href="/treasury" class="btn btn-sm btn-link ms-auto align-self-end">Ir a Tesorería <i class="bi bi-arrow-right"></i></Link>
            </div>
        </section>

        <section class="dash-kpis dash-kpis-3" aria-label="Resumen del periodo">
            <article class="dash-kpi-card">
                <div class="dash-kpi-top"><span class="dash-kpi-label">NRO COLABORADORES</span><span class="dash-kpi-icon tone-brand"><i class="bi bi-people"></i></span></div>
                <div class="dash-kpi-value">{{ summary.employees }}</div>
            </article>
            <article class="dash-kpi-card">
                <div class="dash-kpi-top"><span class="dash-kpi-label">SUELDO ACUMULADO</span><span class="dash-kpi-icon tone-emerald"><i class="bi bi-wallet2"></i></span></div>
                <div class="dash-kpi-value kpi-money">{{ money(summary.accumulated) }}</div>
            </article>
            <article class="dash-kpi-card">
                <div class="dash-kpi-top"><span class="dash-kpi-label">SUELDOS A PAGAR</span><span class="dash-kpi-icon tone-rose"><i class="bi bi-hourglass-split"></i></span></div>
                <div class="dash-kpi-value kpi-money">{{ money(toPay) }}</div>
                <div class="cell-sub">{{ picked.length }} marcado(s) · pendiente del periodo {{ money(summary.to_pay) }}</div>
            </article>
        </section>

        <!-- Totales por concepto -->
        <div v-if="Object.keys(totals).length" class="concept-grid mb-3">
            <div v-for="(t, c) in totals" :key="c" class="concept-card">
                <div class="concept-card-title">{{ concepts[c] }}</div>
                <div class="concept-card-value">{{ money(t.total) }}</div>
                <div class="cell-sub">{{ t.count }} colaborador(es) · pagado {{ money(t.paid) }}</div>
                <div class="dash-meter mt-2" role="presentation"><span class="dash-meter-fill tone-emerald" :style="{ width: `${t.total > 0 ? Math.min(100, (t.paid / t.total) * 100) : 0}%` }"></span></div>
            </div>
        </div>

                <!-- Cortes del periodo: cerrados, con quién y cuándo -->
                <section v-for="c in cuts" :key="c.id" class="surface mb-3">
                    <div class="surface-toolbar flex-wrap">
                        <div>
                            <span class="small fw-semibold">Corte N.º {{ c.number }} · {{ c.rows.length }} colaborador(es) · {{ money(c.total) }}</span>
                            <span class="status-pill ms-2" :class="c.status === 'cut' ? 'tone-amber' : 'tone-emerald'">{{ c.status === 'cut' ? 'Cortada' : 'Pagos generados' }}</span>
                            <div class="cell-sub">Corte: {{ c.cut }}<template v-if="c.generated"> · Pagos: {{ c.generated }}</template></div>
                        </div>
                        <div class="ms-auto d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-sm btn-light border" :aria-expanded="opened.includes(c.id)" @click="opened = opened.includes(c.id) ? opened.filter((i) => i !== c.id) : [...opened, c.id]">{{ opened.includes(c.id) ? 'Ocultar' : 'Ver detalle' }}</button>
                            <template v-if="c.status === 'cut' && can.cut">
                                <button type="button" class="btn btn-sm btn-light border" @click="openReopen(c)"><i class="bi bi-unlock me-1"></i>Reabrir</button>
                                <button type="button" class="btn btn-sm btn-success" @click="openGenerate(c)"><i class="bi bi-gear me-1"></i>Generar pagos</button>
                            </template>
                        </div>
                    </div>
                    <div v-if="opened.includes(c.id)" class="table-responsive" style="max-height: 320px">
                        <table class="table table-sm data-table align-middle mb-0">
                            <thead><tr><th>Colaborador</th><th>DNI</th><th class="text-end">Monto</th></tr></thead>
                            <tbody><tr v-for="r in c.rows" :key="r.id"><td>{{ r.employee || '—' }}</td><td>{{ r.dni }}</td><td class="text-end">{{ money(r.amount) }}</td></tr></tbody>
                        </table>
                    </div>
                </section>

                <section v-if="lines.length" class="surface mb-3">
                    <div class="surface-toolbar flex-wrap">
                        <div>
                            <span class="small fw-semibold">Preparar planilla de {{ concepts[concept] }} en {{ period }} ({{ lines.length }})</span>
                            <span v-if="draft.version" class="status-pill tone-neutral ms-2">Borrador</span>
                            <div v-if="draft.saved" class="cell-sub">Guardado por {{ draft.saved }}</div>
                            <div class="cell-sub">Al empezar sale el monto del periodo anterior; corrige lo que cambie. Solo se paga a quien tenga monto. Banco, cuenta y CCI en blanco dejan los del legajo; lo que escribas se guarda en el legajo verificado por RRHH.</div>
                        </div>
                        <div class="ms-auto d-flex flex-wrap align-items-center gap-2">
                            <span class="small text-nowrap">{{ toGenerate.length }} con monto · <strong>{{ money(gridTotal) }}</strong></span>
                            <button type="button" class="btn btn-sm btn-light border" :disabled="grid.processing" @click="saveSheet(false)"><i class="bi bi-save me-1"></i>Guardar borrador</button>
                            <button v-if="can.cut" type="button" class="btn btn-sm btn-primary" :disabled="grid.processing || !toGenerate.length" @click="saveSheet(true)">
                                <span v-if="grid.processing" class="spinner-border spinner-border-sm me-1"></span><i v-else class="bi bi-scissors me-1"></i>Hacer corte
                            </button>
                        </div>
                    </div>
                    <div v-if="grid.errors.rows" class="alert alert-danger small m-2 py-2">{{ grid.errors.rows }}</div>
                    <div class="table-responsive" style="max-height: 420px">
                        <table class="table table-sm data-table align-middle mb-0">
                            <thead><tr><th>Colaborador</th><th>Sede</th><th>Cargo</th><th style="width: 130px" class="text-end">Monto a depositar</th><th>Correo</th><th style="min-width: 130px">Banco</th><th style="min-width: 170px">Nro. cuenta</th><th style="min-width: 200px">CCI</th></tr></thead>
                            <tbody>
                                <tr v-for="l in lines" :key="l.employee_id" :class="{ 'is-overdue': rowError(l) }">
                                    <td>
                                        <div class="cell-title">{{ l.employee }}</div>
                                        <div class="cell-sub">DNI {{ l.dni }}<span class="status-pill ms-1" :class="ACCOUNT[l.account_status][1]" :title="l.account_status !== 'pending' && l.reviewed ? `Revisó ${l.reviewed}` : ''">{{ ACCOUNT[l.account_status][0] }}</span></div>
                                        <div v-if="can.verify && !['none', 'verified'].includes(l.account_status)" class="small">
                                            <button v-if="l.can_verify" type="button" class="btn btn-link btn-sm p-0" @click="openReview(l)">Revisar y aprobar cuenta</button>
                                        </div>
                                        <div v-if="can.verify && l.account_status === 'none'" class="cell-sub">Escribe su banco y su cuenta en esta fila, o complétala en su <Link :href="`/employees/${l.employee_id}/file`">legajo</Link>.</div>
                                        <div v-if="rowError(l)" class="small text-danger">{{ rowError(l) }}</div>
                                    </td>
                                    <td class="small">{{ l.branch || '—' }}<div class="cell-sub">{{ l.city }}</div></td>
                                    <td class="small">{{ l.position || '—' }}</td>
                                    <td><input v-model="l.amount" type="number" min="0" step="0.01" class="form-control form-control-sm text-end" placeholder="0.00" :aria-label="`Monto de ${l.employee}`" /></td>
                                    <td class="small">{{ l.email || '—' }}</td>
                                    <td><input v-model.trim="l.bank_name" class="form-control form-control-sm" maxlength="100" :placeholder="l.bank || 'Banco'" :aria-label="`Banco de ${l.employee}`" /></td>
                                    <td><input v-model.trim="l.bank_account_number" class="form-control form-control-sm font-monospace" inputmode="numeric" maxlength="30" :placeholder="l.account || 'Cuenta'" :aria-label="`Cuenta de ${l.employee}`" /></td>
                                    <td><input v-model.trim="l.interbank_code" class="form-control form-control-sm font-monospace" inputmode="numeric" maxlength="30" :placeholder="l.cci || 'CCI'" :aria-label="`CCI de ${l.employee}`" /></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
                <section class="surface">
                    <div class="surface-toolbar">
                        <span class="small fw-semibold">Pagos generados del periodo</span>
                        <button type="button" class="btn btn-sm btn-primary ms-auto" :disabled="!picked.length" @click="showSchedule = true"><i class="bi bi-calendar-check me-1"></i>Programar pago ({{ picked.length }})</button>
                    </div>
                    <div class="table-responsive">
                        <table class="table data-table table-cards align-middle mb-0">
                            <thead><tr><th style="width: 2.5rem"><input v-model="allPicked" class="form-check-input" type="checkbox" :disabled="!schedulable.length" aria-label="Marcar todos los que se pueden programar" /></th><th># Operación</th><th>Colaborador</th><th>Orden Pago</th><th>F. Prog</th><th>F. Pago</th><th>Sede</th><th>Ciudad</th><th>Cargo</th><th class="text-end">Monto a depositar</th><th>Correo</th><th>Banco</th><th>CCI</th><th>Estado</th></tr></thead>
                            <tbody>
                                <tr v-for="p in payments" :key="p.id">
                                    <td><input v-if="p.can_schedule" v-model="picked" class="form-check-input" type="checkbox" :value="p.installment_id" :aria-label="`Marcar a ${p.employee}`" /></td>
                                    <td data-label="# Operación" class="text-nowrap"><span class="cell-code">{{ p.code }}</span></td>
                                    <td data-label="Colaborador" class="cell-main">
                                        <div class="min-w-0">
                                            <div class="cell-title">{{ p.employee }}</div>
                                            <div class="cell-sub">DNI {{ p.dni }} · {{ concepts[p.concept] }}</div>
                                        </div>
                                    </td>
                                    <td data-label="Orden Pago" class="text-nowrap">
                                        <a v-if="p.order && can.treasury" :href="`/treasury/installments/${p.installment_id}/op.pdf`" target="_blank" rel="noopener" class="cell-code">{{ p.order }}</a>
                                        <span v-else class="cell-sub font-monospace">{{ p.order || '—' }}</span>
                                    </td>
                                    <td data-label="F. Prog" class="text-nowrap tabular">{{ p.scheduled_for || '—' }}</td>
                                    <td data-label="F. Pago" class="text-nowrap tabular">{{ p.paid_at || '—' }}</td>
                                    <td data-label="Sede">{{ p.branch || '—' }}</td>
                                    <td data-label="Ciudad">{{ p.city || '—' }}</td>
                                    <td data-label="Cargo">{{ p.position || '—' }}</td>
                                    <td data-label="Monto" class="text-end text-nowrap">
                                        <div class="cell-amount">{{ money(p.amount) }}</div>
                                        <div v-if="p.paid && p.status !== 'Pagado'" class="cell-sub">pagado {{ money(p.paid) }}</div>
                                    </td>
                                    <td data-label="Correo" class="small">{{ p.email || '—' }}</td>
                                    <td data-label="Banco">{{ p.bank || '—' }}</td>
                                    <td data-label="CCI" class="text-nowrap">
                                        <span class="font-monospace small">{{ p.cci || '—' }}</span>
                                        <span v-if="!p.verified" class="status-pill tone-amber ms-1">Sin verificar</span>
                                    </td>
                                    <td data-label="Estado"><span class="status-pill" :class="tone[p.status] || 'tone-neutral'">{{ p.status }}</span></td>
                                </tr>
                                <tr v-if="!payments.length" class="row-empty">
                                    <td colspan="14">
                                        <div class="dash-empty">
                                            <span class="dash-empty-icon"><i class="bi bi-people"></i></span>
                                            <p class="dash-empty-title">No hay pagos de RRHH en {{ period }}</p>
                                            <p class="dash-empty-text">Prepara la planilla, haz el corte y genera los pagos.</p>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section v-if="missing.length" class="surface mt-3">
                    <header class="surface-head">
                        <div>
                            <h2 class="surface-title"><i class="bi bi-person-dash me-1 text-warning"></i>Activos que no están en la planilla de haberes ({{ missing.length }})</h2>
                            <p class="surface-sub">Revisa si falta incluirlos en el Excel del periodo.</p>
                        </div>
                    </header>
                    <div class="surface-pad d-flex flex-wrap gap-2">
                        <span v-for="m in missing" :key="m.dni" class="status-pill tone-neutral">{{ m.name }} · {{ m.dni }}</span>
                    </div>
                </section>

            <AppModal :show="showImport" title="Importar planilla" :busy="form.processing" @close="showImport = false">
                <template #subtitle>Columnas: DNI, Colaborador y Monto neto a pagar. Los montos se cargan en el borrador para revisarlos antes del corte. Todo o nada: si una fila falla no se importa ninguna.
                    <a href="/payroll-payments/template" class="text-nowrap"><i class="bi bi-download me-1"></i>Descargar plantilla</a></template>
                    <form id="pp-import-form" class="row g-3" novalidate @submit.prevent="submit">
                            <div class="col-sm-6">
                                <label class="form-label" for="pp-period">Periodo *</label>
                                <input id="pp-period" v-model="form.period" type="month" class="form-control" />
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="pp-concept">Concepto *</label>
                                <select id="pp-concept" v-model="form.concept" class="form-select"><option v-for="(label, key) in concepts" :key="key" :value="key">{{ label }}</option></select>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="pp-file">Archivo (.xlsx, .xls o .csv) *</label>
                                <input id="pp-file" ref="fileInput" type="file" accept=".xlsx,.xls,.csv" class="form-control" @input="form.file = $event.target.files[0]" />
                            </div>
                            <div v-if="errors.length" class="col-12">
                                <div class="alert alert-danger small mb-0 py-2">
                                    <div class="fw-semibold mb-1">No se importó nada. Corrige y vuelve a subir:</div>
                                    <ul class="mb-0 ps-3"><li v-for="(e, i) in errors" :key="i">{{ e }}</li></ul>
                                </div>
                            </div>
                    </form>
                <template #footer>
                    <button type="button" class="btn btn-light border" @click="showImport = false">Cancelar</button>
                    <button type="submit" form="pp-import-form" class="btn btn-primary" :disabled="form.processing || !form.file">
                        <span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span>Cargar en la planilla
                    </button>
                </template>
            </AppModal>
            <AppModal :show="!!generating" title="Generar pagos" :busy="generation.processing" @close="generating = null">
                <template v-if="generating">
                    <p class="mb-3">Corte N.º {{ generating.number }}: {{ generating.rows.length }} pago(s) por <strong>{{ money(generating.total) }}</strong>, con los montos exactos del corte.</p>
                    <label class="form-label" for="pp-due">Fecha de pago *</label>
                    <input id="pp-due" v-model="generation.due_date" type="date" class="form-control" :class="{ 'is-invalid': generation.errors.due_date }" />
                    <div class="invalid-feedback">{{ generation.errors.due_date }}</div>
                    <div v-if="generation.errors.sheet" class="alert alert-danger small mt-3 mb-0 py-2">
                        <div class="fw-semibold mb-1">No se generó ningún pago:</div>
                        <ul class="mb-1 ps-3"><li v-for="(e, i) in generation.errors.sheet.split('\n')" :key="i">{{ e }}</li></ul>
                        Corrígelo o reabre el corte.
                    </div>
                </template>
                <template #footer>
                    <button type="button" class="btn btn-light border" @click="generating = null">Cancelar</button>
                    <button type="button" class="btn btn-success" :disabled="generation.processing || !generation.due_date" @click="generate">Generar pagos</button>
                </template>
            </AppModal>
            <AppModal :show="!!reopening" title="Reabrir corte" :busy="reopen.processing" @close="reopening = null">
                <p class="mb-3">La planilla vuelve a borrador para corregirla y cortarla de nuevo. Queda registrado quién la reabrió y por qué.</p>
                <label class="form-label" for="pp-reopen">Motivo *</label>
                <input id="pp-reopen" v-model="reopen.reason" class="form-control" maxlength="255" :class="{ 'is-invalid': reopen.errors.reason }" />
                <div class="invalid-feedback">{{ reopen.errors.reason }}</div>
                <template #footer>
                    <button type="button" class="btn btn-light border" @click="reopening = null">Cancelar</button>
                    <button type="button" class="btn btn-primary" :disabled="reopen.processing || !reopen.reason.trim()" @click="submitReopen">Reabrir</button>
                </template>
            </AppModal>
            <AppModal :show="!!reviewing" title="Revisar cuenta" :busy="accountReview.processing" @close="reviewing = null">
                <template v-if="reviewing">
                    <dl class="row small mb-3">
                        <dt class="col-4 text-body-secondary fw-normal">Colaborador</dt><dd class="col-8 fw-semibold">{{ reviewing.employee }} <span class="cell-sub">DNI {{ reviewing.dni }}</span></dd>
                        <dt class="col-4 text-body-secondary fw-normal">Banco</dt><dd class="col-8">{{ reviewing.bank || '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">Cuenta</dt><dd class="col-8 font-monospace">{{ reviewing.account || '—' }}</dd>
                        <dt class="col-4 text-body-secondary fw-normal">CCI</dt><dd class="col-8 font-monospace">{{ reviewing.cci || '—' }}</dd>
                        <template v-if="reviewing.account_status === 'rejected'"><dt class="col-4 text-body-secondary fw-normal">Observada</dt><dd class="col-8">{{ reviewing.rejection }}<span class="cell-sub d-block">{{ reviewing.reviewed }}</span></dd></template>
                    </dl>
                    <label class="form-label small" for="pp-reason">Motivo (solo si la observas)</label>
                    <input id="pp-reason" v-model="accountReview.reason" class="form-control" maxlength="255" :class="{ 'is-invalid': accountReview.errors.reason }" />
                    <div class="invalid-feedback">{{ accountReview.errors.reason }}</div>
                    <p class="small text-body-secondary mt-3 mb-0">Aprobada, se paga a esta cuenta sin volver a pedirlo mientras no cambie. Queda registrado quién la aprobó y cuándo. <Link :href="`/employees/${reviewing.employee_id}/file`">Ver legajo</Link></p>
                </template>
                <template #footer>
                    <button type="button" class="btn btn-outline-danger me-auto" :disabled="accountReview.processing" @click="reviewAccount('rejected')">Observar</button>
                    <button type="button" class="btn btn-light border" @click="reviewing = null">Cancelar</button>
                    <button type="button" class="btn btn-primary" :disabled="accountReview.processing" @click="reviewAccount('verified')">Aprobar cuenta</button>
                </template>
            </AppModal>
            <AppModal :show="showSchedule" title="Programar pago" :busy="scheduling.processing" @close="showSchedule = false">
                <p class="mb-2">{{ picked.length }} colaborador(es) por <strong>{{ money(toPay) }}</strong>.</p>
                <p class="mb-0 small text-body-secondary">Fecha de programación: <strong>hoy ({{ today.split('-').reverse().join('/') }})</strong>, el mismo día, para que la persona designada lo autorice y Tesorería haga el depósito. Al depositar, cada colaborador recibe un correo con el monto, el banco y el número de operación.</p>
                <div v-if="scheduling.errors.ids" class="small text-danger mt-2">{{ scheduling.errors.ids }}</div>
                <template #footer>
                    <button type="button" class="btn btn-light border" @click="showSchedule = false">Cancelar</button>
                    <button type="button" class="btn btn-primary" :disabled="scheduling.processing" @click="schedule">Programar para hoy</button>
                </template>
            </AppModal>
    </AppLayout>
</template>
