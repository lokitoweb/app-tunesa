<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import axios from 'axios';
import AppModal from '@/Modules/Core/Components/AppModal.vue';
import { money } from '@/Modules/Core/format';

// Ingreso al almacén: factura digitada, OC (con o sin su factura) y saldo inicial o ajuste
const props = defineProps({
    show: Boolean,
    receiving: { type: Object, default: null },
    branch: { type: [Number, String], default: '' },
    branches: { type: Array, default: () => [] },
    products: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
    units: { type: Array, default: () => [] },
});
const emit = defineEmits(['close']);

const today = new Date().toLocaleDateString('en-CA');
const blankLine = () => ({ id: null, product: '', unit: 'UNIDAD (BIENES)', quantity: 1, unit_cost: '', sku: '', brand: '', model: '', serials: '' });
const form = useForm({
    requisition_id: null, with_invoice: true, branch_id: '', date: today, reference: '', series: '', number: '', issued_at: today,
    currency: 'PEN', exchange_rate: '', supplier_id: '', ruc: '', supplier_name: '', items: [blankLine()],
});
const newSupplier = ref(false);
const open = ref({}); // líneas con el detalle (SKU, marca, modelo, series) a la vista

watch(() => props.show, (show) => {
    if (!show) return;
    const o = props.receiving;
    const [series = '', ...rest] = (o?.invoice || '').split('-');
    form.defaults({
        requisition_id: o?.id ?? null, with_invoice: true, branch_id: o?.branch_id || props.branch || '', date: today, reference: '',
        series: series.trim(), number: rest.join('').trim(), issued_at: o?.invoice_date || today,
        currency: o?.currency || 'PEN', exchange_rate: o?.exchange_rate || '', supplier_id: o?.supplier?.id || '', ruc: '', supplier_name: '',
        items: o ? o.items.map((i) => ({ ...blankLine(), ...i })) : [blankLine()],
    });
    form.reset();
    form.clearErrors();
    newSupplier.value = false;
    open.value = {};
}, { immediate: true });

const symbol = computed(() => (form.currency === 'USD' ? 'US$' : 'S/'));
const total = computed(() => form.items.reduce((s, l) => s + Number(l.quantity || 0) * Number(l.unit_cost || 0), 0));
const serialList = (text) => text.split(/[\n,;]+/).map((s) => s.trim()).filter(Boolean);
const err = (i, k) => form.errors[`items.${i}.${k}`] || Object.entries(form.errors).find(([key]) => key.startsWith(`items.${i}.${k}.`))?.[1];
const detailOpen = (i) => open.value[i] || ['sku', 'brand', 'model', 'serials'].some((k) => err(i, k));

// Un producto conocido trae su unidad
function onProduct(line) {
    const known = props.products.find((p) => p.name.toLowerCase() === line.product.trim().toLowerCase());
    if (known?.unit && props.units.includes(known.unit)) line.unit = known.unit;
}

// RUC nuevo: la razón social sale de SUNAT; si ya está registrado, se elige
const looking = ref(false);
const lookupError = ref('');
async function onRuc() {
    lookupError.value = '';
    if (!/^\d{11}$/.test(form.ruc)) return;
    const known = props.suppliers.find((s) => s.ruc === form.ruc);
    if (known) {
        form.supplier_id = known.id;
        form.ruc = '';
        newSupplier.value = false;
        return;
    }
    looking.value = true;
    try {
        form.supplier_name = (await axios.get(`/inventory/ruc/${form.ruc}`)).data.data.name;
    } catch {
        lookupError.value = 'No se pudo consultar en SUNAT: escribe la razón social.';
    } finally {
        looking.value = false;
    }
}

