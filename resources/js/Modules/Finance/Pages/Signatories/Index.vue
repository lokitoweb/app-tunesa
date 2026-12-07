<script setup>
import { ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AppLayout from '@/Modules/Core/Layouts/AppLayout.vue';
import AppModal from '@/Modules/Core/Components/AppModal.vue';
import { useTenantPicker } from '@/Modules/Core/Composables/useTenantPicker';

const props = defineProps({
    signatories: { type: Array, default: () => [] },
    users: { type: Array, default: () => [] },
    express_limit: { type: Number, default: null },
});

const limit = useForm({ express_limit: props.express_limit });

const { ensureTenant } = useTenantPicker();
const showForm = ref(false);
const fileInput = ref(null);
const blank = () => ({ id: null, user_id: '', position: '', can_authorize: false, can_approve: false, is_legal_representative: false, is_active: true, signature: null });
const form = useForm(blank());

function open(s = null) {
    if (!s && !ensureTenant({ message: 'El apoderado pertenece a una empresa.' })) return;
    Object.assign(form, s ? { ...blank(), ...s, signature: null } : blank());
    form.clearErrors();
    if (fileInput.value) fileInput.value.value = '';
    showForm.value = true;
}
function submit() {
    form.transform((d) => {
        const out = { ...d, can_authorize: d.can_authorize ? 1 : 0, can_approve: d.can_approve ? 1 : 0, is_legal_representative: d.is_legal_representative ? 1 : 0, is_active: d.is_active ? 1 : 0 };
        if (d.id) delete out.user_id;
        if (!d.signature) delete out.signature;
        return out;
    }).post(form.id ? `/signatories/${form.id}` : '/signatories', { preserveScroll: true, forceFormData: true, onSuccess: () => (showForm.value = false) });
}
</script>

<template>
    <AppLayout title="Apoderados y firmas">
        <header class="page-head">
            <div class="page-head-text">
                <h1 class="page-title">Apoderados y firmas</h1>
                <p class="page-subtitle">Designa quién valida los requerimientos, quién autoriza los pagos y quién es el representante legal. Validar y autorizar se hace en el sistema; la solicitud de cotización, la OC/OS y la orden de pago llevan solo la firma del representante legal.</p>
            </div>
            <div class="page-actions">
                <button type="button" class="btn btn-primary" @click="open()"><i class="bi bi-plus-lg me-1"></i>Designar apoderado</button>
            </div>
        </header>

        <section v-if="express_limit !== null" class="surface mb-3">
            <form class="surface-pad d-flex flex-wrap align-items-end gap-2" novalidate @submit.prevent="limit.put('/signatories/express-limit', { preserveScroll: true })">
                <div>
                    <label class="form-label" for="s-limit">Tope del Requerimiento Express (S/)</label>
                    <input id="s-limit" v-model="limit.express_limit" type="number" min="0" max="100000" step="1" class="form-control" style="max-width: 12rem" :class="{ 'is-invalid': limit.errors.express_limit }" />
                    <div class="invalid-feedback">{{ limit.errors.express_limit }}</div>
                </div>
                <button type="submit" class="btn btn-light border" :disabled="limit.processing">Guardar tope</button>
                <p class="cell-sub mb-2">Bajo ese monto lo valida la jefatura inmediata, sin gerencia. Con 0 no hay Express.</p>
            </form>
        </section>

        <section class="surface">
            <div class="table-responsive">
                <table class="table data-table table-cards align-middle mb-0">
                    <thead><tr><th>Persona</th><th>Cargo</th><th>Firma</th><th>Valida requerimientos</th><th>Autoriza pagos</th><th class="text-end"><span class="visually-hidden">Acciones</span></th></tr></thead>
                    <tbody>
                        <tr v-for="s in signatories" :key="s.id" :class="{ 'is-muted': !s.is_active }">
                            <td data-label="Persona" class="cell-main">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="topbar-avatar">{{ (s.name || '?').split(' ').map((w) => w[0]).slice(0, 2).join('') }}</span>
                                    <div class="min-w-0"><div class="cell-title text-truncate">{{ s.name }}</div><div class="cell-sub text-truncate">{{ s.dni || s.email }}</div></div>
                                </div>
                            </td>
                            <td data-label="Cargo">{{ s.position }} <span v-if="s.is_legal_representative" class="status-pill tone-brand ms-1">Representante legal</span> <span v-if="!s.is_active" class="status-pill tone-neutral ms-1">Inactivo</span></td>
                            <td data-label="Firma">
                                <span v-if="s.has_signature" class="signature-box"><img :src="`/signatories/${s.id}/signature`" alt="Firma" /></span>
                                <span v-else-if="s.is_legal_representative" class="status-pill tone-amber">Falta su firma</span>
                                <span v-else class="cell-sub">No requiere</span>
                            </td>
                            <td data-label="Valida requerimientos">
                                <span v-if="s.can_approve" class="status-pill tone-emerald"><i class="bi bi-check2-circle"></i>Valida</span>
                                <span v-else class="cell-sub">No</span>
                            </td>
                            <td data-label="Autoriza pagos">
                                <span v-if="s.can_authorize" class="status-pill tone-emerald"><i class="bi bi-check2-circle"></i>Autoriza</span>
                                <span v-else class="cell-sub">No</span>
                            </td>
                            <td class="cell-actions"><div class="row-actions"><button type="button" class="icon-btn" :title="`Editar ${s.name}`" :aria-label="`Editar ${s.name}`" @click="open(s)"><i class="bi bi-pencil"></i></button></div></td>
                        </tr>
                        <tr v-if="!signatories.length" class="row-empty">
                            <td colspan="6">
                                <div class="dash-empty">
                                    <span class="dash-empty-icon"><i class="bi bi-pen"></i></span>
                                    <p class="dash-empty-title">Aún no hay apoderados</p>
                                    <p class="dash-empty-text">Designa al representante legal, quién valida los requerimientos y quién autoriza los pagos.</p>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <AppModal :show="showForm" :title="form.id ? 'Editar apoderado' : 'Designar apoderado'" :busy="form.processing" @close="showForm = false">
            <form id="sig-form" class="row g-3" novalidate @submit.prevent="submit">
                <div v-if="!form.id" class="col-12">
                    <label class="form-label" for="s-user">Persona *</label>
                    <select id="s-user" v-model="form.user_id" class="form-select" :class="{ 'is-invalid': form.errors.user_id }">
                        <option value="">Elige…</option>
                        <option v-for="u in users" :key="u.id" :value="u.id">{{ u.label }}</option>
                    </select>
                    <div class="invalid-feedback">{{ form.errors.user_id }}</div>
                    <div class="form-text">Si es de otra empresa del grupo, primero dale acceso en Acceso a varias empresas.</div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="s-pos">Cargo *</label>
                    <input id="s-pos" v-model="form.position" class="form-control" maxlength="100" placeholder="Gerente general" :class="{ 'is-invalid': form.errors.position }" />
                    <div class="invalid-feedback">{{ form.errors.position }}</div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="s-sig">Firma escaneada (PNG o JPG, máx. 2 MB){{ signatories.find((s) => s.id === form.id)?.has_signature ? ' — reemplaza la actual' : '' }}</label>
                    <input id="s-sig" ref="fileInput" type="file" accept="image/png,image/jpeg" class="form-control" :class="{ 'is-invalid': form.errors.signature }" @input="form.signature = $event.target.files[0]" />
                    <div class="invalid-feedback">{{ form.errors.signature }}</div>
                    <div class="form-text">{{ form.is_legal_representative ? 'Saldrá en la solicitud de cotización, la OC/OS y la orden de pago. Mejor en PNG con fondo blanco o transparente.' : 'No sale en compras ni pagos. Súbela solo si RR. HH. elige a esta persona para firmar liquidaciones, CTS o constancias.' }}</div>
                </div>
                <div class="col-12">
                    <div class="form-check form-switch mb-2">
                        <input id="s-approve" v-model="form.can_approve" class="form-check-input" :class="{ 'is-invalid': form.errors.can_approve }" type="checkbox" role="switch" />
                        <label class="form-check-label small" for="s-approve">Valida los requerimientos (si hay alguien designado, solo los designados aprueban)</label>
                        <div class="invalid-feedback">{{ form.errors.can_approve }}</div>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input id="s-legal" v-model="form.is_legal_representative" class="form-check-input" type="checkbox" role="switch" />
                        <label class="form-check-label small" for="s-legal">Representante legal: firma los documentos de compras y pagos (uno por empresa)</label>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input id="s-auth" v-model="form.can_authorize" class="form-check-input" type="checkbox" role="switch" />
                        <label class="form-check-label small" for="s-auth">Autoriza órdenes de pago (persona designada)</label>
                    </div>
                    <div class="form-check form-switch mb-0">
                        <input id="s-active" v-model="form.is_active" class="form-check-input" type="checkbox" role="switch" />
                        <label class="form-check-label small" for="s-active">Activo</label>
                    </div>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn btn-light border" @click="showForm = false">Cancelar</button>
                <button type="submit" form="sig-form" class="btn btn-primary" :disabled="form.processing">Guardar</button>
            </template>
        </AppModal>
    </AppLayout>
</template>
