document.querySelectorAll('.skill-page:not([data-ready])').forEach(function (page) {
    page.dataset.ready = 'true';
    const get = selector => page.querySelector(selector);
    const all = selector => [...page.querySelectorAll(selector)];
    const stars = all('[data-favorite]');
    const key = 'aoo.skills.tab.' + page.dataset.player;
    const base = get('[data-base]');
    const tree = get('[data-tree]');
    const status = get('[data-status]');
    const projects = { current: [], blank: [] };
    let snapshot;
    let pending;

    function show(tab) {
        all('[data-tab]').forEach(button => button.setAttribute('aria-pressed', button.dataset.tab === tab));
        all('[data-panel]').forEach(panel => panel.hidden = panel.dataset.panel !== tab);
        if (tab === 'build' && !snapshot && !pending) simulate();
    }

    function storageError() {
        get('[data-storage]').textContent = 'Ce navigateur bloque la mémorisation.';
    }

    function markFavorite(tab) {
        stars.forEach(star => {
            const favorite = star.dataset.favorite === tab;
            star.textContent = favorite ? '★' : '☆';
            star.setAttribute('aria-pressed', String(favorite));
            star.title = favorite ? 'Onglet ouvert par défaut' : 'Ouvrir cet onglet par défaut';
        });
    }

    let initialTab = 'help';
    try {
        const saved = localStorage.getItem(key);
        if (stars.some(star => star.dataset.favorite === saved)) initialTab = saved;
    } catch { storageError(); }
    markFavorite(initialTab);
    stars.forEach(star => star.onclick = () => {
        markFavorite(star.dataset.favorite);
        try { localStorage.setItem(key, star.dataset.favorite); } catch { storageError(); }
    });
    all('[data-tab]').forEach(button => button.onclick = () => show(button.dataset.tab));

    const roleInputs = all('input[name="profile-role"]');
    const priorities = all('[data-priority]');
    const profiles = all('[data-match]').map(card => ({
        card,
        roles: card.dataset.roles.split(' '),
        stats: card.dataset.match.split(' '),
    }));

    function advise() {
        const checked = group => priorities.filter(field => field.checked && field.dataset.priority === group)
            .map(field => field.value);
        const primary = checked('primary');
        const secondary = checked('secondary');
        const role = roleInputs.find(field => field.checked)?.value ?? 'Tous';
        const filtering = role !== 'Tous' || primary.length + secondary.length > 0;
        const ranked = profiles.map(({card, roles, stats}) => ({
            card,
            matches: (role === 'Tous' || roles.includes(role)) && primary.every(stat => stats.includes(stat)),
            points: secondary.filter(stat => stats.includes(stat)).length,
        })).sort((a, b) => b.points - a.points);

        let count = 0;
        for (const {card, matches, points} of ranked) {
            card.hidden = !matches;
            if (!matches) continue;
            count++;
            card.classList.toggle('sk-preferred', points > 0);
            const invested = card.querySelector('[data-invested]');
            if (invested) invested.hidden = filtering;
            const score = card.querySelector('[data-score]');
            score.hidden = !points;
            score.textContent = 'Critères secondaires · ' + points + '/' + secondary.length;
            card.parentElement.append(card);
        }
        get('[data-profile-count]').textContent = count
            ? count + (count === 1 ? ' profil' : ' profils')
            : 'Aucun profil ne correspond à ces critères.';
    }
    roleInputs.forEach(field => field.onchange = advise);
    priorities.forEach(field => field.onchange = () => {
        // Une caractéristique passe d'une ligne à l'autre en un clic.
        if (field.checked) {
            priorities.forEach(other => {
                if (other !== field && other.value === field.value) other.checked = false;
            });
        }
        advise();
    });

    function element(tag, text) {
        const node = document.createElement(tag);
        node.textContent = text;
        return node;
    }

    function control(text, action) {
        const button = element('button', text);
        button.type = 'button';
        button.onclick = action;
        return button;
    }

    function render() {
        if (!snapshot) return;
        const { items, choices, slots, count, limit } = snapshot;
        const spells = Object.entries(slots).map(([level, value]) => 'Niv. ' + level + ' · ' + value);
        get('[data-count]').replaceChildren(
            element('strong', 'Compétences ' + count + '/' + limit),
            element('span', 'Emplacements de sorts utilisés'),
            element('small', spells.join('  |  '))
        );
        const selected = get('[data-choices]');
        selected.replaceChildren();
        choices.forEach((name, i) => {
            const skill = items.find(item => item.name === name);
            const button = control((i + 1) + '. ' + skill.label + ' ×', () => simulate(choices.filter(n => n !== name)));
            button.title = 'Retirer ' + skill.label;
            button.setAttribute('aria-label', button.title);
            selected.append(button);
        });
        const grid = get('[data-items]');
        grid.replaceChildren();
        const filtered = items.filter(item => item.tree === tree.value && (!get('[data-open]').checked || !item.reason));
        filtered.sort((a, b) => a.level - b.level || a.label.localeCompare(b.label, 'fr'));
        if (!filtered.length) grid.append(element('p', 'Aucun choix pour ce filtre.'));
        filtered.forEach(item => {
            const card = element('article', '');
            card.dataset.state = item.owned ? 'owned' : item.reason ? 'locked' : 'open';
            card.append(element('small', 'Niveau ' + item.level + ' · ' + item.kind), element('h3', item.label));
            if (item.text) card.append(element('p', item.text));
            if (choices.includes(item.name)) {
                card.append(control('Retirer', () => simulate(choices.filter(name => name !== item.name))));
            } else if (item.reason) {
                card.append(element('strong', item.reason));
            } else {
                card.append(control('Ajouter', () => simulate([...choices, item.name])));
            }
            grid.append(card);
        });
    }

    async function simulate(choices = projects[base.value]) {
        pending?.abort();
        const request = new AbortController();
        pending = request;
        const project = base.value;
        const data = new URLSearchParams({base: project === 'current' ? 'current' : 'blank'});
        if (choices === undefined) {
            data.set('profile', project);
        } else {
            choices.forEach(name => data.append('choices[]', name));
        }
        const panel = get('[data-panel="build"]');
        panel.setAttribute('aria-busy', 'true');
        panel.querySelectorAll('button, select, input').forEach(node => node.disabled = true);
        get('[data-retry]').hidden = true;
        status.textContent = 'Vérification des prérequis…';
        try {
            const response = await fetch('load_upgrades.php?spells&simulate', {method: 'POST', body: data, signal: request.signal});
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (request.signal.aborted) return;
            snapshot = result;
            projects[project] = result.choices;
            render();
            status.textContent = result.removed.length
                ? 'Choix écartés car leurs conditions ne sont plus remplies — ' + result.removed.join(', ')
                : '';
        } catch {
            if (request.signal.aborted) return;
            status.textContent = 'Impossible de vérifier les prérequis. Vérifiez votre connexion.';
            get('[data-retry]').hidden = false;
            get('[data-retry]').onclick = () => simulate(choices);
        } finally {
            if (pending === request) {
                pending = null;
                panel.setAttribute('aria-busy', 'false');
                panel.querySelectorAll('button, select, input').forEach(node => node.disabled = false);
            }
        }
    }

    function loadProject() {
        const firstTree = base.selectedOptions[0].dataset.firstTree;
        if (firstTree) {
            tree.value = firstTree;
            get('[data-open]').checked = false;
        }
        snapshot = null;
        get('[data-items]').replaceChildren();
        get('[data-choices]').replaceChildren();
        get('[data-count]').textContent = '';
        simulate();
    }
    base.onchange = loadProject;
    all('[data-simulate-profile]').forEach(button => button.onclick = () => {
        base.value = button.dataset.simulateProfile;
        loadProject();
        show('build');
        page.scrollIntoView({block: 'start'});
        base.focus({preventScroll: true});
    });
    tree.onchange = render;
    get('[data-open]').onchange = render;
    get('[data-reset]').onclick = () => {
        if (base.selectedOptions[0].dataset.firstTree) delete projects[base.value];
        else projects[base.value] = [];
        loadProject();
    };
    advise();
    show(initialTab);
});
