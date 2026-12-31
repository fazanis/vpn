<script>
(() => {
    const root = document.getElementById('reality-targets');
    const form = root.closest('form');
    const status = root.querySelector('#target-status');
    const buttons = root.querySelectorAll('[data-source]');
    const fields = ['type', 'ip', 'port', 'folder', 'token'];
    const listeners = root.querySelectorAll('[data-listener]');
    let version = 0;

    const pageSize = 40;
    const sources = new Map();

    function picker(select, label) {
        const fixed = Array.from(select.options);
        const tools = document.createElement('div');
        tools.className = 'input-group input-group-sm mb-1';
        tools.hidden = true;
        const search = document.createElement('input');
        search.type = 'search';
        search.placeholder = 'Поиск: ' + label;
        search.setAttribute('aria-label', search.placeholder);
        search.className = 'form-control';
        const counter = document.createElement('span');
        counter.className = 'input-group-text';
        const previous = document.createElement('button');
        const next = document.createElement('button');
        for (const [button, title, symbol] of [[previous, 'Предыдущая страница', '‹'], [next, 'Следующая страница', '›']]) {
            button.type = 'button';
            button.className = 'btn btn-outline-secondary';
            button.setAttribute('aria-label', title);
            button.textContent = symbol;
        }
        tools.append(search, previous, counter, next);
        select.before(tools);

        let items = [];
        let filtered = [];
        let page = 0;
        let timer;
        const option = item => {
            const node = new Option(item.text, item.value);
            node.disabled = Boolean(item.disabled);
            return node;
        };

        function render(value = select.value) {
            const start = page * pageSize;
            const visible = filtered.slice(start, start + pageSize);
            const selected = items.find(item => item.value === value);
            if (selected && !visible.includes(selected)) visible.unshift(selected);
            const fragment = document.createDocumentFragment();
            fragment.append(...fixed);
            let group;
            for (const item of visible) {
                if (item.group && group?.label !== item.group) {
                    group = document.createElement('optgroup');
                    group.label = item.group;
                    fragment.append(group);
                }
                (group || fragment).append(option(item));
            }
            select.replaceChildren(fragment);
            select.value = value;
            previous.disabled = !page;
            next.disabled = start + pageSize >= filtered.length;
            counter.textContent = filtered.length ? (page + 1) + ' / ' + Math.ceil(filtered.length / pageSize) : 'Нет совпадений';
        }

        previous.onclick = () => { page--; render(); };
        next.onclick = () => { page++; render(); };
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter') event.preventDefault();
        });
        search.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(() => {
                const query = search.value.trim().toLowerCase();
                filtered = query ? items.filter(item => item.text.toLowerCase().includes(query) || item.names?.some(name => name.toLowerCase().includes(query))) : items;
                page = 0;
                render();
            }, 120);
        });

        return (rows, value = select.value) => {
            clearTimeout(timer);
            search.value = '';
            items = filtered = rows;
            tools.hidden = rows.length <= pageSize;
            page = 0;
            render(value);
        };
    }

    const targets = Array.from(root.querySelectorAll('select[id^="target-"]'), select =>
        picker(select, 'Target, SNI или порт'));
    const inboundPickers = Array.from(listeners, select => {
        const name = root.querySelector('#remark-' + select.dataset.listener);
        const defaultHint = name.placeholder;
        let remarks = new Map();
        const showName = () => { name.placeholder = remarks.get(select.value) || defaultHint; };
        select.addEventListener('change', () => {
            name.value = '';
            showName();
        });
        const initial = select.value;
        const fallback = Array.from(select.options).slice(1).map(node => ({
            value: node.value, text: node.text.trim()
        }));
        const label = select.dataset.listener.toUpperCase();
        const placeholder = new Option('Выберите подключение ' + label, '');
        select.replaceChildren(placeholder);
        const update = picker(select, label + ', название или порт');
        if (fallback.length) update(fallback, initial);
        return rows => {
            const matches = rows.filter(row => row.network === select.dataset.listener);
            const available = matches.filter(row => !row.reason);
            const value = select.value;
            placeholder.textContent = matches.length ? 'Выберите подключение ' + label : 'Нет подключений ' + label;
            const selected = available.find(row => String(row.id) === value) || (available.length === 1 ? available[0] : null);
            update(matches.map(row => ({
                text: [row.remark?.slice(0, 80), 'порт ' + row.port, '№' + row.id, row.target, row.reason].filter(Boolean).join(' · '),
                value: String(row.id), disabled: row.reason
            })), selected ? String(selected.id) : '');
            remarks = new Map(available.map(row => [String(row.id), row.remark]));
            if (value && value !== select.value) name.value = '';
            showName();
            select.hidden = false;
            const keep = root.querySelector('#target-' + select.dataset.listener + ' option[value="keep"]');
            if (keep && matches.length) keep.textContent = 'Оставить без изменений';
        };
    });

    for (const name of fields) {
        form.elements[name].addEventListener('input', () => {
            version++;
            if (sources.size || Array.from(listeners).some(select => !select.hidden)) {
                sources.clear();
                targets.forEach(update => update([]));
                inboundPickers.forEach(update => update([]));
            }
            listeners.forEach(select => select.hidden = true);
            status.textContent = '';
        });
    }

    function showOptions(source, options) {
        const group = source === 'panel' ? 'Из панели' : 'Рекомендации панели';
        sources.set(source, options.map((item, index) => {
            const detail = item.latencyMs != null ? item.latencyMs + ' мс'
                : source === 'recommended' ? 'задержка неизвестна' : [item.network?.toUpperCase(), item.port && 'порт ' + item.port, item.inboundId && '№' + item.inboundId].filter(Boolean).join(' · ');
            const names = item.serverNames.slice(0, 2).join(', ') + (item.serverNames.length > 2 ? '…' : '');
            const best = source === 'recommended' && index === 0 && item.latencyMs != null ? 'Автовыбор' : '';
            return {group, value: item.value, names: item.serverNames, text: [best, item.target, detail, 'SNI ' + names].filter(Boolean).join(' · ')};
        }));
        const items = [...(sources.get('recommended') || []), ...(sources.get('panel') || [])];
        targets.forEach(update => update(items));
    }

    for (const button of buttons) {
        button.addEventListener('click', async () => {
            const data = new FormData();
            for (const name of fields) {
                const field = form.elements[name];
                if (!field.value.trim()) {
                    status.textContent = 'Заполните адрес, порт, путь и токен панели.';
                    field.focus();
                    return;
                }
                data.set(name, field.value.trim());
            }
            const source = button.dataset.source;
            const current = ++version;
            data.set('source', source);
            data.set('_token', form.elements._token.value);
            buttons.forEach(b => b.disabled = true);
            status.textContent = 'Ожидаем ответ панели…';
            try {
                const response = await fetch(root.dataset.url, {
                    method: 'POST', body: data, headers: {Accept: 'application/json'}, redirect: 'error'
                });
                const result = await response.json();
                if (current !== version) return;
                if (!response.ok) {
                    status.textContent = result.errors?.source?.[0] || result.message || 'Проверьте параметры панели.';
                    return;
                }
                showOptions(source, result.options);
                if (source === 'panel') {
                    const rows = result.inbounds;
                    inboundPickers.forEach(update => update(rows));
                    const count = network => rows.filter(row => row.network === network).length;
                    status.textContent = 'Загружено из панели: XHTTP — ' + count('xhttp') + ', TCP — ' + count('tcp')
                        + '. Вариантов Target: ' + result.options.length + '.';
                    return;
                }
                status.textContent = result.options.length
                    ? 'Вариантов в списках ниже: ' + result.options.length + '. Выберите Target для каждого подключения.'
                    : result.message || 'Панель не вернула подходящих вариантов.';
            } catch {
                if (current === version) status.textContent = 'Нет ответа. Проверьте соединение и повторите запрос.';
            } finally {
                buttons.forEach(b => b.disabled = false);
            }
        });
    }
    if (listeners.length && fields.every(name => form.elements[name].value.trim())) {
        root.querySelector('[data-source="panel"]').click();
    }
})();
</script>
