<script setup>
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import Pagination from '@/Modules/Core/Components/Pagination.vue';
import { useTenantPicker } from '@/Modules/Core/Composables/useTenantPicker';
import { money } from '@/Modules/Core/format';

const props = defineProps({
    requisitions: { type: Object, required: true },
    stages: { type: Object, required: true },
    totals: { type: Object, default: () => ({}) },
    filters: { type: Object, default: () => ({}) },
    can_create: { type: Boolean, default: false },
    company_code: { type: String, default: null },
    can_edit_code: { type: Boolean, default: false },
    agencies: { type: Array, default: () => [] },
    can_vouchers: { type: Boolean, default: false },
});

// Estado de pago (informe Esolutionsnet 5.2): verde cancelado, ámbar pago parcial, gris pendiente
const PAY = { cancelado: ['Cancelado', 'tone-emerald', 'check-circle-fill'], parcial: ['P. Parcial', 'tone-amber', 'exclamation-triangle-fill'], pendiente: ['Pendiente', 'tone-neutral', 'clock'] };

// Abreviatura [EMPRESA] de los correlativos RQ/OC (los ya emitidos no cambian)
const codeForm = useForm({ code: props.company_code || '' });
const editingCode = ref(false);
function saveCode() {
    codeForm.put('/requisitions/company-code', { preserveScroll: true, onSuccess: () => { editingCode.value = false; } });
}
function cancelCode() {
    editingCode.value = false;
    codeForm.code = props.company_code || '';
    codeForm.clearErrors();
}

const { ensureTenant } = useTenantPicker();
const search = ref(props.filters.search || '');
// Desde / Hasta por fecha del requerimiento (sisgere FrmReq › Buscar)
const from = ref(props.filters.from || '');
const to = ref(props.filters.to || '');

let timer = null;
function go(params) {
    router.get('/requisitions', { search: search.value || undefined, stage: props.filters.stage || undefined, from: from.value || undefined, to: to.value || undefined,
        payment: props.filters.payment || undefined, kind: props.filters.kind || undefined, agency: props.filters.agency || undefined, ...params }, { preserveState: true, replace: true });
}
function onSearch() {
    clearTimeout(timer);
    timer = setTimeout(() => go({}), 300);
}

function create() {
    if (ensureTenant({ message: 'El requerimiento se registra en una empresa.' })) router.get('/requisitions/create');
}

// Color de cada etapa con los tonos del sistema (Requisition::STAGES trae el color de Bootstrap)
const TONES = { warning: 'amber', info: 'blue', primary: 'brand', success: 'emerald', dark: 'neutral', danger: 'rose', secondary: 'neutral' };
const tone = (stage) => `tone-${TONES[props.stages[stage]?.[1]] || 'neutral'}`;
const filtered = () => props.filters.search || props.filters.stage || props.filters.from || props.filters.to || props.filters.payment || props.filters.kind || props.filters.agency;
</script>

