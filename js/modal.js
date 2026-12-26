  // Show a modal (making its .modal-bg visible)
  function showModal(modalElement) {
    modalElement.style.display = 'flex';
  }

  // Hide a modal
  function hideModal(modalElement) {
    modalElement.style.display = 'none';
  }

  function bindModalButton(modal, reloadOnClose){
    // Hide result modal on "Close"
    const closeBtn = modal.querySelector('.closeButton');
    closeBtn.addEventListener('click', () => {
      hideModal(modal);
      if(reloadOnClose){
        window.location.reload(true);
      }
    });

    $(window).click(function (e) {
      if (e.target.id === modal.id) {
        hideModal(modal);
        if(reloadOnClose){
          window.location.reload(true);
        }
      }
    });

  }

/* ============================================================
 * Boîtes de dialogue mutualisées — remplacent alert / confirm /
 * prompt natifs par des modales du jeu, partout.
 *
 *   aooAlert(message)                        -> Promise<void>
 *   aooConfirm(message)                      -> Promise<boolean>
 *   aooPrompt(message, valeurParDefaut)      -> Promise<string|null>
 *
 * Différence de contrat avec les natifs : PAS bloquantes. alert()
 * est remplacé globalement (aucun code ne lit son retour) ; confirm
 * et prompt exigent la migration des appelants vers .then().
 * ============================================================ */

