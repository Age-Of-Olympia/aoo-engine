/* The cooking pot (App\View\CookingView). Loaded with the panel: runs again each time it opens. */
(function () {
    const root = document.getElementById('cooking');
    const potBox = root && root.querySelector('.cooking-pot');
    if (!potBox) {
        return;
    }
    const pot = [];
    const cookButton = document.getElementById('cooking-cook');
    const emptyButton = document.getElementById('cooking-empty');

    function draw() {
        potBox.textContent = pot.length === 0 ? 'La marmite est vide.' : '';
        pot.forEach(function (source, index) {
            const slot = document.createElement('button');
            slot.type = 'button';
            slot.title = 'Retirer : ' + source.dataset.label;
            slot.append(source.querySelector('img').cloneNode());
            slot.addEventListener('click', function () {
                pot.splice(index, 1);
                draw();
            });
            potBox.append(slot);
        });
        const full = pot.length >= Number(root.dataset.max);
        root.querySelectorAll('.cooking-ingredient').forEach(function (button) {
            const left = Number(button.dataset.n) - pot.filter((one) => one === button).length;
            button.querySelector('.cooking-left').textContent = left;
            button.disabled = full || left === 0;
        });
        cookButton.disabled = emptyButton.disabled = pot.length === 0;
        smell();
    }

    async function post(more) {
        const ingredients = {};
        pot.forEach(function (one) {
            ingredients[one.dataset.id] = (ingredients[one.dataset.id] || 0) + 1;
        });
        const response = await fetch('api/cooking/cook.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(Object.assign({ targetId: Number(root.dataset.fire), ingredients: ingredients }, more))
        });
        return response.json();
    }

    /* The answer of an older pot must not replace the newest one's */
    let sniffs = 0;
    async function smell() {
        const box = root.querySelector('.cooking-smell');
        const sniff = ++sniffs;
        const answer = pot.length === 0 ? { result: '' } : await post({ smell: true });
        if (sniff === sniffs) {
            box.textContent = answer.result || '';
        }
    }

    function reload() {
        if (window.hudReloadPanels) {
            window.hudReloadPanels();
        } else {
            document.location.reload();
        }
    }

    root.querySelectorAll('.cooking-ingredient').forEach(function (button) {
        button.addEventListener('click', function () {
            pot.push(button);
            draw();
        });
    });
    emptyButton.addEventListener('click', function () {
        pot.length = 0;
        draw();
    });
    cookButton.addEventListener('click', async function () {
        cookButton.disabled = true;
        const answer = await post({});
        const dish = answer.result;
        if (answer.error) {
            await window.aooAlert(answer.error);
        } else {
            await window.aooAlert((dish.perfect ? 'Cuisson parfaite, le plat est encore meilleur que prévu ! ' : '') + 'Vous obtenez : ' + (dish.count > 1 ? dish.count + ' × ' : '') + dish.label + '.' + (dish.note ? '\n' + dish.note : '')
                + (dish.new ? '\nNouvelle page dans votre livre de cuisine.' : '')
                + (dish.dropped ? '\nVotre sac est plein : le plat est posé à vos pieds.' : ''));
        }
        reload();
    });
    draw();
})();
