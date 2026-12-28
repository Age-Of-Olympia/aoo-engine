/**
 * The new board (board.php) when things do not go one after the other: a
 * key pressed at the wrong time, an answer that comes late or never. Every
 * change to the game is answered by an intercept.
 */

describe('Nouveau plateau, quand tout ne va pas droit', () => {
  const ACCOUNT = { name: Cypress.env('PLAYER_NAME') || 'Cradek', password: Cypress.env('PLAYER_PASSWORD') || 'test' };
  const step = (status, more = {}) => ({ status, message: '', biomeNotices: [], notices: [], deathReports: [], ...more });
  const drawn = () => cy.get('#svg-view image').should('exist');
  const boardSlides = (svg) => [...svg.children].some((child) => child.tagName === 'g' && child.getAnimations().length > 0);

  beforeEach(() => {
    cy.login(ACCOUNT.name, ACCOUNT.password);
  });

  it('leaves the arrows to the field one writes in', () => {
    cy.intercept('POST', '**/api/board/move.php', cy.spy().as('step'));
    cy.visit('/board.php');
    drawn();
    cy.get('#hud-mdj-input').type('Bonjour{leftarrow}{leftarrow}', { force: true });
    cy.get('body').trigger('keydown', { key: 'ArrowLeft', altKey: true });
    cy.wait(400);
    cy.get('@step').should('not.have.been.called');
  });

  it('still steps after an arrow pressed while the page loads', () => {
    cy.intercept('GET', '**/api/board/view.php*', (request) => request.on('response', (response) => response.setDelay(1200)));
    cy.intercept('POST', '**/api/board/move.php', step('refused', { message: 'Test : pas cette fois.' })).as('step');
    cy.visit('/board.php');
    cy.get('.board-skeleton').should('exist');
    cy.get('body').type('{rightarrow}');
    drawn();
    cy.get('body').type('{rightarrow}');
    cy.wait('@step');
    cy.get('#board-status').should('contain', 'pas cette fois');
  });

  it('gives back the choice made, a word as well as a number', () => {
    cy.visit('/board.php');
    drawn();
    const choices = [{ value: 'self', label: 'À moi' }, { value: 'faction', label: 'À ma faction' }];
    cy.window().then((page) => page.eval("import('/js/board/dialog.js')")).then((dialog) => {
      const asked = dialog.ask({ text: 'À qui sera ce coffre ?', choices });
      cy.contains('dialog[open] button', 'À ma faction').click();
      cy.wrap(asked).should('equal', 'faction');
    });
  });

  it('shows the last cell clicked, even when the one before answers later', () => {
    cy.visit('/board.php');
    drawn();
    cy.get('#ajax-data .hud-sel').should('exist');
    let first = true;
    cy.intercept('GET', '**/api/board/observe.php*', (request) => {
      if (first) {
        first = false;
        request.alias = 'late';
        request.on('response', (response) => response.setDelay(1000));
      }
    });
    cy.get('#svg-view').then(([svg]) => {
      const { width, height } = svg.getBoundingClientRect();
      cy.get('#svg-view').click(width * 0.7, height / 2);
      cy.get('#svg-view').click(width * 0.3, height / 2);
    });
    cy.wait('@late').then(({ request }) => {
      const { searchParams } = new URL(request.url);
      cy.wait(300);
      cy.get('#ajax-data').should('not.contain', `x${searchParams.get('x')},y${searchParams.get('y')}`);
    });
  });

  it('never puts the character back with a board read before the step', () => {
    let reads = 0;
    cy.request('/api/board/view.php').then(({ body: board }) => {
      cy.request('/api/board/character.php').then(({ body: character }) => {
        const at = board.sight.x;
        Object.assign(board.sight, { x: at + 1, minX: board.sight.minX + 1, maxX: board.sight.maxX + 1 });
        cy.intercept('GET', '**/api/map/board_stale.php*', { stale: true, live: '' });
        cy.intercept('GET', '**/api/board/view.php*', (request) => {
          reads += 1;
          const late = reads > 1;
          request.on('response', (response) => {
            response.body.blocked = [];
            response.setDelay(late ? 1500 : 0);
          });
        });
        cy.intercept('POST', '**/api/board/move.php', step('moved', { scene: { board, character, cell: null, feedChanged: false } })).as('step');
        cy.visit('/board.php');
        drawn();
        // The page comes back to the front: it asks what changed, and that answer is slow
        cy.document().trigger('visibilitychange');
        cy.wrap(null).should(() => expect(reads).to.equal(2));
        cy.get('body').type('{rightarrow}');
        cy.wait('@step');
        cy.wait(1800);
        cy.get('#svg-view').should(([svg]) => {
          expect(boardSlides(svg)).to.equal(false);
          const [left, , width] = svg.getAttribute('viewBox').split(' ').map(Number);
          expect(left + width / 2).to.be.closeTo((at + 1) * 50 + 25, 1);
        });
      });
    });
  });

  it('says so when a step or an action gets no answer', () => {
    cy.intercept('POST', '**/api/board/move.php', { statusCode: 500, body: '' });
    cy.intercept('POST', '**/api/board/act.php', { forceNetworkError: true });
    cy.visit('/board.php');
    drawn();
    cy.wait(500);
    cy.intercept('**/api/board/observe.php*').as('cell');
    cy.get('body').type('{rightarrow}');
    cy.get('#board-status').should('contain', 'erreur 500');
    cy.get('#svg-view').should(([svg]) => expect(boardSlides(svg)).to.equal(false));
    // The page is read again, the cell last
    cy.wait('@cell');
    cy.get('#svg-view').click('center');
    cy.wait('@cell');
    cy.intercept('GET', '**/api/board/character.php').as('reread');
    cy.get('#hud-actions .card-actions button.action:not(:disabled)').first().click();
    cy.get('#hud-actions .hud-action--armed').click();
    cy.get('body').then(($body) => {
      if ($body.find('dialog[open]').length) {
        cy.get('dialog[open] button').last().click();
      }
    });
    // It may have gone through: the board and the counters are read again, and nothing invites to do it twice
    cy.get('#hud-action-modal').should('contain', 'peut-être passée');
    cy.get('.hud-action-modal-again').should('not.be.visible');
    cy.wait('@reread');
  });

  it('reads the board again when the step is taken but its answer lacks the rest', () => {
    cy.intercept('POST', '**/api/board/move.php', step('moved', { scene: null })).as('step');
    cy.visit('/board.php');
    drawn();
    cy.intercept('GET', '**/api/board/view.php*').as('board');
    cy.get('body').type('{rightarrow}');
    cy.wait('@step');
    cy.wait('@board');
    cy.get('#svg-view').should(([svg]) => expect(boardSlides(svg)).to.equal(false));
  });

  it('shows the counters, effects and next turn that come with a step, new ones included', () => {
    cy.request('/api/board/view.php').then(({ body: board }) => {
      cy.request('/api/board/character.php').then(({ body: character }) => {
        const pill = (key, value) => ({ key, label: key, value, title: key, tone: null, missingPct: null });
        character.counters = [pill('mvt', '3/9'), { ...pill('malus', '7'), tone: 'warn' }];
        character.effects = [{ icon: 'ra-fire', title: 'Brûlure' }];
        character.nextTurn = { at: '23:59', in: '1 heure' };
        cy.intercept('POST', '**/api/board/move.php', step('moved', { scene: { board, character, cell: null, feedChanged: false } }));
        cy.visit('/board.php');
        drawn();
        cy.get('body').type('{rightarrow}');
        cy.get('#hud-pill-malus.hud-pill--warn').should('contain', '7');
        cy.get('.hud-pills [id^="hud-pill-"]').should('have.length', 2);
        cy.get('#hud-effects .hud-pill--effect').should('have.length', 1).and('have.attr', 'title', 'Brûlure');
        cy.get('#next-turn-timer').should('contain', '23:59');
      });
    });
  });

  it('tilts the board when asked during a step', function () {
    cy.intercept('POST', '**/api/board/move.php', { delay: 1000, body: step('refused') }).as('step');
    cy.visit('/board.php', { onBeforeLoad: (page) => page.localStorage.removeItem('aooLevelProjection') });
    drawn();
    cy.get('body').then(($body) => {
      if (!$body.find('#hud-projection').length) {
        this.skip();
      }
    });
    cy.get('body').type('{rightarrow}');
    cy.get('#hud-projection-quick').click();
    cy.wait('@step');
    cy.get('.level-plane-wrap > #svg-view').should('exist');
    cy.get('dialog[open]').should('not.exist');
    cy.get('#hud-projection-quick').click();
  });

  it('keeps the tilted board whole when a display option changes', function () {
    cy.visit('/board.php');
    drawn();
    cy.get('body').then(($body) => {
      if (!$body.find('#hud-projection').length) {
        this.skip();
      }
    });
    cy.get('#hud-projection-quick').click();
    cy.get('.level-plane-wrap > #svg-view .level-plane-tag').should('exist');
    cy.document().then((page) => page.dispatchEvent(new page.defaultView.CustomEvent('board:option', { detail: { option: 'hideGrid', on: true } })));
    cy.wait(400);
    cy.get('.level-plane-wrap > #svg-view .level-plane-tag').should('have.length', 1);
    cy.get('#hud-projection-quick').click();
  });

  it('answers the keyboard: Escape closes the panel, the arrows choose the animations\' rate', () => {
    cy.visit('/board.php');
    drawn();
    cy.get('#show-inventory').click();
    cy.get('.hud-panel').should('have.class', 'hud-panel--open');
    cy.get('body').type('{esc}');
    cy.get('.hud-panel').should('not.have.class', 'hud-panel--open');
    cy.get('#hud-layers-btn').click();
    cy.get('#hud-layers-pop [data-quality][aria-checked="true"]').then(([rate]) => {
      cy.wrap(rate).focus().trigger('keydown', { key: 'ArrowRight' });
      cy.get('#hud-layers-pop [data-quality][aria-checked="true"]').should(([chosen]) => expect(chosen.dataset.quality).not.to.equal(rate.dataset.quality));
    });
  });

  it('asks for a second click before an action, and says its name first', () => {
    cy.intercept('POST', '**/api/board/act.php', cy.spy().as('act'));
    cy.visit('/board.php');
    drawn();
    cy.intercept('**/api/board/observe.php*').as('cell');
    cy.get('#svg-view').click('center');
    cy.wait('@cell');
    const button = () => cy.get('#hud-actions button.action[data-action]:not(:disabled)').first();
    button().click().should('have.class', 'hud-action--armed').invoke('attr', 'aria-label').then((name) => {
      cy.get('#hud-action-hint').should('contain', name).and('contain', 'cliquez à nouveau');
    });
    cy.get('.hud-action-cancel').click();
    cy.get('.hud-action--armed, #hud-action-hint').should('not.exist');
    button().click();
    cy.get('@act').should('not.have.been.called');
  });

  it('names the biome reached over the board, and opens a window for what the terrain did', () => {
    const said = (text) => ({ parts: [text], alert: false, reloadsOnClose: false });
    cy.visit('/board.php');
    drawn();
    cy.intercept('POST', '**/api/board/move.php', step('moved', { scene: null, biomeNotices: [said('Il fait froid.')] }));
    cy.get('body').type('{rightarrow}');
    cy.get('.hud-biome-banner').should('contain', 'Il fait froid.');
    cy.get('#board-step-pending').should('not.exist');
    cy.wait(500);
    cy.intercept('POST', '**/api/board/move.php', step('moved', { scene: null, notices: [said('La lave brûle.')] }));
    cy.get('body').type('{rightarrow}');
    cy.get('dialog[open]').should('contain', 'La lave brûle.').find('button').click();
    cy.get('dialog').should('not.exist');
  });

  it('opens a window when the step started a new turn, and takes no step until it is closed', () => {
    cy.visit('/board.php');
    drawn();
    const turn = { next: '25/12/2026 à 18:00', lines: ['Xp : +5', 'Mvt : +4'] };
    cy.intercept('POST', '**/api/board/move.php', step('moved', { scene: null, turn })).as('step');
    cy.get('body').type('{rightarrow}');
    cy.get('dialog[open]').should('contain', 'Nouveau Tour').and('contain', 'Mvt : +4').and('contain', '25/12/2026 à 18:00');
    cy.get('body').trigger('keydown', { key: 'ArrowRight' });
    cy.wait(400);
    cy.get('@step.all').should('have.length', 1);
    cy.get('dialog[open] button').click();
    cy.get('dialog').should('not.exist');
  });

  it('opens it too for a step refused, an action and a gesture in a panel, but never on its own', () => {
    const turn = { died: false, next: '26/12/2026 à 18:00', lines: ['Mvt : +4'] };
    const announced = () => {
      cy.get('dialog[open]').should('contain', 'Nouveau Tour').find('button').click();
      cy.get('dialog').should('not.exist');
    };
    cy.intercept('POST', '**/api/board/turn.php', cy.spy().as('asked'));
    cy.intercept('POST', '**/api/board/act.php', { status: 'refused', message: 'Test : trop loin.', report: null, deathReports: [], scene: null, turn });
    cy.visit('/board.php');
    drawn();
    cy.intercept('**/api/board/observe.php*').as('cell');
    cy.get('#svg-view').click('center');
    cy.wait('@cell');
    cy.get('#hud-actions .card-actions button.action:not(:disabled)').first().click();
    cy.get('#hud-actions .hud-action--armed').click();
    announced();
    cy.get('#hud-action-modal').should('contain', 'trop loin');
    cy.get('.hud-action-modal-close').click();

    cy.intercept('POST', '**/api/board/move.php', step('refused', { message: 'Test : pas de mouvement.', scene: null, turn }));
    cy.get('body').type('{rightarrow}');
    announced();

    // What the page does alone, back on the tab
    cy.intercept('GET', '**/api/map/board_stale.php', { stale: true }).as('poll');
    cy.document().trigger('visibilitychange');
    cy.wait('@poll');
    cy.wait(500);
    cy.get('@asked').should('not.have.been.called');

    cy.intercept('POST', '**/api/board/turn.php', { turn });
    cy.window().then((page) => page.hudRefreshAfterAction());
    announced();
  });

  it('reloads the page pulled down on a phone, but not from the board', () => {
    cy.viewport(390, 800);
    cy.visit('/board.php');
    drawn();
    const pull = (selector) => {
      const touch = (y) => ({ touches: [{ clientX: 100, clientY: y }], force: true });
      cy.get(selector).trigger('touchstart', touch(100)).trigger('touchmove', touch(220));
    };
    pull('#game-map');
    cy.get('#hud-ptr').should('not.have.class', 'hud-ptr--visible');
    cy.window().then((page) => { page.sameVisit = true; });
    pull('#hud-topbar');
    cy.get('#hud-ptr').should('have.class', 'hud-ptr--armed');
    cy.get('#hud-topbar').trigger('touchend', { touches: [], force: true });
    cy.window().should('not.have.property', 'sameVisit');
  });

  it('draws moving layers in plain SVG for Safari, which masks no foreignObject', () => {
    cy.visit('/board.php', {
      onBeforeLoad: (page) => Object.defineProperty(page.navigator, 'userAgent', { value: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1' })
    });
    drawn();
    cy.window().then(async (page) => {
      const { movingLayer } = await page.eval('import(new URL("/js/board/motion.js", location.origin))');
      const defs = page.document.createElementNS('http://www.w3.org/2000/svg', 'defs');
      const layer = movingLayer(defs, 'test', { cells: [[0, 0]], motion: { animated: 'moving.webp' }, still: 'still.webp', turn: 90 });
      expect(layer.localName).to.equal('rect');
      expect(layer.getAttribute('mask')).to.equal('url(#test)');
      expect(defs.querySelector('pattern').getAttribute('patternTransform')).to.contain('rotate(90');
    });
    cy.get('#svg-view foreignObject[mask]').should('not.exist');
  });

  it('says a result on the card in a tutorial, where the sheet would cover the next step', () => {
    cy.intercept('POST', '**/api/board/act.php', {
      status: 'ran', message: '', deathReports: [], scene: null,
      report: { outcome: 'success', headline: 'Réussite !', shown: [], details: [], xp: { actor: 0, target: 0 } }
    });
    cy.visit('/board.php');
    drawn();
    cy.intercept('**/api/board/observe.php*').as('cell');
    cy.get('#svg-view').click('center');
    cy.wait('@cell');
    cy.window().then((page) => page.sessionStorage.setItem('tutorial_active', 'true'));
    cy.get('#hud-actions button.action[data-action]:not(:disabled)').first().click();
    cy.get('#hud-actions .hud-action--armed').click();
    cy.get('body').then(($body) => {
      if ($body.find('dialog[open]').length) {
        cy.get('dialog[open] button').first().click();
      }
    });
    cy.wait('@cell');
    cy.get('#ajax-data .card-text').should('contain', 'Réussite !');
    cy.get('#hud-action-modal').should('not.exist');
  });

  it('takes no step with the keys while the tutorial asks for something else', () => {
    cy.intercept('POST', '**/api/board/move.php', cy.spy().as('step'));
    cy.visit('/board.php');
    drawn();
    cy.window().then((page) => {
      const overlay = page.document.createElement('div');
      overlay.id = 'tutorial-overlay';
      overlay.className = 'semi-blocking';
      page.document.body.append(overlay);
      page.tutorialUI = { isActive: true, allowedSelectors: ['.case'], showBlockedInteractionWarning: cy.stub().as('warned') };
    });
    cy.get('body').type('{rightarrow}');
    cy.get('@warned').should('have.been.calledOnce');
    cy.get('@step').should('not.have.been.called');
  });

  it('gives the maps the board\'s graduated border', () => {
    cy.visit('/board.php');
    drawn();
    // Called by load_map.php, whatever map the character stands on
    cy.window().then((page) => {
      expect(page.hudBoardScale()).to.be.greaterThan(0);
      const rulers = page.hudDrawRulers([0, 0, 100, 50], page.hudRulerBand, { 3: 25, 4: 75 }, { 7: 25 });
      expect(rulers.querySelectorAll('.hud-svg-coord-band')).to.have.length(4);
      expect([...rulers.querySelectorAll('.hud-svg-coord')].map((label) => label.textContent).join()).to.equal('3,3,4,4,7,7');
    });
  });
});
