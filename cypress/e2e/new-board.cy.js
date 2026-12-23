/**
 * The new board's page (board.php, module board_v2), in a browser.
 *
 * PHPUnit reads the board's data, but nothing else runs the page: its
 * modules, the endpoints it calls, the HUD it brings to life. A step and an
 * action are answered by intercepts, so the test changes nothing in the
 * game.
 */

describe('Nouveau plateau', () => {
  /* Devcontainer defaults; CI seeds its own and passes them through
   * CYPRESS_PLAYER_NAME / CYPRESS_PLAYER_PASSWORD. */
  const ACCOUNT = {
    name: Cypress.env('PLAYER_NAME') || 'Cradek',
    password: Cypress.env('PLAYER_PASSWORD') || 'test'
  };

  beforeEach(() => {
    cy.login(ACCOUNT.name, ACCOUNT.password);
  });

  it('serves what the character sees as data', () => {
    cy.request('/api/board/view.php').then(({ status, body }) => {
      expect(status).to.eq(200);
      expect(body.sight).to.include.keys('plan', 'x', 'y', 'z', 'minX', 'maxX', 'minY', 'maxY');
      expect(body.placed).to.be.an('array');
      const here = body.entities.filter((entity) => entity.x === body.sight.x && entity.y === body.sight.y);
      expect(here, 'the character stands in the middle of its sight').to.have.length.of.at.least(1);
    });
  });

  it('draws the board and shows the cell clicked', () => {
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
    // The view is centred on the character: the middle of the board is its own cell
    cy.get('#svg-view').click('center');
    cy.get('#ajax-data .hud-sel').should('exist');
    cy.get('#ui-card').should('exist');
  });

  it('tells what the server answered to a step', () => {
    cy.intercept('POST', '**/api/board/move.php', {
      status: 'refused', message: 'Test : pas cette fois.', biomeNotices: [], notices: [], deathReport: '', paid: false
    }).as('step');
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
    cy.get('body').type('{rightarrow}');
    cy.wait('@step');
    cy.get('#board-status').should('contain', 'Test : pas cette fois.');
  });

  it('shows an action\'s result in the sheet', () => {
    cy.intercept('POST', '**/api/board/act.php', {
      status: 'ran', message: '', deathReports: [], targetPvPct: null, redraw: false,
      report: { outcome: 'success', headline: 'Réussite !', shown: [{ parts: ['Résultat de test'], alert: false, reloadsOnClose: false, lineOfFire: null }], details: [], xp: { actor: 0, target: 0 } }
    }).as('act');
    cy.visit('/board.php');
    cy.get('#svg-view').click('center');
    cy.get('#hud-actions .card-actions button.action').first().click();
    // An action asking for a text opens a dialog first
    cy.get('body').then(($body) => {
      if ($body.find('dialog.board-dialog[open]').length) {
        cy.get('dialog.board-dialog[open] button').last().click();
      }
    });
    cy.wait('@act');
    cy.get('#hud-action-modal').should('be.visible').and('contain', 'Réussite !').and('contain', 'Résultat de test');
  });

  it('traces the line of fire through the walls when an action on the target passes them', () => {
    const card = (passWall) => ({ passWall, name: 'test', label: 'Test', icon: { glyph: 'ra-sword', color: null, plate: null }, incoming: false, costs: [], usable: true, url: null });
    let passWall = false;
    cy.intercept('GET', '**/api/board/observe.php*', (request) => request.continue((response) => {
      if (response.body.card) {
        response.body.card.actions = [card(passWall)];
      }
    }));
    cy.intercept('GET', '**/api/map/line_of_fire.php*').as('fire');
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
    cy.get('#svg-view').rightclick('center');
    cy.wait('@fire').its('request.url').should('contain', 'passWall=0').then(() => { passWall = true; });
    cy.reload();
    cy.get('#svg-view image').should('exist');
    cy.get('#svg-view').rightclick('center');
    cy.wait('@fire').its('request.url').should('contain', 'passWall=1');
  });

  it('shows the spells with their to-hit bonus and duration', () => {
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
    cy.get('#show-spells').click();
    cy.get('.hud-panel-content table.marbre', { timeout: 15000 }).first().should('contain', 'Touche').and('contain', 'Durée');
  });

  it('opens a game screen in the side panel', () => {
    cy.visit('/board.php');
    cy.get('#show-inventory').click();
    cy.get('.hud-panel').should('have.class', 'hud-panel--open');
    cy.get('.hud-panel-content').should('not.contain', 'Chargement').and('not.contain', 'Impossible de charger');
  });
});
