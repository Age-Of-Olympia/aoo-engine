(() => {
    const root = document.querySelector('#pantheon');
    const status = root.querySelector('#faith-result');
    const choir = root.querySelector('#choir');
    const feed = choir.querySelector('section');
    const output = choir.querySelector('output');
    const draft = choir.querySelector('textarea');
    const post = (url, data, signal) => fetch(url, {
        method: 'POST', signal, cache: 'no-store',
        body: new URLSearchParams({...data, csrf_token: root.dataset.token, player: root.dataset.player})
    });
    const key = 'pantheon:' + root.dataset.player;
    const previous = JSON.parse(sessionStorage.getItem(key) || 'null');
    sessionStorage.removeItem(key);
    if (previous) {
        requestAnimationFrame(() => scrollTo(0,previous.scroll));
    }
    let busy = false;
    root.querySelectorAll('article').forEach(card => {
        const god = card.dataset.god;
        card.querySelector('.revelations-open').addEventListener('click', () => openRevelations(card));
        card.querySelector('.choir-open')?.addEventListener('click', () => openChoir(card));
        async function act(prayer) {
            if (busy) return;
            busy = true;
            try {
                const response = prayer ?
                    await post('action.php',{action:'prier',godId:god,gesture:Array.from(crypto.getRandomValues(new Uint32Array(4))).join('-')}) :
                    await post('pantheon.php',{favorite:god});
                if (!response.ok || response.redirected) throw Error();
                if (prayer) {
                    await aooPrayerResult(await response.text());
                    sessionStorage.setItem(key,JSON.stringify({scroll:window.scrollY}));
                    location.reload();
                } else {
                    root.querySelectorAll('.star').forEach(star => {
                        const active = star.closest('article') === card;
                        star.textContent = active?'★':'☆';
                        star.setAttribute('aria-pressed',String(active));
                    });
                    status.textContent = 'Favori enregistré.';
                }
            } catch {
                status.textContent = 'Impossible de confirmer cette action. Rechargez la page.';
            } finally { busy = false; }
        }
        card.querySelector('.pray').onclick = () => act(true);
        card.querySelector('.star').onclick = () => act(false);
    });

    const revelations = root.querySelector('#revelations');
    const list = revelations.querySelector('.revelations-list');
    const zoom = root.querySelector('#revelation-zoom');
    const largeImage = zoom.querySelector('img');
    let reading;
    function closeRevelations() {
        reading?.abort();
        reading = null;
        list.replaceChildren();
        zoom.close();
        largeImage.removeAttribute('src');
        largeImage.alt = '';
    }
    revelations.addEventListener('close', closeRevelations);
    window.addEventListener('pagehide', () => {
        revelations.close();
        closeRevelations();
    });

    function renderAnecdote(row) {
        const entry = document.createElement('section');
        if (row.locked) {
            entry.className = 'anecdote-locked';
            const lock = document.createElement('span');
            lock.setAttribute('aria-hidden', 'true');
            lock.textContent = '🔒';
            entry.append(lock, ' La prochaine révélation se fera à partir de ' + row.threshold + ' affinité avec la divinité.');
            return entry;
        }
        const title = document.createElement('h3');
        title.textContent = row.position + ' - ' + row.title;
        entry.append(title);
        if (row.image) {
            const button = document.createElement('button');
            button.className = 'anecdote-image';
            button.type = 'button';
            button.title = 'Agrandir l’illustration';
            button.setAttribute('aria-label', button.title + ' · ' + row.alt);
            const image = new Image();
            image.loading = 'lazy';
            image.alt = row.alt;
            image.src = 'api/player/revelations.php?' + new URLSearchParams({
                image: row.image, player: root.dataset.player
            });
            button.append(image);
            button.addEventListener('click', () => {
                largeImage.src = image.src;
                largeImage.alt = image.alt;
                zoom.showModal();
            });
            entry.append(button);
        }
        const body = document.createElement('p');
        body.textContent = row.body;
        entry.append(body);
        return entry;
    }

    async function openRevelations(card) {
        reading?.abort();
        const controller = reading = new AbortController();
        const name = card.querySelector('header').firstChild.textContent.trim();
        revelations.querySelector('h2').textContent = 'Révélations de ' + name;
        list.textContent = 'Lecture en cours…';
        revelations.showModal();
        revelations.scrollTop = 0;
        try {
            const response = await post('api/player/revelations.php', {god:card.dataset.god}, controller.signal);
            if (!response.ok || response.redirected) throw Error();
            const rows = await response.json();
            if (controller.signal.aborted) return;
            if (rows.length) list.replaceChildren(...rows.map(renderAnecdote));
            else list.textContent = 'Aucune anecdote disponible pour cette divinité.';
        } catch {
            if (!controller.signal.aborted) list.textContent = 'Lecture impossible. Rechargez la page.';
        }
    }

    let channel;
    function leave() {
        channel?.controller.abort();
        clearTimeout(channel?.timer);
        channel = null;
        feed.replaceChildren();
        draft.value = output.textContent = '';
        choir.close();
    }
    choir.oncancel = leave;
    choir.querySelector('#leave-choir').onclick = leave;
    window.addEventListener('pagehide',leave);
    function openChoir(card) {
        channel = {god:card.dataset.god,after:0,controller:new AbortController()};
        const name = card.querySelector('header').firstChild.textContent.trim();
        choir.querySelector('h2').textContent = 'Chœur · ' + name;
        choir.querySelector('#choir-deity').textContent = name;
        choir.showModal();
        exchange();
    }
    async function exchange(data={}) {
        const c = channel;
        if (!c || c.busy) return;
        clearTimeout(c.timer);
        c.busy = true;
        try {
            const response = await post('api/player/choir.php',{god:c.god,after:c.after,...data},c.controller.signal);
            if (c!==channel) return;
            if (response.status===422) {
                output.textContent = (await response.json()).error;
                return;
            }
            if (!response.ok) throw Error();
            const rows = await response.json();
            if (c!==channel) return;
            if (data.body) draft.value = output.textContent = '';
            for (const row of rows) {
                const line = document.createElement('p');
                const voice = document.createElement(row.color?'strong':'span');
                if (row.color) voice.style.color = row.color;
                voice.textContent = row.voice+' · '+row.body;
                line.append(voice);
                feed.append(line);
                setTimeout(()=>line.remove(),Math.min(row.ttl*1000,2147483647));
                c.after = row.seq;
            }
            if (rows.length) feed.scrollTop = feed.scrollHeight;
        } catch {
            if (c===channel) {
                leave();
                status.textContent = 'Le Chœur est fermé ou inaccessible.';
            }
        } finally {
            c.busy = false;
            if (c===channel) c.timer = setTimeout(()=>exchange(),4000);
        }
    }
    choir.querySelector('form').onsubmit = e => {
        e.preventDefault();
        exchange({body:draft.value});
    };
})();
