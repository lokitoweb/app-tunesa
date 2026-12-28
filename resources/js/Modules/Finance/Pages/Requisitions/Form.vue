<script setup>
import { ref, computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import DeliveryPlace from '@/Modules/Finance/Components/DeliveryPlace.vue';
import GlosaEditor from '@/Modules/Finance/Components/GlosaEditor.vue';
import ItemLines from '@/Modules/Finance/Components/ItemLines.vue';

const props = defineProps({
    requisition: { type: Object, required: true },
    products: { type: Array, default: () => [] },
    options: { type: Object, required: true },
    vehicles: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    next_code: { type: String, default: null },
    collaborators: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
});

const editing = !!props.requisition.id;
const form = useForm({
    requested_at: props.requisition.requested_at,
    detail: props.requisition.detail || '',
    detail_format: props.requisition.detail_format ?? null,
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
    items: props.requisition.items,
    payment_kind: props.requisition.payment_kind || '',
    supplier_id: props.requisition.supplier_id ?? '',
    payment_due_date: props.requisition.payment_due_date || '',
    payment_method: props.requisition.payment_method || 'TRANSFERENCIA',
    currency: props.requisition.currency || 'PEN',
    exchange_rate: props.requisition.exchange_rate ?? '',
    invoice_number: props.requisition.invoice_number || '',
    invoice_date: props.requisition.invoice_date || '',
});
// De pago (honorarios, seguros…): sin productos ni cotización; al aprobarse queda por programar en Tesorería
const isPayment = computed(() => !!form.payment_kind);
const today = new Date().toLocaleDateString('en-CA');

// Agencia del maestro de sedes (sisgere ComboBox11): su dirección llena la sede y el lugar de entrega
function onAgency() {
    const branch = props.branches.find((b) => b.name === form.agency);
    if (branch?.address) { form.site = branch.address; form.delivery_place = branch.place; }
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
    form.items = form.items.filter((i) => i.product.trim() !== '');
    if (form.is_express) form.currency = 'PEN';
    form.transform((d) => ({ ...d, payment_kind: d.payment_kind || null, is_express: d.is_express && !d.payment_kind, classification: d.classification || null, vehicle_id: d.vehicle_id || null, requester_id: d.requester_id || null, requested_by: d.requester_id || savedName ? d.requested_by : '', area: d.requester_id || savedName ? d.area : '' }));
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
                <p class="text-body-secondary small mb-0">{{ isPayment ? 'Al registrarlo pasa directo a Tesorería para programar el pago: no necesita aprobación, productos ni cotización.' : 'Lo revisa gerencia; luego logística detalla los productos, cotiza y emite la orden.' }}</p>
            </div>
        </div>

        <form novalidate @submit.prevent="submit">
            <div class="card shadow-sm mb-3">
                <div class="card-body">
                    <label class="form-label small fw-semibold" for="rq-kind">¿Qué necesitas? *</label>
                    <select id="rq-kind" v-model="form.payment_kind" class="form-select" :class="{ 'is-invalid': err('payment_kind') }">
                        <option value="">Compra de productos o servicios (con cotización)</option>
                        <optgroup label="Pagos sin productos ni cotización">
                            <option v-for="(label, key) in options.payment_kinds" :key="key" :value="key">{{ label }}</option>
                        </optgroup>
                    </select>
                    <div class="invalid-feedback">{{ err('payment_kind') }}</div>
                </div>
            </div>

            <!-- Express: gasto menor, lo valida la jefatura inmediata o contabilidad y va con un solo proveedor -->
            <div v-if="!isPayment && (options.express_limit > 0 || form.is_express)" class="card shadow-sm mb-3" :class="{ 'border-warning': form.is_express }">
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
                        <input id="rq-site" v-model="form.site" class="form-control" maxlength="255" />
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
                        <DeliveryPlace id="rq-delivery" v-model="form.delivery_place" :addresses="branches.filter((b) => b.place)" :error="err('delivery_place')" />
                    </div>
                    <div class="col-12">
                        <div id="rq-detail-label" class="form-label small fw-semibold">Glosa *</div>
                        <GlosaEditor v-model="form.detail" v-model:format="form.detail_format" labelledby="rq-detail-label" :error="err('detail') || err('detail_format')" />
                    </div>
                </div>
            </div>

            <div v-if="isPayment" class="card shadow-sm mb-3">
                <div class="card-header bg-transparent fw-semibold">Datos del pago</div>
                <div class="card-body row g-3">
                    <div class="col-md-8">
                        <label class="form-label small fw-semibold" for="rq-supplier">¿A quién se paga? *</label>
                        <select id="rq-supplier" v-model="form.supplier_id" class="form-select" :class="{ 'is-invalid': err('supplier_id') }">
                            <option value="" disabled>Elige…</option>
                            <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }} · {{ s.ruc }}</option>
                        </select>
                        <div class="invalid-feedback">{{ err('supplier_id') }}</div>
                        <div class="form-text">Si no aparece, primero se registra en Proveedores con su RUC y su cuenta.</div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold" for="rq-due">Fecha de pago *</label>
                        <input id="rq-due" v-model="form.payment_due_date" type="date" class="form-control" :class="{ 'is-invalid': err('payment_due_date') }" />
                        <div class="invalid-feedback">{{ err('payment_due_date') }}</div>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label small fw-semibold" for="rq-pay-amount">Monto a pagar *</label>
                        <input id="rq-pay-amount" v-model="form.amount" type="number" min="0.01" step="0.01" class="form-control" :class="{ 'is-invalid': err('amount') }" />
                        <div class="invalid-feedback">{{ err('amount') }}</div>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label small fw-semibold" for="rq-currency">Moneda *</label>
                        <input v-if="form.is_express" id="rq-currency" class="form-control" :value="options.currencies.PEN" readonly />
                        <select v-else id="rq-currency" v-model="form.currency" class="form-select" :class="{ 'is-invalid': err('currency') }"><option v-for="(label, code) in options.currencies" :key="code" :value="code">{{ label }}</option></select>
                        <div class="invalid-feedback">{{ err('currency') }}</div>
                    </div>
                    <div v-if="form.currency === 'USD' && !form.is_express" class="col-6 col-md-4">
                        <label class="form-label small fw-semibold" for="rq-rate">Tipo de cambio *</label>
                        <input id="rq-rate" v-model="form.exchange_rate" type="number" min="0" step="0.0001" class="form-control" placeholder="S/ por US$ 1" :class="{ 'is-invalid': err('exchange_rate') }" />
                        <div class="invalid-feedback">{{ err('exchange_rate') }}</div>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label small fw-semibold" for="rq-method">Medio de pago *</label>
                        <select id="rq-method" v-model="form.payment_method" class="form-select"><option v-for="m in options.payment_methods" :key="m" :value="m">{{ m }}</option></select>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label small fw-semibold" for="rq-docnum">N.º del comprobante</label>
                        <input id="rq-docnum" v-model.trim="form.invoice_number" class="form-control font-monospace" maxlength="40" placeholder="E001-15" :class="{ 'is-invalid': err('invoice_number') }" />
                        <div class="invalid-feedback">{{ err('invoice_number') }}</div>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label small fw-semibold" for="rq-docdate">Fecha del comprobante</label>
                        <input id="rq-docdate" v-model="form.invoice_date" type="date" :max="today" class="form-control" :class="{ 'is-invalid': err('invoice_date') }" />
                        <div class="invalid-feedback">{{ err('invoice_date') }}</div>
                    </div>
                    <div class="col-12 form-text mt-1">El PDF se adjunta después de registrar, en «Adjuntar comprobante».</div>
                </div>
            </div>

            <!-- Datos que la web suma al ERP: clasificación y prioridad (gerencia), vehículo del maestro y kilometraje -->
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-transparent fw-semibold">Datos adicionales</div>
                <div class="card-body row g-3">
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label small fw-semibold" for="rq-class">Clasificación{{ isPayment ? '' : ' *' }}</label>
                        <select id="rq-class" v-model="form.classification" class="form-select" :class="{ 'is-invalid': err('classification') }">
                            <option value="" :disabled="!isPayment">{{ isPayment ? '— Sin clasificación —' : 'Elige…' }}</option>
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

            <div v-if="!isPayment" class="card shadow-sm mb-3">
                <div class="card-header bg-transparent">
                    <span class="fw-semibold">Productos y servicios{{ form.is_express ? ' *' : '' }}</span>
                    <span v-if="!form.is_express" class="small text-body-secondary d-block">Opcional: si solo escribes la glosa, logística los detalla después de la aprobación.</span>
                </div>
                <div class="card-body"><ItemLines :items="form.items" :products="products" :units="options.units" :errors="form.errors" /></div>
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