function submit() {
    form.transform((d) => ({
        ...d,
        exchange_rate: d.currency === 'USD' ? d.exchange_rate : null,
        supplier_id: newSupplier.value ? null : d.supplier_id || null,
        ruc: newSupplier.value ? d.ruc : null,
        supplier_name: newSupplier.value ? d.supplier_name : null,
        items: d.items.map((l) => ({ ...l, serials: serialList(l.serials) })),
    })).post('/inventory/entries', { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <AppModal :show="show" size="xl" title="Ingreso al almacén" :subtitle="receiving ? `Orden ${receiving.order} · Requerimiento ${receiving.code}` : 'Al guardar, los productos suman al stock y al kardex.'" :busy="form.processing" @close="emit('close')">
        <form id="entry-form" class="row g-3" novalidate @submit.prevent="submit">
            <div class="col-12">
                <div class="btn-group btn-group-sm" role="group" aria-label="Documento de ingreso">
                    <input id="e-inv" v-model="form.with_invoice" type="radio" class="btn-check" :value="true" /><label class="btn btn-outline-primary" for="e-inv">Con factura</label>
                    <input id="e-noinv" v-model="form.with_invoice" type="radio" class="btn-check" :value="false" /><label class="btn btn-outline-primary" for="e-noinv">{{ receiving ? 'La factura aún no llega' : 'Saldo inicial o ajuste' }}</label>
                </div>
            </div>

            <template v-if="form.with_invoice">
                <div v-if="receiving" class="col-md-6">
                    <span class="form-label d-block">Proveedor</span>
                    <div class="fw-semibold">{{ receiving.supplier?.name || '—' }}</div>
                    <div class="small text-body-secondary">RUC {{ receiving.supplier?.ruc || '—' }}</div>
                </div>
                <div v-else-if="!newSupplier" class="col-md-6">
                    <label class="form-label" for="e-supplier">Proveedor *</label>
                    <select id="e-supplier" v-model="form.supplier_id" class="form-select" :class="{ 'is-invalid': form.errors.supplier_id || form.errors.ruc }">
                        <option value="">Elige…</option>
                        <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}{{ s.ruc ? ` · RUC ${s.ruc}` : '' }}</option>
                    </select>
                    <div class="invalid-feedback">{{ form.errors.supplier_id || form.errors.ruc }}</div>
                    <button type="button" class="btn btn-link btn-sm px-0" @click="newSupplier = true">No está en la lista: escribir su RUC</button>
                </div>
                <template v-else>
                    <div class="col-md-2">
                        <label class="form-label" for="e-ruc">RUC *</label>
                        <input id="e-ruc" v-model="form.ruc" class="form-control" inputmode="numeric" maxlength="11" :class="{ 'is-invalid': form.errors.ruc }" @input="onRuc" />
                        <div class="invalid-feedback">{{ form.errors.ruc }}</div>
                        <button type="button" class="btn btn-link btn-sm px-0" @click="newSupplier = false">Volver a la lista</button>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="e-name">Razón social * <span v-if="looking" class="spinner-border spinner-border-sm"></span></label>
                        <input id="e-name" v-model="form.supplier_name" class="form-control" maxlength="250" :class="{ 'is-invalid': form.errors.supplier_name }" />
                        <div class="invalid-feedback">{{ form.errors.supplier_name }}</div>
                        <div v-if="lookupError" class="form-text">{{ lookupError }}</div>
                    </div>
                </template>
                <div class="col-4 col-md-2">
                    <label class="form-label" for="e-series">Serie *</label>
                    <input id="e-series" v-model="form.series" class="form-control text-uppercase" maxlength="10" placeholder="F001" :class="{ 'is-invalid': form.errors.series }" />
                    <div class="invalid-feedback">{{ form.errors.series }}</div>
                </div>
                <div class="col-8 col-md-2">
                    <label class="form-label" for="e-number">Número *</label>
                    <input id="e-number" v-model="form.number" class="form-control" inputmode="numeric" maxlength="20" :class="{ 'is-invalid': form.errors.number }" />
                    <div class="invalid-feedback">{{ form.errors.number }}</div>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="e-issued">Fecha factura *</label>
                    <input id="e-issued" v-model="form.issued_at" type="date" :max="today" class="form-control" :class="{ 'is-invalid': form.errors.issued_at }" />
                    <div class="invalid-feedback">{{ form.errors.issued_at }}</div>
                </div>
            </template>
            <div v-else-if="!receiving" class="col-12">
                <label class="form-label" for="e-ref">Motivo *</label>
                <input id="e-ref" v-model="form.reference" class="form-control" maxlength="100" placeholder="Saldo inicial, ajuste de inventario, devolución…" :class="{ 'is-invalid': form.errors.reference }" />
                <div class="invalid-feedback">{{ form.errors.reference }}</div>
            </div>

            <div class="col-md-6">
                <label class="form-label" for="e-branch">Almacén *</label>
                <select id="e-branch" v-model="form.branch_id" class="form-select" :class="{ 'is-invalid': form.errors.branch_id }">
                    <option value="">Elige…</option>
                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </select>
                <div class="invalid-feedback">{{ form.errors.branch_id }}</div>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="e-date">Ingresa el *</label>
                <input id="e-date" v-model="form.date" type="date" :max="today" class="form-control" :class="{ 'is-invalid': form.errors.date }" />
                <div class="invalid-feedback">{{ form.errors.date }}</div>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="e-cur">Moneda</label>
                <select id="e-cur" v-model="form.currency" class="form-select"><option value="PEN">Soles</option><option value="USD">Dólares</option></select>
            </div>
            <div v-if="form.currency === 'USD'" class="col-6 col-md-2">
                <label class="form-label" for="e-rate">Tipo de cambio *</label>
                <input id="e-rate" v-model="form.exchange_rate" type="number" min="0" step="0.0001" class="form-control" :class="{ 'is-invalid': form.errors.exchange_rate }" />
                <div class="invalid-feedback">{{ form.errors.exchange_rate }}</div>
            </div>

            <div class="col-12">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-semibold">Productos</span>
                    <button v-if="!receiving" type="button" class="btn btn-sm btn-outline-primary" @click="form.items.push(blankLine())"><i class="bi bi-plus-lg me-1"></i>Agregar producto</button>
                </div>
                <div v-if="form.errors.items" class="alert alert-danger py-2 small">{{ form.errors.items }}</div>
                <datalist id="e-products"><option v-for="p in products" :key="p.id" :value="p.name" /></datalist>
                <div v-for="(line, i) in form.items" :key="i" class="border rounded p-2 mb-2">
                    <div class="row g-2 align-items-end">
                        <div class="col-12" :class="receiving ? 'col-md-6' : 'col-md-4'">
                            <template v-if="receiving"><div class="fw-semibold">{{ line.product }}</div><div class="small text-body-secondary">{{ line.unit }}</div></template>
                            <template v-else>
                                <label class="form-label small mb-1" :for="`e-p-${i}`">Producto *</label>
                                <input :id="`e-p-${i}`" v-model="line.product" list="e-products" maxlength="100" class="form-control form-control-sm" :class="{ 'is-invalid': err(i, 'product') }" @change="onProduct(line)" />
                                <div class="invalid-feedback">{{ err(i, 'product') }}</div>
                            </template>
                        </div>
                        <div v-if="!receiving" class="col-12 col-md-2">
                            <label class="form-label small mb-1" :for="`e-u-${i}`">Unidad</label>
                            <select :id="`e-u-${i}`" v-model="line.unit" class="form-select form-select-sm"><option v-for="u in units" :key="u" :value="u">{{ u }}</option></select>
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="form-label small mb-1" :for="`e-q-${i}`">Cantidad *</label>
                            <input :id="`e-q-${i}`" v-model="line.quantity" type="number" min="0" step="0.001" class="form-control form-control-sm text-end" :class="{ 'is-invalid': err(i, 'quantity') }" />
                            <div class="invalid-feedback">{{ err(i, 'quantity') }}</div>
                        </div>
                        <div class="col-5 col-md-2">
                            <label class="form-label small mb-1" :for="`e-c-${i}`">Costo con IGV ({{ symbol }}) *</label>
                            <input :id="`e-c-${i}`" v-model="line.unit_cost" type="number" min="0" step="0.0001" class="form-control form-control-sm text-end" :class="{ 'is-invalid': err(i, 'unit_cost') }" />
                            <div class="invalid-feedback">{{ err(i, 'unit_cost') }}</div>
                        </div>
                        <div class="col-3 col-md-2 text-end text-nowrap">
                            <button type="button" class="btn btn-sm btn-light border" :aria-expanded="!!detailOpen(i)" title="SKU, marca, modelo y series" @click="open[i] = !open[i]"><i class="bi bi-upc-scan"></i><span class="d-none d-md-inline ms-1">Detalle</span></button>
                            <button v-if="!receiving && form.items.length > 1" type="button" class="btn btn-sm btn-link text-danger" :aria-label="`Quitar el producto ${i + 1}`" @click="form.items.splice(i, 1); open = {}"><i class="bi bi-x-lg"></i></button>
                        </div>
                    </div>
                    <div v-if="detailOpen(i)" class="row g-2 mt-1">
                        <div v-for="[key, label] in [['sku', 'SKU'], ['brand', 'Marca'], ['model', 'Modelo']]" :key="key" class="col-md-2">
                            <label class="form-label small mb-1" :for="`e-${key}-${i}`">{{ label }}</label>
                            <input :id="`e-${key}-${i}`" v-model="line[key]" maxlength="60" class="form-control form-control-sm" :class="{ 'is-invalid': err(i, key) }" />
                            <div class="invalid-feedback">{{ err(i, key) }}</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small mb-1" :for="`e-s-${i}`">Números de serie (uno por línea){{ serialList(line.serials).length ? ` · ${serialList(line.serials).length} de ${Number(line.quantity) || 0}` : '' }}</label>
                            <textarea :id="`e-s-${i}`" v-model="line.serials" rows="3" class="form-control form-control-sm font-monospace" :class="{ 'is-invalid': err(i, 'serials') }"></textarea>
                            <div class="invalid-feedback">{{ err(i, 'serials') }}</div>
                        </div>
                    </div>
                </div>
                <div class="text-end small">Total: <strong class="font-monospace">{{ money(total, form.currency) }}</strong></div>
            </div>
        </form>
        <template #footer>
            <button type="button" class="btn btn-light border" @click="emit('close')">Cancelar</button>
            <button type="submit" form="entry-form" class="btn btn-primary" :disabled="form.processing"><span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span>Guardar ingreso</button>
        </template>
    </AppModal>
</template>
