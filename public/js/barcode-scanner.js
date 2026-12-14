/**
 * Lector HID (pistola): teclea muy rápido y termina con Enter (o Tab).
 *
 * El primer carácter llega al campo con foco; los siguientes de la ráfaga se
 * retienen. Al terminar:
 *  - Caja (POS): evento `hw-barcode`; la caja busca el código completo.
 *  - Formularios con campo de código (`data-barcode-scan`): el código va a ese campo.
 *  - Cualquier otro campo de texto (p. ej. la búsqueda de una tabla): el código
 *    completo queda escrito donde estaba el cursor.
 * Si la ráfaga se corta sin Enter (persona tecleando rápido), lo retenido se
 * devuelve al campo, así que no se pierde texto.
 */
(function () {
    'use strict';
    if (window.__hwBarcodeBound) return;
    window.__hwBarcodeBound = true;

    // Milisegundos máximos entre teclas de una misma lectura. Ajustable por página.
    var GAP = Number(window.HW_BARCODE_GAP) > 0 ? Number(window.HW_BARCODE_GAP) : 80;
    // Lectores inalámbricos hacen pausas cortas a mitad de la lectura.
    var JITTER = GAP * 2;
    var MIN = 4;

    var buf = '';
    var held = '';
    var target = null;
    var lastAt = 0;
    var timer = null;

    function isProtected(el) {
        if (!el || !el.tagName) return false;
        var tag = el.tagName.toLowerCase();
        if (tag === 'textarea' || tag === 'select') return true;
        if (tag === 'input') {
            var t = (el.type || '').toLowerCase();
            if (t === 'password' || t === 'email' || t === 'number' || t === 'date') return true;
            if (el.getAttribute('data-pos-qty') !== null) return true;
            if (el.getAttribute('data-pos-tendered') !== null) return true;
        }
        return false;
    }

    function isTextField(el) {
        if (!el || !el.tagName || el.tagName.toLowerCase() !== 'input' || isProtected(el)) return false;
        if (el.readOnly || el.disabled) return false;
        var t = (el.type || 'text').toLowerCase();
        return t === 'text' || t === 'search' || t === 'tel' || t === 'url' || t === '';
    }

    function notify(el) {
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function insertAtCaret(el, text) {
        if (!text) return;
        var v = el.value || '';
        var s = typeof el.selectionStart === 'number' ? el.selectionStart : v.length;
        var e = typeof el.selectionEnd === 'number' ? el.selectionEnd : s;
        el.value = v.slice(0, s) + text + v.slice(e);
        try { el.setSelectionRange(s + text.length, s + text.length); } catch (err) {}
        notify(el);
    }

    // Quita el primer carácter de la lectura, que ya entró al campo con foco.
    function removeLeaked(el, ch) {
        if (!isTextField(el) || !ch) return;
        var v = el.value || '';
        var pos = typeof el.selectionStart === 'number' ? el.selectionStart : v.length;
        if (pos > 0 && v.charAt(pos - 1) === ch) {
            el.value = v.slice(0, pos - 1) + v.slice(pos);
            try { el.setSelectionRange(pos - 1, pos - 1); } catch (err) {}
            notify(el);
        }
    }

    function reset() {
        clearTimeout(timer);
        timer = null;
        buf = '';
        held = '';
        target = null;
    }

    // La ráfaga terminó sin Enter: era texto normal; se devuelve lo retenido.
    function flush() {
        if (held && isTextField(target)) {
            insertAtCaret(target, held);
        }
        reset();
    }

    function emit(code, el) {
        document.dispatchEvent(new CustomEvent('hw-barcode', { detail: { code: code } }));

        if (document.getElementById('pos-root')) {
            if (!(el && el.getAttribute && el.getAttribute('data-pos-barcode') !== null)) {
                removeLeaked(el, code.charAt(0));
            }
            return;
        }

        var field = document.querySelector('[data-barcode-scan], input[name*="barcode"]');
        if (field) {
            if (field !== el) removeLeaked(el, code.charAt(0));
            field.value = code;
            notify(field);
            field.focus();
            return;
        }

        if (isTextField(el)) {
            insertAtCaret(el, code.slice(1));
        }
    }

    document.addEventListener('keydown', function (ev) {
        if (ev.ctrlKey || ev.altKey || ev.metaKey) return;
        if (isProtected(ev.target)) {
            if (buf) flush();
            return;
        }

        var now = Date.now();
        var interval = now - lastAt;
        lastAt = now;

        if ((ev.key === 'Enter' || ev.key === 'Tab') && buf) {
            if (buf.length >= MIN && held && interval <= JITTER) {
                ev.preventDefault();
                ev.stopPropagation();
                var code = buf.trim();
                var el = target;
                reset();
                if (code.length >= MIN) emit(code, el);
                return;
            }
            flush();
            return;
        }

        if (!ev.key || ev.key.length !== 1) return;

        var continues = interval <= GAP || (buf.length >= MIN && interval <= JITTER);
        if (!continues || ev.target !== target) {
            flush();
        }

        if (!buf) {
            target = ev.target;
        } else {
            ev.preventDefault();
            ev.stopPropagation();
            held += ev.key;
        }
        buf += ev.key;

        clearTimeout(timer);
        timer = setTimeout(flush, JITTER + 20);
    }, true);
})();
