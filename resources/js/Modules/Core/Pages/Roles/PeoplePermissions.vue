<script setup>
import { ref, computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';

/** Permisos que se suman a una persona en esta empresa, sin cambiarle el rol */
const props = defineProps({
    people: { type: Array, required: true },
    groups: { type: Array, required: true },
    effective: { type: Object, required: true },
});

// Quién marca asistencia se decide por rol (el servidor tampoco lo acepta por persona)
const ROLE_ONLY = ['attendance.mark'];
const current = ref(props.people.find((p) => p.extra.length)?.id ?? props.people[0]?.id);
const search = ref('');
const find = ref('');
const form = useForm({ permissions: [] });
const person = computed(() => props.people.find((p) => p.id === current.value));
watch(person, (p) => { form.permissions = [...(p?.extra || [])]; form.clearErrors(); }, { immediate: true });

const byRole = computed(() => new Set(props.effective[person.value?.role] || []));
const changed = computed(() => [...form.permissions].sort().join() !== [...(person.value?.extra || [])].sort().join());
const has = (text, q) => text.toLowerCase().includes(q.trim().toLowerCase());
const shownPeople = computed(() => props.people.filter((p) => has(`${p.name} ${p.role_name}`, find.value)).sort((a, b) => (b.extra.length > 0) - (a.extra.length > 0)));
const shownGroups = computed(() => props.groups.map((g) => ({ ...g, permissions: g.permissions.filter((p) => !ROLE_ONLY.includes(p.slug) && has(p.name, search.value)) })).filter((g) => g.permissions.length));
const save = () => form.put(`/settings/roles/people/${current.value}`, { preserveScroll: true });
</script>

<template>
    <div v-if="!people.length" class="surface"><div class="dash-empty">
        <span class="dash-empty-icon"><i class="bi bi-people"></i></span>
        <p class="dash-empty-title">No hay personal de gestión en esta empresa</p>
    </div></div>
    <div v-else class="row g-3">
        <div class="col-12 col-lg-3">
            <div class="search-field mb-2"><i class="bi bi-search" aria-hidden="true"></i><input v-model="find" type="search" class="form-control" placeholder="Buscar persona…" aria-label="Buscar persona" /></div>
            <nav class="surface role-nav" role="tablist" aria-label="Personas" style="max-height: 45vh; overflow-y: auto">
                <button v-for="p in shownPeople" :key="p.id" type="button" role="tab" :aria-selected="current === p.id" class="role-nav-item" :class="{ 'is-active': current === p.id }" @click="current = p.id">
                    <span class="min-w-0"><span class="d-block text-truncate">{{ p.name }}</span><small class="d-block role-nav-sub text-truncate">{{ p.role_name }}</small></span>
                    <span v-if="p.extra.length" class="status-pill tone-emerald flex-shrink-0">+{{ p.extra.length }}</span>
                </button>
            </nav>
        </div>
        <div class="col-12 col-lg-9">
            <section class="surface">
                <header class="surface-head role-head">
                    <div class="min-w-0">
                        <h2 class="surface-title">{{ person?.name }}</h2>
                        <p class="surface-sub">Sigue siendo {{ person?.role_name }}. Marca lo que además podrá hacer solo esta persona en esta empresa.</p>
                    </div>
                    <button type="button" class="btn btn-sm btn-primary" :disabled="!changed || form.processing" @click="save"><span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span>Guardar cambios</button>
                </header>
                <div class="filter-row">
                    <div class="search-field"><i class="bi bi-search" aria-hidden="true"></i><input v-model="search" type="search" class="form-control" placeholder="Buscar permiso (ej.: aprobar)" aria-label="Buscar permiso" /></div>
                    <span v-if="changed" class="status-pill tone-brand ms-auto">Cambios sin guardar</span>
                </div>
                <div class="surface-pad d-flex flex-column gap-2">
                    <p class="cell-sub mb-0">Para autorizar pagos no hace falta un permiso: designa a la persona en Compras y tesorería › Apoderados y firmas.</p>
                    <div v-for="g in shownGroups" :key="g.key" class="perm-group">
                        <p class="perm-group-title mb-2">{{ g.label }}</p>
                        <div class="row g-1 ps-4">
                            <div v-for="p in g.permissions" :key="p.slug" class="col-12 col-md-6"><div class="form-check">
                                <input v-if="byRole.has(p.slug)" :id="`own-${p.slug}`" class="form-check-input" type="checkbox" checked disabled />
                                <input v-else :id="`own-${p.slug}`" v-model="form.permissions" class="form-check-input" type="checkbox" :value="p.slug" />
                                <label class="form-check-label small" :for="`own-${p.slug}`">{{ p.name }}
                                    <span v-if="byRole.has(p.slug)" class="text-body-secondary">· por su rol</span>
                                    <span v-else-if="form.permissions.includes(p.slug)" class="status-pill tone-emerald ms-1">Solo esta persona</span></label>
                            </div></div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </div>
</template>