<template>
    <AppLayout title="Requerimientos y compras">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Requerimientos y compras</h1>
                <p class="page-subtitle">Solicitud, aprobación, cotización y orden de compra o servicio.</p>
            </div>
            <div class="page-actions align-items-center">
                <div v-if="company_code" class="small">
                    <form v-if="editingCode" class="d-flex align-items-start gap-1" @submit.prevent="saveCode">
                        <div>
                            <input v-model="codeForm.code" maxlength="2" aria-label="Abreviatura de la empresa" class="form-control form-control-sm text-uppercase font-monospace" style="width: 4rem"
                                   :class="{ 'is-invalid': codeForm.errors.code }">
                            <div class="invalid-feedback">{{ codeForm.errors.code }}</div>
                        </div>
                        <button class="btn btn-sm btn-primary" :disabled="codeForm.processing">Guardar</button>
                        <button type="button" class="btn btn-sm btn-light border" @click="cancelCode">Cancelar</button>
                    </form>
                    <span v-else class="text-body-secondary d-inline-flex align-items-center gap-1">
                        Abreviatura en correlativos <span class="status-pill tone-neutral font-monospace">{{ company_code }}</span>
                        <button v-if="can_edit_code" type="button" class="icon-btn" aria-label="Editar abreviatura" title="Editar abreviatura" @click="editingCode = true"><i class="bi bi-pencil"></i></button>
                    </span>
                </div>
                <button v-if="can_create" type="button" class="btn btn-primary" @click="create">
                    <i class="bi bi-plus-lg me-1"></i>Nuevo requerimiento
                </button>
            </div>
        </header>

        <section class="surface">
            <div class="surface-toolbar">
                <div class="seg-tabs" role="tablist" aria-label="Etapas">
                    <button type="button" role="tab" class="seg-tab" :class="{ 'is-active': !filters.stage }" :aria-selected="!filters.stage" @click="go({ stage: undefined })">
                        Todos <span class="count-pill">{{ Object.values(totals).reduce((a, b) => a + b, 0) }}</span>
                    </button>
                    <button v-for="(s, key) in stages" :key="key" type="button" role="tab" class="seg-tab" :class="{ 'is-active': filters.stage === key }"
                        :aria-selected="filters.stage === key" @click="go({ stage: key })">
                        {{ s[0] }} <span class="count-pill" :class="filters.stage === key ? tone(key) : ''">{{ totals[key] || 0 }}</span>
                    </button>
                </div>
            </div>

            <div class="filter-row">
                <div class="search-field">
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input v-model="search" type="search" class="form-control" placeholder="Buscar por N.º, glosa, solicitante, proveedor, RUC u orden" aria-label="Buscar requerimiento" @input="onSearch" />
                </div>
                <div class="range-field" role="group" aria-label="Fecha del requerimiento">
                    <input v-model="from" type="date" class="form-control" aria-label="Desde" title="Desde" @change="go({})" />
                    <span class="range-sep" aria-hidden="true">–</span>
                    <input v-model="to" type="date" class="form-control" aria-label="Hasta" title="Hasta" :min="from || undefined" @change="go({})" />
                </div>
                <select class="form-select w-auto" :value="filters.payment || ''" aria-label="Estado de pago" @change="go({ payment: $event.target.value || undefined })">
                    <option value="">Estado de pago</option>
                    <option value="pendiente">Pendiente</option>
                    <option value="parcial">Pago parcial</option>
                    <option value="cancelado">Cancelado</option>
                </select>
                <select class="form-select w-auto" :value="filters.kind || ''" aria-label="Tipo" @change="go({ kind: $event.target.value || undefined })">
                    <option value="">Todos los tipos</option>
                    <option value="normal">Logística (con cotización)</option>
                    <option value="express">Express</option>
                    <option value="payment">Honorarios, seguros y RR. HH.</option>
                    <option value="direct">Pago directo (PG)</option>
                </select>
                <select v-if="agencies.length" class="form-select w-auto" :value="filters.agency || ''" aria-label="Agencia" @change="go({ agency: $event.target.value || undefined })">
                    <option value="">Todas las agencias</option>
                    <option v-for="a in agencies" :key="a" :value="a">{{ a }}</option>
                </select>
            </div>

            <div class="table-responsive">
                <table class="table data-table table-cards align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Pago</th>
                            <th>N.º</th>
                            <th>Glosa</th>
                            <th>Solicita</th>
                            <th>Proveedor / Orden</th>
                            <th class="text-end">Monto</th>
                            <th class="text-end" title="Armadas pagadas y monto amortizado">Amortiz.</th>
                            <th>Adjuntos</th>
                            <th>Etapa</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in requisitions.data" :key="r.id" class="is-clickable" @click="router.get(`/requisitions/${r.id}`)">
                            <td data-label="Pago">
                                <span v-if="r.payment_status" class="status-pill" :class="PAY[r.payment_status][1]"><i :class="`bi bi-${PAY[r.payment_status][2]}`"></i>{{ PAY[r.payment_status][0] }}</span>
                                <span v-else class="cell-sub">—</span>
                            </td>
                            <td data-label="N.º" class="text-nowrap">
                                <div class="d-flex align-items-center gap-1">
                                    <Link :href="`/requisitions/${r.id}`" class="cell-code" @click.stop>{{ r.code }}</Link>
                                    <span v-if="r.is_express" class="status-pill tone-amber" title="Express"><i class="bi bi-lightning-charge-fill"></i>Express</span>
                                    <span v-if="r.payment_kind" class="status-pill tone-blue">{{ r.payment_kind }}</span>
                                    <span v-if="r.is_direct" class="status-pill tone-blue" title="Pago directo de Tesorería">PG</span>
                                </div>
                                <div class="cell-sub tabular">{{ r.requested_at }}</div>
                                <div v-if="r.company" class="cell-sub">{{ r.company }}</div>
                            </td>
                            <td data-label="Detalle" class="cell-main">
                                <div class="min-w-0">
                                    <!-- Glosa completa al pasar el cursor (ADJ3), sin abrir el requerimiento -->
                                    <div class="cell-title fw-medium glosa-clamp" :title="r.detail">{{ r.detail }}</div>
                                    <div class="cell-sub">{{ r.payment_kind ? 'Sin cotización' : `${r.classification || 'Sin clasificación'} · ${r.items_count} ítem(s)` }}</div>
                                </div>
                            </td>
                            <td data-label="Solicita" class="text-nowrap">
                                <div class="cell-title fw-medium">{{ r.requested_by }}</div>
                                <div class="cell-sub">{{ r.position }}</div>
                            </td>
                            <td data-label="Proveedor">
                                <div class="cell-title fw-medium">{{ r.supplier || '—' }}</div>
                                <div class="cell-sub font-monospace">{{ r.order_number }}</div>
                            </td>
                            <td data-label="Monto" class="text-end text-nowrap"><span class="cell-amount">{{ r.amount ? money(r.amount, r.currency) : '—' }}</span></td>
                            <td data-label="Amortiz." class="text-end text-nowrap">
                                <span v-if="r.payments_count" class="tabular" :title="`${r.payments_count} armada(s) pagada(s)`">({{ r.payments_count }}) {{ money(r.paid_amount, r.currency) }}</span>
                                <span v-else class="cell-sub">—</span>
                            </td>
                            <td data-label="Adjuntos" class="text-nowrap" @click.stop>
                                <div class="d-flex flex-wrap gap-1">
                                    <a v-if="r.quotation_id" :href="`/requisitions/${r.id}/quotations/${r.quotation_id}/file`" target="_blank" rel="noopener" class="status-pill tone-brand text-decoration-none" title="Ver cotización"><i class="bi bi-file-earmark-text"></i>Cot</a>
                                    <a v-if="r.has_invoice" :href="`/requisitions/${r.id}/invoice/file`" target="_blank" rel="noopener" class="status-pill tone-blue text-decoration-none" title="Ver factura"><i class="bi bi-receipt"></i>Fact</a>
                                    <template v-if="can_vouchers">
                                        <a v-for="(v, i) in r.vouchers" :key="v" :href="`/treasury/payments/${v}/voucher`" target="_blank" rel="noopener" class="status-pill tone-emerald text-decoration-none" :title="`Ver voucher del pago ${i + 1}`"><i class="bi bi-cash-coin"></i>Pago {{ i + 1 }}</a>
                                    </template>
                                    <span v-else-if="r.vouchers.length" class="status-pill tone-emerald" :title="`${r.vouchers.length} voucher(s)`"><i class="bi bi-cash-coin"></i>{{ r.vouchers.length }}</span>
                                    <span v-if="!r.quotation_id && !r.has_invoice && !r.vouchers.length" class="cell-sub">—</span>
                                </div>
                            </td>
                            <td data-label="Etapa"><span class="status-pill" :class="tone(r.stage)">{{ r.payment_kind && r.stage === 'ordered' ? 'En Tesorería' : stages[r.stage]?.[0] }}</span></td>
                        </tr>
                        <tr v-if="!requisitions.data.length" class="row-empty">
                            <td colspan="9">
                                <div class="dash-empty">
                                    <span class="dash-empty-icon"><i class="bi bi-cart3"></i></span>
                                    <p class="dash-empty-title">{{ filtered() ? 'Ningún requerimiento coincide con el filtro' : 'Aún no hay requerimientos' }}</p>
                                    <p class="dash-empty-text">{{ filtered() ? 'Prueba con otra etapa, otro filtro o sin fechas.' : 'Registra el primero con «Nuevo requerimiento».' }}</p>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <footer class="surface-foot">
                <span class="small text-body-secondary">{{ requisitions.total }} requerimiento(s)</span>
                <Pagination :paginator="requisitions" />
            </footer>
        </section>
    </AppLayout>
</template>

<style scoped>
/* Glosa en dos líneas; completa al pasar el cursor */
.glosa-clamp { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; white-space: normal; max-width: 28rem; }
</style>
