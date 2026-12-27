<script setup>
import { ref, watch } from 'vue';
import axios from 'axios';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import AppModal from '@/Modules/Core/Components/AppModal.vue';
import StockEntry from '@/Modules/Finance/Components/StockEntry.vue';
import { useTenantPicker } from '@/Modules/Core/Composables/useTenantPicker';
import { money } from '@/Modules/Core/format';

const props = defineProps({
    stock: { type: Array, default: () => [] },
    kardex: { type: Array, default: null },
    filters: { type: Object, default: () => ({}) },
    branches: { type: Array, default: () => [] },
    products: { type: Array, default: () => [] },
    vehicles: { type: Array, default: () => [] },
    pending: { type: Array, default: () => [] },
    receiving: { type: Object, default: null },
    suppliers: { type: Array, default: () => [] },
    people: { type: Array, default: () => [] },
    departments: { type: Array, default: () => [] },
    destinations: { type: Object, default: () => ({}) },
    units: { type: Array, default: () => [] },
});

const { ensureTenant } = useTenantPicker();
const today = new Date().toLocaleDateString('en-CA') // fecha local (toISOString es UTC: después de las 19:00 en Lima daría mañana);

const qty = (v) => Number(v || 0).toLocaleString('es-PE', { maximumFractionDigits: 3 });
const search = ref(props.filters.search || '');

function go(params, onSuccess) {
    router.get('/inventory', { branch: props.filters.branch || undefined, search: search.value || undefined, ...params }, { preserveState: true, replace: true, onSuccess });
}
let timer = null;
function onSearch() {
    clearTimeout(timer);
    timer = setTimeout(() => go({ product: undefined }), 300);
}
const kardexProduct = () => props.products.find((p) => p.id === props.filters.product)?.name;
const kardexBranch = () => props.branches.find((b) => b.id === props.filters.branch)?.name;

// Ingreso (factura, OC o ajuste). Con ?receive=N.º se abre con lo que falta recibir de esa orden
const showEntry = ref(!!props.receiving);
function openEntry() {
    if (!ensureTenant({ message: 'El ingreso se registra en una empresa.' })) return;
    if (props.receiving) return go({ receive: undefined }, () => (showEntry.value = true));
    showEntry.value = true;
}
const receive = (id) => go({ receive: id, product: undefined }, () => (showEntry.value = !!props.receiving));

// Salida con su destino
const showForm = ref(false);
const form = useForm({ product_id: '', branch_id: '', date: today, quantity: '', destination: 'operating', employee_id: '', department_id: '', vehicle_id: '', reference: '', notes: '', unit_ids: [] });
const inStock = ref(null);
function openExit(row = null) {
    if (!ensureTenant({ message: 'La salida se registra en una empresa.' })) return;
    form.reset();
    form.product_id = row?.product_id || '';
    form.branch_id = row?.branch_id || props.filters.branch || '';
    form.clearErrors();
    showForm.value = true;
}
watch(() => [showForm.value, form.product_id, form.branch_id], async ([show, product, branch]) => {
    inStock.value = null;
    form.unit_ids = [];
    if (!show || !product || !branch) return;
    try {
        const { data } = await axios.get('/inventory/units', { params: { product, branch } });
        if (form.product_id === product && form.branch_id === branch) inStock.value = data;
    } catch { /* sin conexión: el servidor valida el stock al guardar */ }
});
// Al marcar series, la cantidad es la de las marcadas (se puede subir si también salen unidades sin serie)
function onUnits() {
    if (form.unit_ids.length > Number(form.quantity || 0)) form.quantity = form.unit_ids.length;
}
function onEmployee() {
    const area = props.people.find((p) => p.id === form.employee_id)?.department_id;
    if (area && props.departments.some((d) => d.id === area)) form.department_id = area;
}
function submit() {
    form.transform((d) => ({ ...d, vehicle_id: d.vehicle_id || null, department_id: d.department_id || null }))
        .post('/inventory/movements', { preserveScroll: true, onSuccess: () => (showForm.value = false) });
}
</script>

