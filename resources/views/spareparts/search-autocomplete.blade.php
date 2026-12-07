@extends('spareparts.search')

@push('styles')
<style>
    .spare-autocomplete{position:relative}
    .spare-suggestions{position:absolute;top:calc(100% + 4px);left:0;right:0;z-index:1050;background:#fff;border:1px solid #d0d5dd;border-radius:10px;box-shadow:0 8px 24px rgba(16,24,40,.15);overflow:hidden}
    .spare-suggestions[hidden]{display:none!important}
    .spare-suggestions-list{list-style:none;padding:0;margin:0;max-height:300px;overflow-y:auto;overscroll-behavior:contain}
    .spare-suggestion-option{padding:.65rem .8rem;border-bottom:1px solid #eef2f6;cursor:pointer;color:#101828;overflow-wrap:anywhere}
    .spare-suggestion-option:last-child{border-bottom:0}
    .spare-suggestion-option:hover,.spare-suggestion-option[aria-selected="true"]{background:#eaf2fb}
    .spare-suggestion-code{font-weight:800;font-size:.9rem}
    .spare-suggestion-name{font-size:.82rem;color:#475467}
    .spare-suggestion-source{font-size:.72rem;color:#475467;background:#e8eef5;border-radius:5px;padding:.1rem .35rem;white-space:nowrap}
    .spare-suggestion-status{font-size:.82rem;color:#475467;padding:.55rem .8rem}
    .spare-suggestion-status:empty{display:none}
</style>
@endpush

@push('scripts')
<script>
(() => {
    'use strict';
    const input = document.getElementById('spare-code');
    const database = document.getElementById('spare-database');
    if (!input || !database || !input.form || input.dataset.autocompleteReady) return;
    input.dataset.autocompleteReady = '1';
    const endpoint = @json(route('spareparts.suggestions'));
    const minLength = 3;
    const debounceMs = 300;

    // Keep the original form and its exact-code search intact.
    const wrapper = document.createElement('div');
    wrapper.className = 'spare-autocomplete';
    input.parentNode.insertBefore(wrapper, input);
    wrapper.appendChild(input);
    const panel = document.createElement('div');
    panel.className = 'spare-suggestions';
    panel.hidden = true;
    const list = document.createElement('ul');
    list.className = 'spare-suggestions-list';
    list.id = 'spare-suggestions-list';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', 'Rekomendasi kode sparepart');
    const status = document.createElement('div');
    status.className = 'spare-suggestion-status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    panel.append(list, status);
    wrapper.appendChild(panel);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', list.id);
    input.setAttribute('aria-expanded', 'false');
    // Explicitly escape punctuation for the current HTML pattern (v flag).
    input.setAttribute('pattern', '[A-Za-z0-9._\\(\\)\\/ \\-]+');
    const help = document.createElement('div');
    help.className = 'form-text';
    help.id = 'spare-autocomplete-help';
    help.textContent = 'Ketik minimal 3 karakter kode barang, lalu pilih rekomendasi. Klik Cari Sparepart untuk mengecek stok.';
    wrapper.insertAdjacentElement('afterend', help);
    input.setAttribute('aria-describedby', [input.getAttribute('aria-describedby'), help.id].filter(Boolean).join(' '));

    let timer = null;
    let pending = null;
    let generation = 0;
    let items = [];
    let active = -1;

    function clearOptions() {
        items = [];
        active = -1;
        list.replaceChildren();
        input.removeAttribute('aria-activedescendant');
    }

    function cancelPending() {
        generation++;
        clearTimeout(timer);
        timer = null;
        if (pending) pending.abort();
        pending = null;
        input.removeAttribute('aria-busy');
    }

    function close() {
        cancelPending();
        clearOptions();
        status.textContent = '';
        panel.hidden = true;
        input.setAttribute('aria-expanded', 'false');
    }

    function show(message) {
        status.textContent = message;
        panel.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    function setActive(index) {
        if (!items.length) return;
        active = (index + items.length) % items.length;
        Array.from(list.children).forEach((option, i) => {
            option.setAttribute('aria-selected', i === active ? 'true' : 'false');
        });
        const selected = list.children[active];
        input.setAttribute('aria-activedescendant', selected.id);
        selected.scrollIntoView({block: 'nearest'});
    }

    function choose(index) {
        if (!items[index]) return;
        input.value = items[index].item_code;
        // Focus first, then cancel any request triggered by the focus handler.
        input.focus();
        close();
    }

    function render(data) {
        clearOptions();
        items = Array.isArray(data.items) ? data.items : [];
        items.forEach((item, index) => {
            const option = document.createElement('li');
            option.id = 'spare-suggestion-' + index;
            option.className = 'spare-suggestion-option';
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            const top = document.createElement('div');
            top.className = 'd-flex flex-wrap justify-content-between align-items-center gap-1';
            const code = document.createElement('span');
            code.className = 'spare-suggestion-code';
            code.textContent = item.item_code;
            const source = document.createElement('span');
            source.className = 'spare-suggestion-source';
            source.textContent = (item.sources || []).map(value => 'AS_' + value).join(' / ');
            top.append(code, source);
            const name = document.createElement('div');
            name.className = 'spare-suggestion-name';
            name.textContent = item.item_name || '';
            option.append(top, name);
            option.addEventListener('mousedown', event => event.preventDefault());
            option.addEventListener('click', () => choose(index));
            list.appendChild(option);
        });
        const message = items.length ? `${items.length} rekomendasi kode barang.` : 'Tidak ada kode barang yang cocok.';
        show(data.partial ? message + ' Sebagian database tidak dapat diakses.' : message);
    }

    function schedule() {
        close();
        const query = input.value.trim();
        if (query.length < minLength || !/^[A-Za-z0-9._()\/ -]+$/.test(query)) return;
        const source = database.value;
        const token = generation;
        show('Mencari rekomendasi...');
        timer = setTimeout(async () => {
            timer = null;
            const controller = new AbortController();
            pending = controller;
            input.setAttribute('aria-busy', 'true');
            try {
                const url = new URL(endpoint, window.location.href);
                url.searchParams.set('q', query);
                url.searchParams.set('database', source);
                const response = await fetch(url, {
                    headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: controller.signal,
                });
                if (token !== generation) return;
                if (response.redirected || response.status === 401 || response.status === 419) {
                    show('Sesi berakhir. Silakan login kembali.');
                    return;
                }
                if (response.status === 403) {
                    show('Anda tidak memiliki akses rekomendasi.');
                    return;
                }
                if (!response.ok) throw new Error('HTTP ' + response.status);
                const data = await response.json();
                if (token !== generation) return;
                if (data.unavailable) throw new Error('ERP unavailable');
                render(data);
            } catch (error) {
                if (token !== generation || error.name === 'AbortError') return;
                show('Rekomendasi gagal dimuat. Anda tetap dapat mengetik kode lengkap dan mencari seperti biasa.');
            } finally {
                if (token === generation) {
                    pending = null;
                    input.removeAttribute('aria-busy');
                }
            }
        }, debounceMs);
    }

    input.addEventListener('input', event => {
        if (!event.isComposing) schedule();
    });
    input.addEventListener('compositionstart', close);
    input.addEventListener('compositionend', schedule);
    input.addEventListener('focus', schedule);
    database.addEventListener('change', () => {
        close();
        if (document.activeElement === input) schedule();
    });
    input.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'Escape' && !panel.hidden) {
            event.preventDefault();
            close();
        } else if (event.key === 'Tab') {
            close();
        } else if (event.key === 'ArrowDown' && items.length) {
            event.preventDefault();
            setActive(active + 1);
        } else if (event.key === 'ArrowUp' && items.length) {
            event.preventDefault();
            setActive(active < 0 ? items.length - 1 : active - 1);
        } else if (event.key === 'Enter' && !panel.hidden && active >= 0) {
            event.preventDefault();
            choose(active);
        }
    });
    document.addEventListener('pointerdown', event => {
        if (!wrapper.contains(event.target)) close();
    });
    document.addEventListener('focusin', event => {
        if (!wrapper.contains(event.target)) close();
    });
    input.form.addEventListener('submit', close);
})();
</script>
@endpush
