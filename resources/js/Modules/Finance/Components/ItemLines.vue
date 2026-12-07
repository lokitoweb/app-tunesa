<script setup>
import { ref } from 'vue';
import axios from 'axios';

// Productos y servicios por separado, en una sola lista (se edita en su sitio: es la del formulario)
const props = defineProps({
    items: { type: Array, required: true },
    products: { type: Array, default: () => [] },
    units: { type: Array, required: true },
    errors: { type: Object, default: () => ({}) },
});

const SERVICE_UNIT = 'UNIDAD (SERVICIOS)';
const kinds = [
    { key: 'product', title: 'Productos', add: 'Agregar producto', name: 'Producto', detail: 'Detalle (aro, medida, modelo)' },
    { key: 'service', title: 'Servicios (opcional)', add: 'Agregar servicio', name: 'Servicio', detail: 'Detalle' },
];
const unitByProduct = Object.fromEntries(props.products.map((p) => [p.name, p.unit]));
const err = (k) => props.errors[k];
const linesOf = (kind) => props.items.map((item, i) => ({ item, i })).filter((l) => l.item.kind === kind);

function add(kind) {
    props.items.push({ kind, product: '', detail: '', unit: kind === 'service' ? SERVICE_UNIT : 'UNIDAD (BIENES)', quantity: 1, justification: '' });
}
// Un producto conocido trae su unidad
function onProduct(item) {
    if (unitByProduct[item.product]) item.unit = unitByProduct[item.product];
}

// Ítems desde Excel: reemplaza las líneas vacías y agrega el resto
const importing = ref(false);
const importError = ref('');
async function importItems(event) {
    const file = event.target.files[0];
    event.target.value = '';
    if (!file) return;
    importing.value = true;
    importError.value = '';
    try {
        const data = new FormData();
        data.append('file', file);
        const res = await axios.post('/requisitions/items/parse', data);
        const rows = res.data.items.map((i) => ({ ...i, detail: '', kind: i.unit === SERVICE_UNIT ? 'service' : 'product' }));
        props.items.splice(0, props.items.length, ...[...props.items.filter((i) => i.product.trim() !== ''), ...rows].slice(0, 100));
    } catch (e) {
        importError.value = e.response?.data?.errors?.file?.[0] || e.response?.data?.message || 'No se pudo leer el archivo.';
    } finally {
        importing.value = false;
    }
}
</script>

<template>
    <div>
        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-end mb-2">
            <a href="/requisitions/items/template" class="small">Plantilla</a>
            <label class="btn btn-sm btn-outline-success mb-0" :class="{ disabled: importing }">
                <span v-if="importing" class="spinner-border spinner-border-sm me-1"></span><i v-else class="bi bi-file-earmark-excel me-1"></i>Importar Excel
                <input type="file" accept=".xlsx,.xls,.csv" class="d-none" aria-label="Importar ítems desde Excel" @change="importItems" />
            </label>
        </div>
        <div v-if="importError" class="alert alert-danger py-2 small">{{ importError }}</div>
        <div v-if="err('items')" class="alert alert-danger py-2 small">{{ err('items') }}</div>
        <datalist id="rq-products"><option v-for="p in products" :key="p.name" :value="p.name" /></datalist>

        <section v-for="k in kinds" :key="k.key" class="mb-3">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="small fw-semibold">{{ k.title }}</span>
                <button type="button" class="btn btn-sm btn-outline-primary" @click="add(k.key)"><i class="bi bi-plus-lg me-1"></i>{{ k.add }}</button>
            </div>
            <div v-for="{ item, i } in linesOf(k.key)" :key="i" class="row g-2 align-items-start mb-2 pb-2 border-bottom">
                <div class="col-md-6">
                    <input v-model="item.product" list="rq-products" class="form-control form-control-sm" :class="{ 'is-invalid': err(`items.${i}.product`) }" :placeholder="k.name" :aria-label="k.name" maxlength="100" @change="onProduct(item)" />
                    <div class="invalid-feedback">{{ err(`items.${i}.product`) }}</div>
                </div>
                <div class="col-md-6">
                    <input v-model="item.detail" class="form-control form-control-sm" :class="{ 'is-invalid': err(`items.${i}.detail`) }" :placeholder="k.detail" aria-label="Detalle" maxlength="100" />
                    <div class="invalid-feedback">{{ err(`items.${i}.detail`) }}</div>
                </div>
                <div class="col-8 col-md-4">
                    <select v-model="item.unit" class="form-select form-select-sm" aria-label="Unid. med.">
                        <option v-for="u in units" :key="u" :value="u">{{ u }}</option>
                    </select>
                </div>
                <div class="col-4 col-md-2">
                    <input v-model="item.quantity" type="number" min="0" step="any" class="form-control form-control-sm" :class="{ 'is-invalid': err(`items.${i}.quantity`) }" placeholder="Cant." aria-label="Cant." />
                    <div class="invalid-feedback">{{ err(`items.${i}.quantity`) }}</div>
                </div>
                <div class="col-10 col-md-5">
                    <input v-model="item.justification" class="form-control form-control-sm" placeholder="Placa / Ref." aria-label="Placa / Ref." maxlength="100" />
                </div>
                <div class="col-2 col-md-1 text-end">
                    <button type="button" class="btn btn-sm btn-link text-danger" title="Quitar línea" @click="items.splice(i, 1)"><i class="bi bi-x-lg"></i></button>
                </div>
            </div>
        </section>
    </div>
</template>
