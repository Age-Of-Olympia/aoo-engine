/* Shared icon picker. Pages provide the classes through window.WB_ICONS. */
(() => {
    const icons = window.WB_ICONS || [];
    const pageSize = 72;
    const matchesByPopover = new WeakMap();

    function appendIcons(pop) {
        const grid = pop.querySelector('.wb-icon-grid');
        const matches = matchesByPopover.get(pop);
        const first = grid.childElementCount;
        const fragment = document.createDocumentFragment();

        for (const name of matches.slice(first, first + pageSize)) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'wb-icon-opt';
            button.dataset.icon = name;
            button.title = name;
            button.setAttribute('aria-label', name);

            const icon = document.createElement('i');
            icon.className = 'ra ' + name;
            icon.setAttribute('aria-hidden', 'true');
            button.append(icon);
            fragment.append(button);
        }

        grid.append(fragment);
        pop.querySelector('.wb-icon-more').hidden = grid.childElementCount >= matches.length;
    }

    function filterIcons(pop) {
        const source = pop.querySelector('.wb-icon-source').value;
        const query = pop.querySelector('input.wb-icon-search').value.toLowerCase().trim().replace(/\s+/g, '-');
        const matches = icons.filter(name => name.startsWith(source) && name.includes(query));

        matchesByPopover.set(pop, matches);
        const grid = pop.querySelector('.wb-icon-grid');
        grid.replaceChildren();
        grid.scrollTop = 0;
        pop.querySelector('.wb-icon-empty').hidden = matches.length > 0;
        appendIcons(pop);
    }

    function close(field) {
        field.classList.remove('is-open');
        field.querySelector('.wb-icon-pop').hidden = true;
        field.querySelector('.wb-icon-trigger').setAttribute('aria-expanded', 'false');
    }

    function closeAll(except) {
        for (const field of document.querySelectorAll('.wb-icon-field.is-open')) {
            if (field !== except) {
                close(field);
            }
        }
    }

    document.addEventListener('click', event => {
        const field = event.target.closest('[data-icon-picker]');
        closeAll(field);
        if (!field) {
            return;
        }

        const pop = field.querySelector('.wb-icon-pop');
        const trigger = field.querySelector('.wb-icon-trigger');
        if (event.target.closest('.wb-icon-trigger')) {
            if (pop.hidden) {
                pop.hidden = false;
                field.classList.add('is-open');
                trigger.setAttribute('aria-expanded', 'true');
                if (!matchesByPopover.has(pop)) {
                    filterIcons(pop);
                }
                pop.querySelector('input.wb-icon-search').focus();
            } else {
                close(field);
            }
            return;
        }

        const option = event.target.closest('.wb-icon-opt');
        if (option) {
            const name = option.dataset.icon;
            field.querySelector('.wb-icon-input').value = name;
            field.querySelector('.wb-icon-preview i').className = 'ra ' + name;
            field.querySelector('.wb-icon-label').textContent = name;
            const swatches = field.querySelector('.wb-icon-colors');
            if (swatches) {
                const pixelArt = name.startsWith('shi-') || name.startsWith('rvn-');
                swatches.hidden = pixelArt;
                field.querySelector('.wb-icon-original-colors').hidden = !pixelArt;
            }
            close(field);
            trigger.focus();
            return;
        }

        if (event.target.closest('.wb-icon-more')) {
            const grid = pop.querySelector('.wb-icon-grid');
            const first = grid.childElementCount;
            appendIcons(pop);
            grid.children[first]?.focus();
            return;
        }

        const swatch = event.target.closest('.wb-color-swatch');
        if (swatch) {
            field.querySelector('.wb-icon-preview i').style.color = swatch.querySelector('input').dataset.hex || '';
        }
    });

    document.addEventListener('input', event => {
        if (event.target.matches('input.wb-icon-search')) {
            filterIcons(event.target.closest('.wb-icon-pop'));
        }
    });

    document.addEventListener('change', event => {
        if (event.target.matches('.wb-icon-source')) {
            filterIcons(event.target.closest('.wb-icon-pop'));
        }
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            const field = event.target.closest('.wb-icon-field.is-open');
            closeAll();
            field?.querySelector('.wb-icon-trigger').focus();
        }
    });
})();
