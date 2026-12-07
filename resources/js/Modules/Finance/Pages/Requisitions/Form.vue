<script setup>
import { ref, computed } from 'vue';
import axios from 'axios';
import { Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';

const props = defineProps({
    requisition: { type: Object, required: true },
    products: { type: Array, default: () => [] },
    options: { type: Object, required: true },
    vehicles: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    next_code: { type: String, default: null },
    collaborators: { type: Array, default: () => [] },
});

const editing = !!props.requisition.id;
const form = useForm({
    requested_at: props.requisition.requested_at,
    detail: props.requisition.detail || '',
    area: props.requisition.area || '',
    requested_by: props.requisition.requested_by || '',
    requester_id: props.requisition.requester_id ?? '',
    email: props.requisition.email || '',
    classification: props.requisition.classification || '',
    priority: props.requisition.priority || 'NORMAL',
    plate: props.requisition.plate || '',
    km: props.requisition.km || '',
    agency: props.requisition.agency || '',
    site: props.requisition.site || '',
    delivery_place: props.requisition.delivery_place || '',
    vehicle_id: props.requisition.vehicle_id ?? '',
    is_express: !!props.requisition.is_express,
    amount: props.requisition.amount ?? '',
    items: props.requisition.items.length ? props.requisition.items : [{ product: '', unit: 'UNIDAD (BIENES)', quantity: 1, justification: '' }],
});

const unitByProduct = Object.fromEntries(props.products.map((p) => [p.name, p.unit]));

function addItem() {
    form.items.push({ product: '', unit: 'UNIDAD (BIENES)', quantity: 1, justification: '' });
}

// Ítems desde Excel (sisgere FrmEXCEL): reemplaza las líneas vacías y agrega el resto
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
        form.items = [...form.items.filter((i) => i.product.trim() !== ''), ...res.data.items].slice(0, 100);
    } catch (e) {
        importError.value = e.response?.data?.errors?.file?.[0] || e.response?.data?.message || 'No se pudo leer el archivo.';
    } finally {
        importing.value = false;
    }
}

// Un producto conocido trae su unidad
function onProduct(item) {
    if (unitByProduct[item.product]) item.unit = unitByProduct[item.product];
}

// Agencia del maestro de sedes (sisgere ComboBox11): su dirección llena la sede y el lugar de entrega
function onAgency() {
    const branch = props.branches.find((b) => b.name === form.agency);
    if (branch?.address) form.site = form.delivery_place = branch.address;
    if (!people.value.some((c) => c.id === form.requester_id)) { form.requester_id = ''; form.email = ''; }
}

// Colaboradores de la agencia elegida; «Ver todos» para quien pide por otra agencia
const everyone = ref(false);
const people = computed(() => props.collaborators.filter((c) => everyone.value || !form.agency || c.agencies.includes(form.agency) || (editing && c.id === props.requisition.requester_id)));
const person = computed(() => props.collaborators.find((c) => c.id === form.requester_id));
// Migrado del ERP o colaborador que ya no está activo: se conserva el nombre guardado
const savedName = editing && !props.collaborators.some((c) => c.id === props.requisition.requester_id) ? props.requisition.requested_by : '';
const position = computed(() => person.value ? person.value.position || 'Sin cargo en su legajo' : (savedName && (props.requisition.position || props.requisition.area)) || '');
if (!editing && form.agency) onAgency();

// # Requerimiento: al editar, el suyo; al registrar, el que tocará con la serie de la agencia elegida
const nextCode = computed(() => props.requisition.code || props.branches.find((b) => b.name === form.agency)?.next_code || (props.branches.length ? 'Elige la agencia' : props.next_code) || 'Autogenerado');

// Colaborador del personal de la empresa (sisgere Txtsolx): trae su correo
function onCollaborator() {
    form.email = person.value?.email || '';
}

function submit() {
    form.transform((d) => ({ ...d, vehicle_id: d.vehicle_id || null, requester_id: d.requester_id || null, requested_by: d.requester_id || savedName ? d.requested_by : '', area: d.requester_id || savedName ? d.area : '' }));
    if (editing) form.put(`/requisitions/${props.requisition.id}`);
    else form.post('/requisitions');
}

const err = (k) => form.errors[k];
</script>