(function () {

  /* French spacing, when <html> asks for it (module "Ponctuation
   * française"): the space before ! ? : ; never breaks, so
   * the mark never starts a line alone. Text nodes only: an HTML message
   * keeps its tags as they are. */
  function frenchSpacing(node) {
    if (!document.documentElement.hasAttribute('data-french-spacing')) {
      return;
    }
    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    for (let textNode = walker.nextNode(); textNode; textNode = walker.nextNode()) {
      textNode.nodeValue = textNode.nodeValue.replace(/ ([!?:;])/g, '\u00A0$1');
    }
  }

  function buildDialog(message, options) {
    // One message at a time: a dialog replaces the fading biome banner (js/hud.js)
    document.querySelectorAll('.hud-biome-banner').forEach(function (banner) { banner.remove(); });
    const bg = document.createElement('div');
    bg.className = 'modal-bg aoo-dialog-bg';
    bg.style.display = 'flex';

    const box = document.createElement('div');
    box.className = 'modal aoo-dialog';

    const text = document.createElement('div');
    text.className = 'aoo-dialog-text';
    /* textContent : les messages viennent parfois du serveur — pas
     * d'injection HTML, les \n sont rendus par white-space:pre-line.
     * html: true seulement pour un message que le serveur a échappé
     * lui-même (lignes d'un pas, biomes). */
    if (options.html) {
      text.innerHTML = String(message == null ? '' : message);
    } else {
      text.textContent = String(message == null ? '' : message);
    }
    frenchSpacing(text);
    box.appendChild(text);

    let input = null;
    if (options.input) {
      input = document.createElement('input');
      input.type = 'text';
      input.className = 'aoo-dialog-input';
      input.value = options.defaultValue == null ? '' : String(options.defaultValue);
      box.appendChild(input);
    }

    /* Choix parmi une liste : un <select> plutôt qu'un champ libre —
     * quand la réponse EST une des options, la saisir à la main est une
     * source d'erreur, et l'appelant devrait revalider. textContent sur
     * les libellés : ils décrivent parfois des objets nommés par des
     * joueurs. */
    if (options.choices) {
      input = document.createElement('select');
      input.className = 'aoo-dialog-input';
      options.choices.forEach(function (choice) {
        const opt = document.createElement('option');
        opt.value = String(choice.value);
        opt.textContent = String(choice.label);
        if (options.defaultValue != null && String(choice.value) === String(options.defaultValue)) {
          opt.selected = true;
        }
        input.appendChild(opt);
      });
      box.appendChild(input);
    }

    const buttons = document.createElement('div');
    buttons.className = 'aoo-dialog-buttons';

    /* Choice buttons: one per answer, each its own value; no OK */
    const choiceBtns = [];
    (options.buttons || []).forEach(function (choice) {
      const btn = document.createElement('button');
      btn.textContent = String(choice.label);
      btn.className = 'aoo-dialog-choice' + (choice.className ? ' ' + choice.className : '');
      buttons.appendChild(btn);
      choiceBtns.push([btn, choice.value]);
    });

    let okBtn = null;
    if (!choiceBtns.length) {
      okBtn = document.createElement('button');
      okBtn.textContent = options.okLabel || 'OK';
      okBtn.className = 'aoo-dialog-ok';
      buttons.appendChild(okBtn);
    }

    let cancelBtn = null;
    if (options.cancel) {
      cancelBtn = document.createElement('button');
      cancelBtn.textContent = 'Annuler';
      cancelBtn.className = 'aoo-dialog-cancel';
      buttons.appendChild(cancelBtn);
    }

    box.appendChild(buttons);
    bg.appendChild(box);
    document.body.appendChild(bg);

    return new Promise(function (resolve) {
      let done = false;

      function close(value) {
        if (done) { return; }
        done = true;
        document.removeEventListener('keydown', onKey, true);
        bg.remove();
        resolve(value);
      }

      function okValue() {
        return input ? input.value : true;
      }

      function onKey(e) {
        if (e.key === 'Escape') {
          e.preventDefault();
          e.stopPropagation();
          close(options.cancelValue);
        } else if (okBtn && e.key === 'Enter' && (input === null || e.target === input)) {
          e.preventDefault();
          e.stopPropagation();
          close(okValue());
        }
      }

      if (okBtn) {
        okBtn.addEventListener('click', function () { close(okValue()); });
      }
      choiceBtns.forEach(function (pair) {
        pair[0].addEventListener('click', function () { close(pair[1]); });
      });
      if (cancelBtn) {
        cancelBtn.addEventListener('click', function () { close(options.cancelValue); });
      }
      /* Clic sur le fond = annulation (comme Échap) */
      bg.addEventListener('click', function (e) {
        if (e.target === bg) { close(options.cancelValue); }
      });
      document.addEventListener('keydown', onKey, true);

      (input || okBtn || choiceBtns[0][0]).focus();
      // A choice list is a <select>: only a text field has select()
      if (input && input.select) { input.select(); }
    });
  }

  window.aooAlert = function (message, options) {
    return buildDialog(message, { cancel: false, cancelValue: undefined, html: !!(options && options.html) });
  };

  window.aooPrayerResult = function (html) {
    const page = new DOMParser().parseFromString(html,'text/html');
    // Rebuild the verdict and the text without injecting scripts from action.php.
    const result = document.createElement('div');
    const verdict = page.querySelector('.tx-success,.tx-fail,.tx-blocked');
    if (verdict) {
        const heading = document.createElement('div');
        heading.className = verdict.className;
        heading.textContent = verdict.textContent;
        result.append(heading);
        verdict.remove();
    }
    if (!Array.from(page.querySelectorAll('style')).some(style => style.textContent.includes('.action-details{display: block;}'))) {
        page.querySelectorAll('.action-details').forEach(node => node.remove());
    }
    page.querySelectorAll('script,style').forEach(node => node.remove());
    page.querySelectorAll('br,div,p').forEach(node => node.append('\n'));
    result.append(page.body.textContent.trim().replace(/\n\s*\n/g, '\n'));
    return aooAlert(result.innerHTML, {html: true});
  };

  window.aooConfirm = function (message) {
    return buildDialog(message, { cancel: true, cancelValue: false });
  };

  /**
   * Choix dans une liste. choices : [{value, label}].
   * Résout la valeur choisie, ou null si annulé.
   */
  window.aooChoose = function (message, choices, defaultValue) {
    return buildDialog(message, {
      cancel: true,
      cancelValue: null,
      choices: choices,
      defaultValue: defaultValue
    });
  };

  /**
   * Choice between buttons. buttons : [{value, label, className}].
   * Resolves the chosen value, or null when closed without choosing.
   */
  window.aooButtons = function (message, buttons) {
    return buildDialog(message, { cancel: false, cancelValue: null, buttons: buttons });
  };

  window.aooPrompt = function (message, defaultValue) {
    return buildDialog(message, {
      cancel: true,
      cancelValue: null,
      input: true,
      defaultValue: defaultValue
    });
  };

  /* alert() natif remplacé partout : son retour n'est jamais lu, la
   * version modale est donc compatible — à la non-blocance près, les
   * enchaînements « alert puis reload » sont migrés vers
   * aooAlert().then(...). Repli natif si le DOM n'est pas prêt. */
  const nativeAlert = window.alert ? window.alert.bind(window) : function () {};
  window.alert = function (message) {
    if (!document.body) {
      nativeAlert(message);
      return;
    }
    window.aooAlert(message);
  };

})();

  