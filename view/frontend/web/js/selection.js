/* Preserve only public catalog IDs and quantities. The review endpoint validates every choice. */
(() => {
    'use strict';
    const form = document.getElementById('product_addtocart_form');
    const link = document.querySelector('[data-product-alert-link]');
    if (!form || !link) {
        return;
    }
    const roots = ['qty', 'super_attribute', 'super_group', 'links', 'bundle_option', 'bundle_option_qty', 'options'];
    const numeric = value => /^\d{1,10}(?:\.\d{1,4})?$/.test(String(value));
    const controls = () => Array.from(form.elements).filter(field =>
        roots.includes(field.name.split('[')[0]) && /^(?:\w+)(?:\[\d*\]){0,2}$/.test(field.name)
    );
    const enumerated = field => ['radio', 'checkbox', 'select-one', 'select-multiple'].includes(field.type);
    const original = link.href;

    function updateLink() {
        const url = new URL(original);
        const params = new URLSearchParams();
        let privateChoice = false;
        for (const field of controls()) {
            if (field.disabled || !field.value || (['radio', 'checkbox'].includes(field.type) && !field.checked)) {
                continue;
            }
            if (field.name.startsWith('options[') && !enumerated(field)) {
                privateChoice = true;
                break;
            }
            const values = field.multiple ? Array.from(field.selectedOptions).map(option => option.value) : [field.value];
            for (const value of values) {
                if (numeric(value) && Number(value) > 0) {
                    params.append(field.name, value);
                }
            }
        }
        if (privateChoice || params.toString().length > 3000) {
            url.searchParams.set('choose', '1');
        } else if (params.size) {
            url.searchParams.set('review', '1');
            params.forEach((value, name) => url.searchParams.append(name, value));
        }
        link.href = url.href;
    }
    link.addEventListener('click', updateLink);
    link.addEventListener('contextmenu', updateLink);
    link.addEventListener('auxclick', updateLink);

    if (!location.hash.startsWith('#alert=') || location.hash.length > 8000) {
        return;
    }
    let request;
    try {
        request = JSON.parse(decodeURIComponent(location.hash.slice(7)));
    } catch {
        return;
    }
    if (!request || typeof request !== 'object' || Array.isArray(request)) {
        return;
    }
    const restored = new WeakSet();
    let touched = false;
    for (const event of ['pointerdown', 'keydown']) {
        document.addEventListener(event, ({target}) => {
            if (target.form === form || form.contains(target)) {
                touched = true;
            }
        }, {capture: true});
    }
    function restore() {
        if (touched) {
            return;
        }
        for (const field of controls()) {
            // Reactive themes may replace the initial quantity during Alpine initialization.
            if ((restored.has(field) && (field.name !== 'qty' || field.value === String(request.qty))) ||
                field.disabled || field.readOnly) {
                continue;
            }
            const [root, index, child] = field.name.match(/\w+/g);
            if (root === 'options' && !enumerated(field)) {
                continue;
            }
            let value = request[root];
            if (value === undefined) {
                continue;
            }
            if (index) {
                value = value?.[index] ?? (root === 'super_group' ? 0 : undefined);
            }
            if (child && !Array.isArray(value)) {
                value = value?.[child];
            }
            const values = Array.isArray(value) ? value : [value];
            if (!values.length || !values.every(item => ['string', 'number'].includes(typeof item) && numeric(item))) {
                continue;
            }
            const picks = values.map(String);
            if (root === 'super_attribute') {
                const group = document.querySelector('.swatch-attribute[data-attribute-id="' + index + '"]');
                const swatch = group?.querySelector('.swatch-option[data-option-id="' + picks[0] + '"]');
                if (swatch && !swatch.classList.contains('disabled')) {
                    if (!swatch.classList.contains('selected')) {
                        swatch.click();
                    }
                    restored.add(field);
                    continue;
                }
                const dropdown = group?.querySelector('select.swatch-select');
                if (dropdown && !dropdown.disabled &&
                    Array.from(dropdown.options).some(option => !option.disabled && option.value === picks[0])) {
                    dropdown.value = picks[0];
                    dropdown.dispatchEvent(new Event('change', {bubbles: true}));
                    restored.add(field);
                    continue;
                }
                if (field.type === 'hidden') {
                    continue;
                }
            }
            if (['checkbox', 'radio'].includes(field.type)) {
                const checked = picks.includes(field.value);
                if (field.type === 'radio' && !checked) {
                    continue;
                }
                field.checked = checked;
            } else if (field.tagName === 'SELECT') {
                const options = Array.from(field.options);
                if (!options.some(option => !option.disabled && picks.includes(option.value))) {
                    continue;
                }
                options.forEach(option => { option.selected = !option.disabled && picks.includes(option.value); });
            } else if (['qty', 'super_group', 'bundle_option_qty'].includes(root) && ['text', 'number'].includes(field.type)) {
                field.value = picks[0];
            } else {
                continue;
            }
            restored.add(field);
            field.dispatchEvent(new Event('input', {bubbles: true}));
            field.dispatchEvent(new Event('change', {bubbles: true}));
        }
    }
    // Luma can render swatches after window load. Stop as soon as the shopper interacts.
    function schedule() {
        [0, 250, 900, 2200, 5000].forEach(delay => setTimeout(restore, delay));
    }
    schedule();
    window.addEventListener('load', schedule, {once: true});
})();
