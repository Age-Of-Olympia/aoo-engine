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
});
