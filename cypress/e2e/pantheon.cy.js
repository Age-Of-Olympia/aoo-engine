describe('Panthéon', () => {
    it('montre le panthéon du personnage et les théologiens après le décompte', () => {
        cy.viewport(390, 844);
        cy.login('Cradek', 'test');
        cy.get('a[href="pantheon.php"]').first().click({force:true});
        cy.get('#pantheon .reserve').should('contain','PF');
        cy.get('#faith-rights').should('not.exist');
        cy.get('#pantheon details').should('contain','Chœur').and('contain','Altar');
        cy.get('#pantheon').then(panel => {
            if (panel.find('article').length) {
                cy.get('.star[aria-pressed=true]').should('have.length',1);
                cy.intercept('POST', '**/api/player/revelations.php').as('revelations');
                cy.get('.revelations-open').should('have.length',panel.find('article').length).first().click();
                cy.wait('@revelations').then(({response}) => {
                    expect(response.statusCode).to.equal(200);
                    const pending = response.body.filter(entry => entry.locked);
                    expect(pending.length).to.be.at.most(1);
                    if (pending.length) {
                        expect(pending[0]).to.have.keys('locked', 'threshold');
                        expect(pending[0]).to.equal(response.body.at(-1));
                        cy.get('.revelations-list > :last-child').should('have.class', 'anecdote-locked')
                            .and('contain', 'à partir de ' + pending[0].threshold + ' affinité');
                    } else {
                        cy.get('#revelations .anecdote-locked').should('not.exist');
                    }
                    response.body.filter(entry => !entry.locked).forEach((entry, index) => {
                        cy.get('#revelations h3').eq(index).should('have.text', entry.position + ' - ' + entry.title);
                    });
                    if (!response.body.length) {
                        cy.contains('#revelations', 'Aucune anecdote disponible pour cette divinité.');
                    }
                });
                cy.get('#revelations').should('be.visible').contains('Fermer').click();
                cy.get('.pantheon-grid').next('details').should('contain','Règles d’affinité');
            } else {
                cy.contains('Temenos');
            }
        });
        cy.contains('Classement de la Foi').click();
        cy.get('[data-faith-reward-countdown]').next('h2')
            .should('have.text','Théologiens les plus érudits');
    });
});
