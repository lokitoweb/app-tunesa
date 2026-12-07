<script setup>
import { ref, watch } from 'vue';

// Lugar de entrega: las agencias de la empresa o, si no es ninguna, otra dirección escrita
const props = defineProps({
    id: { type: String, required: true },
    addresses: { type: Array, default: () => [] },
    error: { type: String, default: '' },
    small: { type: Boolean, default: false },
});
const place = defineModel({ type: String, default: '' });
const OTHER = '__other';
const known = (v) => props.addresses.some((a) => a.place === v);
const other = ref(!!place.value && !known(place.value));
watch(place, (v) => { if (known(v)) other.value = false; else if (v) other.value = true; });

function pick(event) {
    other.value = event.target.value === OTHER;
    place.value = other.value ? '' : event.target.value;
}
</script>

<template>
    <div>
        <select v-if="addresses.length" :id="id" class="form-select" :class="{ 'form-select-sm': small, 'is-invalid': error && !other }" :value="other ? OTHER : place" aria-label="Lugar de entrega" @change="pick">
            <option value="">Elige la agencia donde se entrega…</option>
            <option v-for="a in addresses" :key="a.place" :value="a.place">{{ a.place }}</option>
            <option :value="OTHER">Otra dirección…</option>
        </select>
        <input v-if="other || !addresses.length" :id="addresses.length ? null : id" v-model.trim="place" maxlength="255" class="form-control" :class="{ 'form-control-sm': small, 'is-invalid': error, 'mt-1': addresses.length }" placeholder="Escribe la dirección" aria-label="Dirección de entrega" />
        <div v-if="error" class="small text-danger mt-1">{{ error }}</div>
    </div>
</template>
