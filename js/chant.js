(() => {
    let busy = false;

    function showError(message) {
        const dialog = document.createElement('dialog');
        dialog.id = 'chant-preview';
        dialog.setAttribute('aria-labelledby', 'chant-heading');
        dialog.innerHTML = '<h2 id="chant-heading">Chant divin</h2><p></p><button type="button">Fermer</button>';
        dialog.querySelector('p').textContent = message;
        dialog.querySelector('button').onclick = () => dialog.close();
        dialog.onclose = () => dialog.remove();
        document.body.append(dialog);
        dialog.showModal();
    }

    document.addEventListener('click', async event => {
        const button = event.target.closest('button[data-chant]');
        if (!button || busy || button.disabled) return;
        busy = button.disabled = true;
        const pantheon = button.closest('#pantheon');
        const {player, token} = (pantheon || button).dataset;
        const post = async fields => {
            const response = await fetch('api/player/chant.php', {
                method: 'POST',
                body: new URLSearchParams({player, csrf_token: token, ...fields})
            });
            const data = await response.json();
            if (!response.ok) throw Error(data.error);
            return data;
        };
        try {
            // Keep the one-use ticket and revalidation without a confirmation dialog.
            const {ticket} = await post({god: button.dataset.chant, source: pantheon ? 'portrait' : 'favorite'});
            const result = await post({ticket});
            if (pantheon) {
                pantheon.querySelector('.reserve b').textContent = result.pf + ' PF';
            }
            if (!pantheon && window.hudShowActionResult) {
                window.hudLastAction = null;
                window.hudShowActionResult(result.html, true);
            } else {
                await aooAlert(result.html, {html: true});
                if (pantheon) {
                    sessionStorage.setItem('pantheon:' + player, JSON.stringify({scroll: window.scrollY}));
                }
                location.reload();
            }
        } catch (reason) {
            showError(reason.message || 'Impossible de vérifier le chant. Rechargez la page.');
        } finally {
            busy = button.disabled = false;
        }
    });
})();
