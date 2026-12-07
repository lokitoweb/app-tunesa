// Glosa con formato: el texto va solo y el formato aparte, por tramos { s: inicio, n: largo, b, i, u, c: color }

// Tonos que se leen sobre fondo claro y oscuro
export const COLORS = [['#dc3545', 'Rojo'], ['#c2570c', 'Naranja'], ['#198754', 'Verde'], ['#0d6efd', 'Azul'], ['#8250df', 'Morado']];

const NL = String.fromCharCode(10);
const NBSP = String.fromCharCode(160);
const isBlock = (node) => ['DIV', 'P'].includes(node?.nodeName);
const unix = (text) => text.split(String.fromCharCode(13)).join('');

const rgb = (hex) => `rgb(${[1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)).join(', ')})`;

/** Parte el texto en tramos para mostrarlo sin HTML guardado */
export function segments(text, format) {
    const out = [];
    let at = 0;
    for (const f of format || []) {
        if (f.s > at) out.push({ text: text.slice(at, f.s) });
        out.push({ ...f, text: text.slice(f.s, f.s + f.n) });
        at = f.s + f.n;
    }
    out.push({ text: text.slice(at) });
    return out.filter((p) => p.text);
}

export const styleOf = (p) => ({
    fontWeight: p.b ? '700' : null,
    fontStyle: p.i ? 'italic' : null,
    textDecoration: p.u ? 'underline' : null,
    color: p.c || null,
});

/** Lee lo escrito en el editor: { text, format } sin espacios sobrantes a los lados */
export function readEditor(root) {
    const parts = [];
    const walk = (node, style) => {
        for (const child of node.childNodes) {
            const block = isBlock(child);
            const before = child.previousSibling;
            if (before && (block ? before.nodeName !== 'BR' : isBlock(before))) parts.push({ text: NL });
            if (child.nodeType === Node.TEXT_NODE) {
                parts.push({ ...style, text: unix(child.data).split(NBSP).join(' ') });
            } else if (child.nodeName === 'BR') {
                parts.push({ text: NL, br: true });
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                // Lo que se ve, sin importar si el navegador lo escribió con etiquetas o con estilos
                const css = getComputedStyle(child);
                const own = {
                    b: css.fontWeight >= 600 || undefined,
                    i: css.fontStyle === 'italic' || undefined,
                    u: style.u || css.textDecorationLine.includes('underline') || undefined,
                    c: COLORS.find(([c]) => rgb(c) === css.color)?.[0],
                };
                walk(child, own);
                // Un renglón vacío es <div><br></div>: su salto ya se contó al empezar el renglón
                if (block && parts.at(-1)?.br) parts.pop();
            }
        }
    };
    walk(root, {});

    const raw = parts.map((p) => p.text).join('');
    const text = raw.trim();
    const format = [];
    let at = raw.trimStart().length - raw.length;
    for (const { text: t, b, i, u, c } of parts) {
        const s = Math.max(at, 0);
        const n = Math.min(at + t.length, text.length) - s;
        at += t.length;
        if (n <= 0 || !(b || i || u || c)) continue;
        const last = format.at(-1);
        if (last && last.s + last.n === s && last.b === b && last.i === i && last.u === u && last.c === c) last.n += n;
        else format.push({ s, n, b, i, u, c });
    }
    return { text, format: format.length ? format : null };
}

/** Arma el contenido del editor con nodos (nunca con HTML guardado) */
export function fillEditor(root, text, format) {
    root.replaceChildren(...segments(format ? text : unix(text), format).map((p) => {
        let node = document.createTextNode(p.text);
        for (const tag of [p.b && 'b', p.i && 'i', p.u && 'u', p.c && 'font'].filter(Boolean)) {
            const el = document.createElement(tag);
            if (tag === 'font') el.color = p.c;
            el.append(node);
            node = el;
        }
        return node;
    }));
}
