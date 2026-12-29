/**
 * The new board (board.php) keeps what the player was doing: across a
 * redraw, a reload, another tab, a window that closes. Every change to the
 * game is answered by an intercept.
 */

describe('Nouveau plateau, ce que le joueur faisait', () => {
  const step = (status, more = {}) => ({ status, message: '', biomeNotices: [], notices: [], deathReports: [], scene: null, turn: null, ...more });
  const open = () => {
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
  };
  const redraw = () => cy.document().then((page) => page.dispatchEvent(new page.defaultView.CustomEvent('board:option', { detail: { option: 'hideGrid', on: true } })));
  /** Back on the tab: the page asks what changed, and is told that something did. */
  const poll = () => {
    cy.intercept('GET', '**/api/map/board_stale.php', { stale: true }).as('poll');
    cy.intercept('GET', '**/api/board/view.php*').as('read');
    cy.document().trigger('visibilitychange');
    cy.wait(['@poll', '@read']);
    cy.wait(400);
  };
  /** Where a free cell beside the character lies in the board, as fractions of it. */
  const freeCell = () => cy.request('/api/board/view.php').then(({ body: { sight, blocked } }) => {
    const taken = blocked.map(String);
    const [x, y] = [[1, 0], [-1, 0], [0, 1], [0, -1], [1, 1], [-1, -1], [1, -1], [-1, 1]]
      .map(([dx, dy]) => [sight.x + dx, sight.y + dy]).find((cell) => !taken.includes(String(cell)));
    return { x, y };
  });
  const clickCell = ({ x, y }, options = {}) => cy.get('#svg-view').then(([svg]) => {
    const { a, d, e, f } = svg.getScreenCTM();
    const box = svg.getBoundingClientRect();
    const [left, top] = [x * 50 + 25, -y * 50 + 25];
    cy.wrap(svg).click(left * a + e - box.left, top * d + f - box.top, { force: true, ...options });
  });

  beforeEach(() => {
    cy.login(Cypress.env('PLAYER_NAME') || 'Cradek', Cypress.env('PLAYER_PASSWORD') || 'test');
  });

  it('counts the missives even when the console\'s script is slow to come', () => {
    cy.intercept('GET', '**/js/console.js*', (request) => request.on('response', (response) => response.setDelay(700)));
    open();
    cy.window().its('refreshMailBadges').should('be.a', 'function');
  });

  it('ends the animations of the board it replaces', () => {
    open();
    let loop;
    cy.get('#svg-view').then(([svg]) => {
      const layer = svg.ownerDocument.createElementNS('http://www.w3.org/2000/svg', 'g');
      svg.append(layer);
      loop = layer.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 1000, iterations: Infinity });
      expect(loop.playState).to.equal('running');
    });
    redraw();
    cy.wrap(null).should(() => expect(loop.playState).to.equal('idle'));
  });

  it('keeps the step\'s arrow where the player aimed, the board drawn again', () => {
    open();
    freeCell().then((cell) => {
      clickCell(cell);
      cy.get('#board-step-square').should('have.attr', 'visibility', 'visible');
      redraw();
      cy.wait(400);
      cy.get('#board-step-square').should('have.attr', 'visibility', 'visible').and('have.attr', 'x', String(cell.x * 50));
    });
  });

  it('comes back where the player had scrolled the board', () => {
    open();
    for (let i = 0; i < 4; i++) {
      cy.get('#hud-zoom-in').click();
    }
    // From the centre: the frame may be a scrollbar wider after the reload
    const pan = (frame) => [frame.scrollLeft - (frame.scrollWidth - frame.clientWidth) / 2, frame.scrollTop - (frame.scrollHeight - frame.clientHeight) / 2];
    let before;
    cy.get('#game-map').then(([frame]) => { frame.scrollLeft = 20; frame.scrollTop = 30; });
    cy.wait(400);
    cy.get('#game-map').then(([frame]) => { before = pan(frame); });
    cy.reload();
    cy.get('#svg-view image').should('exist');
    cy.wait(400);
    cy.get('#game-map').should(([frame]) => {
      expect(before[0]).to.be.lessThan(-50);
      expect(pan(frame)[0]).to.be.closeTo(before[0], 2);
      expect(pan(frame)[1]).to.be.closeTo(before[1], 2);
    });
  });

  it('traces no line of fire to a cell the player has left', () => {
    // Drawn, were it not for the cell clicked before it comes
    cy.intercept('GET', '**/api/map/line_of_fire.php*', { delay: 900, body: { tiles: [[0, 0]], from: [0, 0], to: [2, 0], blocker: null, blockers: [], characters: [] } }).as('line');
    open();
    cy.wait(500);
    cy.get('#svg-view').rightclick(120, 120, { force: true });
    cy.get('#svg-view').click(260, 120, { force: true });
    cy.wait('@line');
    cy.wait(300);
    cy.get('.board-line-of-fire').should('not.exist');
    cy.get('#svg-view').rightclick(120, 120, { force: true });
    cy.get('.board-line-of-fire').should('exist');
  });

  it('keeps the open panel\'s parameters when the one before finishes late', () => {
    cy.intercept('GET', '**/api/board/inventory.php', (request) => request.on('response', (response) => { response.body.hasAssets = true; }));
    cy.intercept('GET', '**/load_inventory.php?assets', { delay: 800, body: '<p id="late-assets">Test</p>' }).as('assets');
    cy.intercept('GET', '**/load_bank.php*', '<p>Test : banque</p>');
    open();
    cy.window().then((page) => page.hudOpenPanel('load_inventory.php', 'Inventaire'));
    cy.wait(300);
    cy.window().then((page) => page.hudOpenPanel('load_bank.php?targetId=5', 'Banque'));
    cy.wait('@assets');
    cy.wait(300);
    cy.window().its('hudPanelQuery').should('equal', 'targetId=5');
    cy.get('#late-assets').should('not.exist');
  });

  it('reads the page again when the character is not where it shows them, or the answer is lost', () => {
    open();
    cy.wait(500);
    cy.intercept('GET', '**/api/board/view.php*').as('board');
    cy.intercept('GET', '**/api/board/character.php').as('character');
    cy.intercept('GET', '**/api/board/observe.php*').as('cell');
    cy.intercept('POST', '**/api/board/move.php', step('invalid', { message: 'error distance' }));
    cy.get('body').type('{rightarrow}');
    cy.wait(['@board', '@character', '@cell']);
    cy.get('#board-status').should('contain', 'plus à cet endroit').and('not.contain', 'error');
    cy.intercept('POST', '**/api/board/move.php', { forceNetworkError: true });
    cy.get('body').type('{rightarrow}');
    cy.wait(['@board', '@character', '@cell']);
  });

  it('asks whether to fish when a fish bites', () => {
    open();
    cy.intercept('POST', '**/api/board/move.php', step('moved', { fishBites: true }));
    cy.get('body').type('{rightarrow}');
    cy.get('dialog[open]').should('contain', 'Pêcher').contains('button', 'Non').click();
    cy.location('pathname').should('equal', '/board.php');
  });

  it('closes one thing per Escape', () => {
    const turn = { died: false, next: '28/12/2026 à 18:00', lines: ['Mvt : +4'] };
    cy.intercept('POST', '**/api/board/act.php', { status: 'refused', message: 'Test : trop loin.', report: null, deathReports: [], scene: null, turn });
    cy.intercept('GET', '**/api/board/observe.php*').as('cell');
    open();
    cy.wait('@cell');
    cy.get('#hud-actions .card-actions button.action[data-action]:not(:disabled)').first().click();
    cy.get('#hud-actions .hud-action--armed').click();
    // The new turn over the result
    cy.get('dialog[open]').should('contain', 'Nouveau Tour').should(([dialog]) => {
      expect(dialog.ownerDocument.getElementById(dialog.getAttribute('aria-labelledby')).textContent).to.contain('Nouveau Tour');
    });
    cy.get('dialog[open]').trigger('keydown', { key: 'Escape' });
    cy.get('#hud-action-modal').should('contain', 'trop loin').and('not.have.attr', 'hidden');
    cy.get('dialog[open] button').click();
    cy.get('body').trigger('keydown', { key: 'Escape' });
    cy.get('#hud-action-modal').should('not.be.visible');

    // The filter's suggestions, then the panel; the selection's card stays through it all
    cy.window().then((page) => page.hudOpenPanel('load_inventory.php', 'Inventaire'));
    cy.get('#inventory-filter').type('a');
    cy.get('#inventory-filter').trigger('keydown', { key: 'Escape' });
    cy.get('.hud-panel-content #inventory-filter').should('be.visible');
    cy.get('#inventory-filter').trigger('keydown', { key: 'Escape' });
    cy.get('.hud-panel-content #inventory-filter').should('not.be.visible');
    cy.get('#ui-card').should('not.have.css', 'display', 'none');
  });

  it('posts the message of the day once, Enter pressed twice', () => {
    let posts = 0;
    cy.intercept('POST', '**/account.php?mdj', (request) => {
      posts += 1;
      request.reply({ delay: 500, body: '' });
    });
    open();
    cy.get('#hud-mdj-input').type('Test{enter}{enter}', { force: true });
    cy.wait(900);
    cy.wrap(null).should(() => expect(posts).to.equal(1));
  });

  it('leaves an action waiting for its second click through a refresh', () => {
    cy.intercept('GET', '**/api/board/observe.php*').as('cell');
    open();
    cy.wait('@cell');
    cy.get('#hud-actions .card-actions button.action[data-action]:not(:disabled)').first().click();
    poll();
    cy.get('#hud-actions .hud-action--armed').should('exist');
  });

  it('lets a build choose its cell from the tilted board', function () {
    cy.intercept('GET', '**/api/board/inventory.php', (request) => request.on('response', ({ body }) => {
      const row = body.sections.find((section) => section.rows.length)?.rows[0];
      Object.assign(row, { equipped: false, use: { title: 'Construire', icon: 'ra-tower', usable: true }, build: { action: 'construire', footprint: [[0, 0]], ghost: '' } });
    }));
    open();
    cy.get('body').then(([body]) => {
      if (!body.querySelector('#hud-projection')) {
        this.skip();
      }
    });
    cy.get('#hud-projection').click({ force: true });
    cy.get('.level-projection').should('exist');
    cy.window().then((page) => page.hudOpenPanel('load_inventory.php', 'Inventaire'));
    cy.get('.hud-panel-content [data-action="use"]').first().click({ force: true });
    cy.get('#build-picker-banner').should('exist');
    cy.get('.level-projection').should('not.exist');
    cy.get('#build-picker-cancel').click();
  });
});
