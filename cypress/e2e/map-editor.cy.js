/** The map editor (tiled.php) in a browser; what it paints is answered by an intercept, so the map does not change. */

describe('Éditeur de carte', () => {
  it('asks once, and paints once, for a zone drawn with the mouse', () => {
    cy.login(Cypress.env('PLAYER_NAME') || 'Cradek', Cypress.env('PLAYER_PASSWORD') || 'test');
    cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo admin -force' } });
    const painted = cy.spy().as('painted');
    cy.intercept('POST', '**/api/editor/paint.php', (request) => {
      painted();
      request.reply({ notes: [], refusals: [] });
    });
    cy.visit('/tiled.php');
    cy.get('#svg-view image').should('exist');
    cy.get('.tool-sidebar img.map.tile').first().click();
    cy.get('#svg-view').then(([svg]) => {
      const { left, top, width, height } = svg.getBoundingClientRect();
      const at = (part) => ({ clientX: left + width * part, clientY: top + height * part, shiftKey: true, button: 0, force: true });
      cy.get('#svg-view').trigger('mousedown', at(0.4)).trigger('mousemove', at(0.5)).trigger('mouseup', at(0.5));
    });
    // The click on « Oui » lets the button go too: no second question
    cy.get('dialog[open] button').first().trigger('mousedown').trigger('mouseup').click();
    cy.wait(500);
    cy.get('dialog[open]').should('not.exist');
    cy.get('@painted').should('have.been.calledOnce');
    cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo off' } });
  });

  it('shows what is placed at once, then the board its answer brings, asking nothing more', () => {
    cy.login(Cypress.env('PLAYER_NAME') || 'Cradek', Cypress.env('PLAYER_PASSWORD') || 'test');
    cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo admin -force' } });
    const read = cy.spy().as('read');
    cy.intercept('GET', '**/api/board/editor.php', () => { read(); });
    cy.request('/api/board/editor.php').then(({ body: board }) => {
      // The board as it is, plus what tells it was drawn: another undo
      board.editor.undoNext = 'test';
      cy.intercept('POST', '**/api/editor/paint.php', { delay: 1500, body: { notes: [], refusals: [], board } }).as('paint');
    });
    cy.visit('/tiled.php');
    cy.get('#svg-view image').should('exist');
    cy.get('.tool-sidebar img.map.tile').first().click();
    cy.get('#svg-view').click(200, 200, { force: true });
    cy.get('#editor-layers image', { timeout: 1000 }).should('have.length', 1);
    cy.wait('@paint');
    cy.get('#tiled-undo').should('have.attr', 'title').and('contain', 'test');
    cy.get('#editor-layers image').should('not.exist');
    cy.get('@read').should('have.been.calledOnce');
    cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo off' } });
  });

  it('lets the tool go on a click in the empty space of the palette, not on a setting', () => {
    cy.login(Cypress.env('PLAYER_NAME') || 'Cradek', Cypress.env('PLAYER_PASSWORD') || 'test');
    cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo admin -force' } });
    cy.visit('/tiled.php');
    cy.get('#svg-view image').should('exist');
    cy.get('.tool-sidebar img.map.tile').first().click().should('have.class', 'selected');
    cy.get('#palette-search').click();
    cy.get('.map.selected').should('exist');
    cy.get('.tool-sidebar').click('bottomLeft', { force: true });
    cy.get('.map.selected').should('not.exist');
    cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo off' } });
  });
});