<template>
    <AppLayout :title="editing ? `Editar ${requisition.code}` : 'Nuevo requerimiento'">
        <div class="d-flex align-items-center gap-3 mb-4">
            <Link :href="editing ? `/requisitions/${requisition.id}` : '/requisitions'" class="btn btn-light" title="Volver"><i class="bi bi-arrow-left"></i></Link>
            <div>
                <h1 class="h4 fw-bold mb-0">{{ editing ? `Editar ${requisition.code}` : 'Nuevo requerimiento' }}</h1>
                <p class="text-body-secondary small mb-0">Lo revisa gerencia; luego logística cotiza y emite la orden.</p>
            </div>
        </div>

        <form novalidate @submit.prevent="submit">
            <!-- Express: gasto menor, lo valida la jefatura inmediata o contabilidad y va con un solo proveedor -->
            <div v-if="options.express_limit > 0 || form.is_express" class="card shadow-sm mb-3" :class="{ 'border-warning': form.is_express }">
                <div class="card-body row g-3 align-items-center">
                    <div class="col-md-7">
                        <div class="form-check form-switch mb-0">
                            <input id="rq-express" v-model="form.is_express" class="form-check-input" type="checkbox" role="switch" />
                            <label class="form-check-label fw-semibold" for="rq-express">Requerimiento Express <span class="text-body-secondary fw-normal">(menor a S/ {{ options.express_limit }})</span></label>
                        </div>
                        <small class="text-body-secondary">Sin cotización formal ni aprobación de gerencia: lo valida tu jefatura inmediata o contabilidad.</small>
                    </div>
                    <div v-if="form.is_express" class="col-md-5">
                        <label class="form-label small fw-semibold" for="rq-amount">Monto estimado (S/) *</label>
                        <input id="rq-amount" v-model="form.amount" type="number" min="0.01" step="0.01" :max="options.express_limit - 0.01" class="form-control" :class="{ 'is-invalid': err('amount') }" />
                        <div class="invalid-feedback">{{ err('amount') }}</div>
                    </div>
                </div>
            </div>

            <!-- Mismo orden y nombres que sisgere FrmReq › Registro de requerimiento (bloque REQUERIMIENTO) -->
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-transparent fw-semibold">REQUERIMIENTO</div>
                <div class="card-body row g-3">
                    <div class="col-sm-6">
                        <label class="form-label small fw-semibold" for="rq-agency">Agencia *</label>
                        <select id="rq-agency" v-model="form.agency" class="form-select" :class="{ 'is-invalid': err('agency') }" :disabled="editing && !!requisition.agency" @change="onAgency">
                            <option value="" disabled>Elige la agencia…</option>
                            <option v-if="editing && requisition.agency" :value="requisition.agency">{{ requisition.agency }}</option>
                            <template v-else><option v-for="b in branches" :key="b.name" :value="b.name">{{ b.name }}</option></template>
                        </select>
                        <div class="invalid-feedback">{{ err('agency') }}</div>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small fw-semibold" for="rq-number"># Requerimiento</label>
                        <input id="rq-number" :value="nextCode" class="form-control font-monospace" readonly />
                        <div v-if="!editing" class="form-text">Se confirma al registrar.</div>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small fw-semibold" for="rq-date">Fecha Requerimiento *</label>
                        <input id="rq-date" v-model="form.requested_at" type="date" class="form-control" :class="{ 'is-invalid': err('requested_at') }" />
                        <div class="invalid-feedback">{{ err('requested_at') }}</div>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small fw-semibold" for="rq-site">Sede requerimiento</label>
                        <input id="rq-site" v-model="form.site" class="form-control" maxlength="100" />
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small fw-semibold" for="rq-by">Colaborador *</label>
                        <select id="rq-by" v-model="form.requester_id" class="form-select" :class="{ 'is-invalid': err('requester_id') || err('requested_by') }" :disabled="branches.length > 0 && !form.agency" @change="onCollaborator">
                            <option value="" :disabled="!savedName">{{ savedName || (branches.length && !form.agency ? 'Primero elige la agencia' : 'Elige al colaborador…') }}</option>
                            <option v-for="c in people" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                        <div class="invalid-feedback">{{ err('requester_id') || err('requested_by') }}</div>
                        <div class="form-check mt-1">
                            <input id="rq-everyone" v-model="everyone" class="form-check-input" type="checkbox" />
                            <label class="form-check-label small text-body-secondary" for="rq-everyone">Ver colaboradores de todas las agencias</label>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small fw-semibold" for="rq-position">Cargo</label>
                        <input id="rq-position" :value="position" class="form-control" readonly />
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small fw-semibold" for="rq-email">Correo</label>
                        <input id="rq-email" v-model.trim="form.email" type="email" class="form-control" :class="{ 'is-invalid': err('email') }" maxlength="100" />
                        <div class="invalid-feedback">{{ err('email') }}</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold" for="rq-delivery">Lugar Entrega</label>
                        <input id="rq-delivery" v-model="form.delivery_place" class="form-control" maxlength="100" list="rq-addresses" />
                        <datalist id="rq-addresses"><option v-for="b in branches.filter((x) => x.address)" :key="b.name" :value="b.address" /></datalist>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold" for="rq-detail">Glosa *</label>
                        <textarea id="rq-detail" v-model="form.detail" rows="3" class="form-control" :class="{ 'is-invalid': err('detail') }" maxlength="1000"></textarea>
                        <div class="invalid-feedback">{{ err('detail') }}</div>
                    </div>
                </div>
            </div>

            <!-- Datos que la web suma al ERP: clasificación y prioridad (gerencia), vehículo del maestro y kilometraje -->
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-transparent fw-semibold">Datos adicionales</div>
                <div class="card-body row g-3">
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label small fw-semibold" for="rq-class">Clasificación *</label>
                        <select id="rq-class" v-model="form.classification" class="form-select" :class="{ 'is-invalid': err('classification') }">
                            <option value="" disabled>Elige…</option>
                            <option v-for="c in options.classifications" :key="c" :value="c">{{ c }}</option>
                        </select>
                        <div class="invalid-feedback">{{ err('classification') }}</div>
                    </div>
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label small fw-semibold" for="rq-priority">Prioridad *</label>
                        <select id="rq-priority" v-model="form.priority" class="form-select">
                            <option v-for="p in options.priorities" :key="p" :value="p">{{ p }}</option>
                        </select>
                    </div>
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label small fw-semibold" for="rq-vehicle">Vehículo</label>
                        <select v-if="vehicles.length" id="rq-vehicle" v-model="form.vehicle_id" class="form-select" :class="{ 'is-invalid': err('vehicle_id') }">
                            <option value="">— Sin vehículo —</option>
                            <option v-for="v in vehicles" :key="v.id" :value="v.id">{{ v.plate }} · {{ v.type }}{{ v.brand ? ` · ${v.brand}` : '' }}</option>
                        </select>
                        <input v-else id="rq-vehicle" v-model="form.plate" class="form-control text-uppercase" maxlength="50" placeholder="Registra la flota en Vehículos" />
                    </div>
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label small fw-semibold" for="rq-km">Kilometraje</label>
                        <input id="rq-km" v-model="form.km" class="form-control" maxlength="50" />
                    </div>
                </div>
            </div>

            <div class="card shadow-sm mb-3">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center">
                    <span class="fw-semibold">Productos o servicios</span>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <a href="/requisitions/items/template" class="small">Plantilla</a>
                        <label class="btn btn-sm btn-outline-success mb-0" :class="{ disabled: importing }">
                            <span v-if="importing" class="spinner-border spinner-border-sm me-1"></span><i v-else class="bi bi-file-earmark-excel me-1"></i>Importar Excel
                            <input type="file" accept=".xlsx,.xls,.csv" class="d-none" aria-label="Importar ítems desde Excel" @change="importItems" />
                        </label>
                        <button type="button" class="btn btn-sm btn-outline-primary" @click="addItem"><i class="bi bi-plus-lg me-1"></i>Agregar línea</button>
                    </div>
                </div>
                <div class="card-body">
                    <div v-if="importError" class="alert alert-danger py-2 small">{{ importError }}</div>
                    <div v-if="err('items')" class="alert alert-danger py-2 small">{{ err('items') }}</div>
                    <datalist id="rq-products"><option v-for="p in products" :key="p.name" :value="p.name" /></datalist>
                    <!-- Columnas de la grilla de sisgere: DESCRIPCION, UNID MED, CANT., PLACA / REF. -->
                    <div class="row g-2 small fw-semibold text-body-secondary d-none d-md-flex mb-1">
                        <div class="col-md-5">DESCRIPCIÓN</div><div class="col-md-2">UNID MED</div><div class="col-md-2">CANT.</div><div class="col-md-2">PLACA / REF.</div>
                    </div>
                    <div v-for="(item, i) in form.items" :key="i" class="row g-2 align-items-start mb-2 pb-2 border-bottom">
                        <div class="col-md-5">
                            <input v-model="item.product" list="rq-products" class="form-control form-control-sm" :class="{ 'is-invalid': err(`items.${i}.product`) }" placeholder="Descripción" aria-label="Descripción" maxlength="100" @change="onProduct(item)" />
                            <div class="invalid-feedback">{{ err(`items.${i}.product`) }}</div>
                        </div>
                        <div class="col-8 col-md-2">
                            <select v-model="item.unit" class="form-select form-select-sm" aria-label="Unid. med.">
                                <option v-for="u in options.units" :key="u" :value="u">{{ u }}</option>
                            </select>
                        </div>
                        <div class="col-4 col-md-2">
                            <input v-model="item.quantity" type="number" min="0" step="any" class="form-control form-control-sm" :class="{ 'is-invalid': err(`items.${i}.quantity`) }" aria-label="Cant." />
                            <div class="invalid-feedback">{{ err(`items.${i}.quantity`) }}</div>
                        </div>
                        <div class="col-10 col-md-2">
                            <input v-model="item.justification" class="form-control form-control-sm" placeholder="Placa / Ref." aria-label="Placa / Ref." maxlength="100" />
                        </div>
                        <div class="col-2 col-md-1 text-end">
                            <button type="button" class="btn btn-sm btn-link text-danger" title="Quitar línea" :disabled="form.items.length === 1" @click="form.items.splice(i, 1)">
                                <i class="bi bi-x-lg"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-end gap-2">
                <Link :href="editing ? `/requisitions/${requisition.id}` : '/requisitions'" class="btn btn-light">Cancelar</Link>
                <button type="submit" class="btn btn-primary" :disabled="form.processing">
                    <span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span>
                    {{ editing ? 'Guardar cambios' : 'Registrar requerimiento' }}
                </button>
            </div>
        </form>
    </AppLayout>
</template>
