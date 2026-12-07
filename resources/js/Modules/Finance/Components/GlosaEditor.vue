<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { COLORS, fillEditor, readEditor } from '@/Modules/Finance/glosa';

defineProps({ labelledby: { type: String, required: true }, error: { type: String, default: '' }, max: { type: Number, default: 1000 } });
const text = defineModel({ type: String, default: '' });
const format = defineModel('format', { type: Array, default: null });

const STYLES = [['bold', 'bi-type-bold', 'Negrita'], ['italic', 'bi-type-italic', 'Cursiva'], ['underline', 'bi-type-underline', 'Subrayado']];

const el = ref(null);
const active = ref({});

function sync() {
    const read = readEditor(el.value);
    text.value = read.text;
    format.value = read.format;
}
function exec(command, value) {
    el.value.focus();
    document.execCommand('styleWithCSS', false, false);
    document.execCommand(command, false, value);
    sync();
    track();
}
function track() {
    if (!el.value?.contains(document.getSelection()?.anchorNode)) return;
    active.value = Object.fromEntries(STYLES.map(([c]) => [c, document.queryCommandState(c)]));
}
// Con texto seleccionado lo limpia; sin selección, lo que se escriba después sale normal
function clear() {
    el.value.focus();
    if (!document.getSelection().isCollapsed) return exec('removeFormat');
    for (const [command] of STYLES) if (document.queryCommandState(command)) exec(command);
    exec('foreColor', getComputedStyle(el.value).color);
}
// Lo pegado entra como texto: el formato de Word u otra página no se arrastra
const paste = (e) => exec('insertText', e.clipboardData.getData('text/plain').replace(/\r\n?/g, '\n'));

onMounted(() => {
    fillEditor(el.value, text.value, format.value);
    document.addEventListener('selectionchange', track);
});
onBeforeUnmount(() => document.removeEventListener('selectionchange', track));
</script>

<template>
    <div>
        <div class="d-flex flex-wrap align-items-center gap-1 mb-1" role="toolbar" aria-label="Formato de la glosa">
            <button v-for="[command, icon, name] in STYLES" :key="command" type="button" class="btn btn-sm btn-outline-secondary" :class="{ active: active[command] }"
                :title="name" :aria-label="name" :aria-pressed="!!active[command]" @mousedown.prevent @click="exec(command)"><i class="bi" :class="icon"></i></button>
            <button v-for="[color, name] in COLORS" :key="color" type="button" class="btn btn-sm btn-outline-secondary" :title="`Color ${name.toLowerCase()}`" :aria-label="`Color ${name.toLowerCase()}`"
                @mousedown.prevent @click="exec('foreColor', color)"><i class="bi bi-circle-fill" :style="{ color }"></i></button>
            <button type="button" class="btn btn-sm btn-outline-secondary" title="Quitar formato" aria-label="Quitar formato" @mousedown.prevent @click="clear"><i class="bi bi-eraser"></i></button>
            <small class="ms-auto" :class="text.length > max ? 'text-danger' : 'text-body-secondary'">{{ text.length }} / {{ max }}</small>
        </div>
        <div ref="el" class="form-control h-auto" :class="{ 'is-invalid': error }" style="min-height: 6rem; white-space: pre-wrap; overflow-wrap: anywhere" contenteditable="true"
            role="textbox" aria-multiline="true" aria-required="true" :aria-labelledby="labelledby" @input="sync" @paste.prevent="paste" @drop.prevent></div>
        <div class="invalid-feedback">{{ error }}</div>
    </div>
</template>