<template>
    <AppLayout title="Almacén y kardex">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Almacén y kardex</h1>
                <p class="page-subtitle">Ingreso por factura u orden de compra, salida con su destino y kardex valorizado por sede.</p>
            </div>
            <div class="page-actions">
                <button type="button" class="btn btn-light border" @click="openExit()"><i class="bi bi-box-arrow-up me-1 text-warning"></i>Salida</button>
                <button type="button" class="btn btn-primary" @click="openEntry"><i class="bi bi-box-arrow-in-down me-1"></i>Ingreso</button>
            </div>
        </header>

        <!-- OC por recibir -->
        <section v-if="pending.length" class="surface mb-3">
            <header class="surface-head">
                <div>
                    <h2 class="surface-title"><i class="bi bi-truck me-1 text-info"></i>Órdenes de compra por recibir ({{ pending.length }})</h2>
                    <p class="surface-sub">Al recibirlas entran al almacén con su costo, su factura y el detalle de cada producto.</p>
                </div>
            </header>
            <ul class="list-plain">
                <li v-for="p in pending" :key="p.id" class="list-plain-item">
                    <span class="list-plain-icon"><i class="bi bi-box-seam"></i></span>
                    <div class="min-w-0 flex-grow-1">
                        <div class="cell-code">{{ p.order }}</div>
                        <div class="cell-sub text-truncate">{{ p.code }} · {{ p.detail }}</div>
                    </div>
                    <Link :href="`/requisitions/${p.id}`" class="btn btn-sm btn-link">Ver requerimiento</Link>
                    <button type="button" class="btn btn-sm btn-light border" @click="receive(p.id)">Recibir</button>
                </li>
            </ul>
        </section>

        <section class="surface mb-3">
            <div class="filter-row">
                <select class="form-select w-auto" :value="filters.branch || ''" aria-label="Almacén" @change="go({ branch: $event.target.value || undefined, product: undefined })">
                    <option value="">Todos los almacenes</option>
                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </select>
                <div class="search-field">
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input v-model="search" type="search" class="form-control" placeholder="Buscar producto" aria-label="Buscar producto" @input="onSearch" />
                </div>
            </div>
            <div class="table-responsive">
                <table class="table data-table table-cards align-middle mb-0">
                    <thead><tr><th>Producto</th><th>Almacén</th><th class="text-end">Stock</th><th class="text-end">Costo prom.</th><th class="text-end">Valor</th><th><span class="visually-hidden">Kardex</span></th></tr></thead>
                    <tbody>
                        <tr v-for="s in stock" :key="`${s.product_id}-${s.branch_id}`" :class="{ 'is-selected': filters.product === s.product_id && filters.branch === s.branch_id }">
                            <td data-label="Producto" class="cell-main"><div class="min-w-0"><div class="cell-title text-truncate">{{ s.product }}</div><div class="cell-sub">{{ s.unit }}</div></div></td>
                            <td data-label="Almacén">{{ s.branch }}</td>
                            <td data-label="Stock" class="text-end text-nowrap">
                                <span class="cell-amount" :class="{ 'text-danger': s.quantity <= 0 }">{{ qty(s.quantity) }}</span>
                                <span v-if="s.quantity <= 0" class="status-pill tone-rose ms-1">Sin stock</span>
                            </td>
                            <td data-label="Costo prom." class="text-end tabular">{{ money(s.unit_cost) }}</td>
                            <td data-label="Valor" class="text-end"><span class="cell-amount">{{ money(s.total) }}</span></td>
                            <td class="cell-actions"><div class="row-actions"><button v-if="s.quantity > 0" type="button" class="btn btn-sm btn-light border" @click="openExit(s)"><i class="bi bi-box-arrow-up me-1"></i>Salida</button><button type="button" class="btn btn-sm btn-light border" @click="go({ product: s.product_id, branch: s.branch_id })"><i class="bi bi-list-columns-reverse me-1"></i>Kardex</button></div></td>
                        </tr>
                        <tr v-if="!stock.length" class="row-empty">
                            <td colspan="6">
                                <div class="dash-empty">
                                    <span class="dash-empty-icon"><i class="bi bi-box-seam"></i></span>
                                    <p class="dash-empty-title">Sin movimientos de almacén</p>
                                    <p class="dash-empty-text">Registra la factura de compra con «Ingreso» o recibe una orden de compra.</p>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <Transition name="reveal">
            <section v-if="kardex" class="surface">
                <header class="surface-head">
                    <div>
                        <h2 class="surface-title">Kardex · {{ kardexProduct() }}</h2>
                        <p class="surface-sub">{{ kardexBranch() }} · costo promedio ponderado</p>
                    </div>
                    <button type="button" class="btn-close" aria-label="Cerrar kardex" @click="go({ product: undefined })"></button>
                </header>
                <div class="table-responsive">
                    <table class="table data-table table-cards align-middle mb-0">
                        <thead>
                            <tr><th>Fecha</th><th>Movimiento</th><th class="text-end">Cant.</th><th class="text-end">C. unit.</th><th class="text-end">Total</th><th class="text-end">Saldo</th><th class="text-end">C. prom.</th><th class="text-end">Valor</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="m in kardex" :key="m.id">
                                <td data-label="Fecha" class="text-nowrap tabular">{{ m.date }}</td>
                                <td data-label="Movimiento">
                                    <div class="d-flex flex-wrap align-items-center gap-1">
                                        <span class="status-pill" :class="m.type === 'in' ? 'tone-emerald' : 'tone-amber'">{{ m.type === 'in' ? 'Entrada' : 'Salida' }}</span>
                                        <Link v-if="m.requisition_id" :href="`/requisitions/${m.requisition_id}`" class="cell-code">{{ m.order || m.reference }}</Link>
                                        <span v-else-if="m.reference !== m.invoice" class="small">{{ m.reference }}</span>
                                        <span v-if="m.destination" class="status-pill tone-neutral">{{ m.destination }}</span>
                                        <span v-if="m.plate" class="status-pill tone-neutral font-monospace">{{ m.plate }}</span>
                                    </div>
                                    <div v-if="m.requisition" class="cell-sub">Requerimiento {{ m.requisition }}</div>
                                    <div v-if="m.invoice" class="cell-sub">Factura {{ m.invoice }} · {{ m.supplier }}</div>
                                    <div v-if="m.employee" class="cell-sub">Recibió {{ m.employee }}{{ m.department ? ` · ${m.department}` : '' }}</div>
                                    <div v-if="m.sku || m.brand || m.model" class="cell-sub">{{ [m.brand, m.model, m.sku && `SKU ${m.sku}`].filter(Boolean).join(' · ') }}</div>
                                    <div v-if="m.serials.length" class="cell-sub font-monospace text-break">Serie: {{ m.serials.join(', ') }}</div>
                                    <div v-if="m.assets.length" class="cell-sub">Activo fijo: {{ m.assets.join(', ') }}</div>
                                    <div v-if="m.notes" class="cell-sub">{{ m.notes }}</div>
                                </td>
                                <td data-label="Cant." class="text-end tabular">{{ qty(m.quantity) }}</td>
                                <td data-label="C. unit." class="text-end tabular">{{ money(m.unit_cost) }}</td>
                                <td data-label="Total" class="text-end tabular">{{ money(m.total_cost) }}</td>
                                <td data-label="Saldo" class="text-end"><span class="cell-amount">{{ qty(m.balance_quantity) }}</span></td>
                                <td data-label="C. prom." class="text-end tabular">{{ money(m.balance_unit_cost) }}</td>
                                <td data-label="Valor" class="text-end tabular">{{ money(m.balance_total) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </Transition>

        <StockEntry :show="showEntry" :receiving="receiving" :branch="filters.branch || ''" :branches="branches" :products="products" :suppliers="suppliers" :units="units" @close="showEntry = false" />

        <AppModal :show="showForm" size="lg" title="Salida de almacén" subtitle="Descuenta del stock al costo promedio y queda en el kardex con su destino." :busy="form.processing" @close="showForm = false">
            <form id="inv-form" class="row g-3" novalidate @submit.prevent="submit">
                <div class="col-sm-6">
                    <label class="form-label" for="m-branch">Almacén *</label>
                    <select id="m-branch" v-model="form.branch_id" class="form-select" :class="{ 'is-invalid': form.errors.branch_id }">
                        <option value="">Elige…</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                    <div class="invalid-feedback">{{ form.errors.branch_id }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="m-product">Producto *</label>
                    <select id="m-product" v-model="form.product_id" class="form-select" :class="{ 'is-invalid': form.errors.product_id }">
                        <option value="">Elige…</option>
                        <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                    <div class="invalid-feedback">{{ form.errors.product_id }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="m-qty">Cantidad *</label>
                    <input id="m-qty" v-model="form.quantity" type="number" min="0.001" step="0.001" class="form-control" :class="{ 'is-invalid': form.errors.quantity }" />
                    <div class="invalid-feedback">{{ form.errors.quantity }}</div>
                    <div v-if="inStock" class="form-text" :class="{ 'text-danger': inStock.quantity <= 0 }">Disponible: {{ qty(inStock.quantity) }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="m-date">Fecha *</label>
                    <input id="m-date" v-model="form.date" type="date" :max="today" class="form-control" :class="{ 'is-invalid': form.errors.date }" />
                    <div class="invalid-feedback">{{ form.errors.date }}</div>
                </div>
                <div v-if="inStock?.units.length" class="col-12">
                    <span class="form-label d-block">Números de serie que salen</span>
                    <div class="border rounded p-2" style="max-height: 160px; overflow: auto">
                        <div v-for="u in inStock.units" :key="u.id" class="form-check">
                            <input :id="`u-${u.id}`" v-model="form.unit_ids" type="checkbox" class="form-check-input" :value="u.id" @change="onUnits" />
                            <label class="form-check-label" :for="`u-${u.id}`"><span class="font-monospace">{{ u.serial }}</span><span v-if="u.detail" class="text-body-secondary small"> · {{ u.detail }}</span></label>
                        </div>
                    </div>
                    <div v-if="form.errors.unit_ids" class="small text-danger mt-1">{{ form.errors.unit_ids }}</div>
                </div>
                <div class="col-12">
                    <span class="form-label d-block">Sale como *</span>
                    <div class="btn-group flex-wrap" role="group" aria-label="Tipo de destino">
                        <template v-for="(label, key) in destinations" :key="key">
                            <input :id="`d-${key}`" v-model="form.destination" type="radio" class="btn-check" :value="key" />
                            <label class="btn btn-outline-primary" :for="`d-${key}`">{{ label }}</label>
                        </template>
                    </div>
                    <div v-if="form.destination === 'asset'" class="form-text">Se crea un registro de activo fijo por cada unidad, a cargo de quien la recibe.</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="m-person">Recibe *</label>
                    <select id="m-person" v-model="form.employee_id" class="form-select" :class="{ 'is-invalid': form.errors.employee_id }" @change="onEmployee">
                        <option value="">Elige al colaborador…</option>
                        <option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                    <div class="invalid-feedback">{{ form.errors.employee_id }}</div>
                </div>
                <div v-if="departments.length" class="col-sm-6">
                    <label class="form-label" for="m-dep">Área de destino *</label>
                    <select id="m-dep" v-model="form.department_id" class="form-select" :class="{ 'is-invalid': form.errors.department_id }">
                        <option value="">Elige…</option>
                        <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                    <div class="invalid-feedback">{{ form.errors.department_id }}</div>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="m-vehicle">Placa (si corresponde)</label>
                    <select id="m-vehicle" v-model="form.vehicle_id" class="form-select"><option value="">—</option><option v-for="v in vehicles" :key="v.id" :value="v.id">{{ v.plate }}</option></select>
                </div>
                <div class="col-sm-6">
                    <label class="form-label" for="m-ref">Vale o motivo{{ form.destination === 'other' ? ' *' : '' }}</label>
                    <input id="m-ref" v-model="form.reference" class="form-control" maxlength="100" placeholder="N.º de vale, merma, ajuste…" :class="{ 'is-invalid': form.errors.reference }" />
                    <div class="invalid-feedback">{{ form.errors.reference }}</div>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn btn-light border" @click="showForm = false">Cancelar</button>
                <button type="submit" form="inv-form" class="btn btn-primary" :disabled="form.processing">Registrar salida</button>
            </template>
        </AppModal>
    </AppLayout>
</template>
