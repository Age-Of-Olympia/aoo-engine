/* Throwaway — 1280px: equip via row button (1 Ae), worn state differentiated,
 * Ae-grayed buttons with tooltip, top preview buttons hidden, band strip. */
describe('equipment final checks', () => {
    it('equips from the row, then all states are right', () => {
        cy.viewport(1280, 800);
        cy.login('Cradek', 'test');
        cy.visit('index.php');
        cy.get('#hud', { timeout: 10000 }).should('exist');
        cy.wait(1500);

        cy.get('#show-inventory').click();
        cy.wait(2000);

        /* Bâton non porté, 1 Ae dispo : bouton Équiper actif */
        cy.get('.hud-panel .item-case[data-id="8"]').click();
        cy.get('.hud-panel .inventory-card .action[data-action="use"]')
            .should('contain', 'Équiper (1 Ae)')
            .and('not.be.disabled')
            .click();

        /* L'équipement recharge la page ; le panneau rouvre seul */
        cy.wait(4000);
        cy.get('#hud', { timeout: 10000 }).should('exist');

        /* Porté : le bouton de la fiche dit Déséquiper */
        cy.get('.hud-panel .item-case[data-id="8"]', { timeout: 10000 }).click();
        cy.get('.hud-panel .inventory-card .action[data-action="use"]')
            .should('contain', 'Déséquiper');

        /* Plus d'Ae : les autres Équiper sont grisés */
        cy.get('.hud-panel .item-case[data-id="19"]').click();
        cy.get('.hud-panel .inventory-card .action[data-action="use"]')
            .should('be.disabled');

        cy.screenshot('rows-final', { capture: 'viewport', overwrite: true });

        /* Bandeau de sélection à 1280px : l'équipement porté apparaît
         * (case du joueur lue dans le bandeau haut — il bouge au fil
         * des tests). */
        cy.get('#hud-location').invoke('text').then((txt) => {
            const m = txt.match(/\((-?\d+), (-?\d+),/);
            cy.get('.case[data-coords="' + m[1] + ',' + m[2] + '"]').click({ force: true });
        });
        cy.wait(1500);
        cy.get('#ajax-data .equip-strip').should('be.visible');
        cy.get('#ajax-data .equip-slot').should('have.length.at.least', 1);
        cy.screenshot('band-1280', { capture: 'viewport', overwrite: true });
    });
});
