/** The map editor (tiled.php) in a browser; what it paints is answered by an intercept, so the map does not change. */

describe('Éditeur de carte', () => {
  it('asks once, and paints once, for a large zone drawn with the mouse', () => {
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
      cy.get('#svg-view').trigger('mousedown', at(0.2)).trigger('mousemove', at(0.7)).trigger('mouseup', at(0.7));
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
      board.editor.undoNext = { label: 'test', undoable: true };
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

  it('lets the tool go on a click in the empty space of the palette or around the board, not on a setting', () => {
    cy.login(Cypress.env('PLAYER_NAME') || 'Cradek', Cypress.env('PLAYER_PASSWORD') || 'test');
    cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo admin -force' } });
    cy.visit('/tiled.php');
    cy.get('#svg-view image').should('exist');
    cy.get('.tool-sidebar img.map.tile').first().click().should('have.class', 'selected');
    cy.get('#palette-search').click();
    cy.get('.map.selected').should('exist');
    cy.get('.tool-sidebar').click('bottomLeft', { force: true });
    cy.get('.map.selected').should('not.exist');

    // Around the board too, unless the button went down on the board
    cy.get('.tool-sidebar img.map.tile').first().click().should('have.class', 'selected');
    cy.get('#svg-view').trigger('mousedown', 'center', { button: 0, shiftKey: true, force: true });
    cy.get('#map-view-container').trigger('click', 'bottomRight', { force: true });
    cy.get('.map.selected').should('exist');
    cy.get('#map-view-container').click('bottomRight', { force: true });
    cy.get('.map.selected').should('not.exist');
    cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo off' } });
  });

  describe('for an hour of mapping', () => {
    const point = (part, row = 0.5) => cy.get('#svg-view').then(([svg]) => {
      const { left, top, width, height } = svg.getBoundingClientRect();
      return { clientX: left + width * part, clientY: top + height * row, button: 0, force: true };
    });
    const choose = (type, name) => cy.get(`.map[data-type="${type}"][data-name="${name}"]`).click({ force: true });

    beforeEach(() => {
      cy.login(Cypress.env('PLAYER_NAME') || 'Cradek', Cypress.env('PLAYER_PASSWORD') || 'test');
      cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo admin -force' } });
      cy.visit('/tiled.php');
      cy.get('#svg-view image').should('exist');
    });

    afterEach(() => {
      cy.request({ method: 'POST', url: '/api/editor/camera.php', body: {} });
      cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo off' } });
    });

    it('paints every cell a drag crosses, in one change and without a question', () => {
      cy.intercept('POST', '**/api/editor/paint.php', { notes: [], refusals: [] }).as('paint');
      cy.get('.tool-sidebar img.map.tile').first().click();
      point(0.3).then((from) => point(0.6).then((to) => {
        cy.get('#svg-view').trigger('mousedown', from).trigger('mousemove', to).trigger('mouseup', to).trigger('click', to);
      }));
      cy.wait('@paint').its('request.body.cells.length').should('be.within', 5, 9);
      cy.wait(300);
      cy.get('@paint.all').should('have.length', 1);
      cy.get('dialog[open]').should('not.exist');
    });

    it('moves with the arrows without loading the page, and keeps the tool on another level', () => {
      cy.get('.tool-sidebar img.map.tile').first().click().invoke('attr', 'title').then((name) => {
        cy.get('#goto-xy').invoke('val').then((before) => {
          cy.window().then((page) => { page.samePage = true; });
          cy.get('body').type('{rightarrow}');
          cy.get('#goto-xy').should(([field]) => expect(Number(field.value.split(',')[0])).to.equal(Number(before.split(',')[0]) + 5));
          cy.window().should('have.property', 'samePage');
        });
        cy.get('#goto-z-up').click();
        cy.window().should('not.have.property', 'samePage');
        cy.get('#palette-tool').should('contain', name);
        cy.get('#palette-recent button').should('have.length', 1);
      });
    });

    it('keeps each trigger its own setting, and shows an example instead of placing it', () => {
      choose('triggers', 'tp');
      cy.get('#triggers-params').should('have.value', '').and('have.attr', 'placeholder', 'x,y,z,plan');
      cy.get('#triggers-params').type('1,2,0,-', { force: true });
      choose('triggers', 'grow');
      cy.get('#triggers-params').should('have.value', '');
      choose('triggers', 'forbidden');
      cy.get('#triggers-params').should('be.disabled');
      choose('triggers', 'tp');
      cy.get('#triggers-params').should('have.value', '1,2,0,-');
    });

    it('removes only the thing chosen in the cell panel, and closes it before letting the tool go', () => {
      const things = [{ id: 11, type: 'map_tiles', name: 'herbe', params: null }, { id: 12, type: 'map_tiles', name: 'echelle', params: null }];
      cy.intercept('POST', '**/api/editor/cell.php', { things });
      cy.intercept('POST', '**/api/editor/erase.php', { refusals: [] }).as('erase');
      cy.get('.map[data-type="infos"]').click();
      cy.get('#svg-view').click({ force: true });
      cy.contains('.info-row', 'echelle').should('contain', 'Sol').find('button').click();
      cy.wait('@erase').its('request.body').should('include', { type: 'map_tiles', id: 12 });
      cy.get('#tile-info').should('not.be.visible');
      cy.get('#svg-view').click({ force: true });
      cy.get('#tile-info').should('be.visible');
      cy.get('body').type('{esc}');
      cy.get('#tile-info').should('not.be.visible');
      cy.get('.map.selected').should('exist');
    });

    it('says the login is lost when the server no longer knows the player', () => {
      cy.get('.map[data-type="infos"]').first().click();
      cy.clearCookies();
      cy.get('#svg-view').click(200, 200, { force: true });
      cy.contains('Vous êtes déconnecté').should('be.visible');
      cy.request({ url: '/api/board/editor.php', failOnStatusCode: false }).then(({ status, body }) => {
        expect(status).to.equal(401);
        expect(body.error).to.contain('déconnecté');
      });
      // The clean-up below needs the rights
      cy.login(Cypress.env('PLAYER_NAME') || 'Cradek', Cypress.env('PLAYER_PASSWORD') || 'test');
      cy.request({ method: 'POST', url: '/console.php', form: true, body: { cmdLine: 'sudo admin -force' } });
    });

    it('leaves out what a drag passes outside the board', () => {
      cy.intercept('POST', '**/api/editor/paint.php', { notes: [], refusals: [] }).as('paint');
      cy.get('.tool-sidebar img.map.tile').first().click();
      point(0.98, 0.2).then((from) => point(0.98, 0.8).then((to) => {
        cy.get('#svg-view').trigger('mousedown', from);
        cy.get('.tool-sidebar').trigger('mousemove', { clientX: 1200, clientY: 400, force: true });
        cy.get('#svg-view').trigger('mousemove', to).trigger('mouseup', to);
      }));
      cy.wait('@paint').its('request.body.cells').should('have.length', 2);
    });

    it('drops a drag or a zone on Escape, the tool still in hand', () => {
      cy.intercept('POST', '**/api/editor/paint.php', cy.spy().as('paint'));
      cy.get('.tool-sidebar img.map.tile').first().click();
      for (const shiftKey of [false, true]) {
        point(0.3).then((from) => point(0.5).then((to) => {
          cy.get('#svg-view').trigger('mousedown', { ...from, shiftKey }).trigger('mousemove', { ...to, shiftKey });
          cy.get('body').type('{esc}');
          cy.get('#svg-view').trigger('mouseup', to).trigger('click', to);
        }));
      }
      cy.get('.map.selected').should('exist');
      cy.get('dialog[open]').should('not.exist');
      cy.get('@paint').should('not.have.been.called');
    });

    it('asks before the eraser takes what no undo gives back, and leaves Ctrl + Z to the question', () => {
      cy.intercept('POST', '**/api/editor/undo.php', cy.spy().as('undo'));
      cy.intercept('POST', '**/api/editor/paint.php', (request) => request.reply(request.body.confirmed ? { notes: ['Vidée.'], refusals: [] } : { asks: 'La gomme va aussi retirer : 1 bâtiment.' })).as('paint');
      cy.get('.map[data-type="eraser"]').click();
      cy.get('#svg-view').click({ force: true });
      cy.get('dialog[open]').should('contain', '1 bâtiment');
      cy.focused().should('contain', 'Non').trigger('keydown', { key: 'z', ctrlKey: true });
      cy.contains('dialog[open] button', 'Oui').click();
      cy.get('#ajax-data').should('contain', 'Vidée.');
      cy.get('@paint.all').should('have.length', 2);
      cy.get('@undo').should('not.have.been.called');
    });

    it('says which map it shows with each change, and takes back one action however long Ctrl + Z is held', () => {
      let answer;
      cy.intercept('POST', '**/api/editor/paint.php', { notes: [], refusals: [] }).as('paint');
      cy.intercept('POST', '**/api/editor/undo.php', cy.spy((request) => new Promise((done) => {
        answer = () => { request.reply({ notes: [], refusals: [] }); done(); };
      })).as('undo'));
      cy.get('.tool-sidebar img.map.tile').first().click();
      cy.get('#svg-view').click(200, 200, { force: true });
      cy.request('/api/board/editor.php').then(({ body: { sight, editor } }) => {
        cy.wait('@paint').its('request.body.shown').should('deep.equal', { plan: sight.plan, z: sight.z });
        if (!editor.undoNext) {
          return; // nothing to take back on this session
        }
        cy.get('body').trigger('keydown', { key: 'z', ctrlKey: true }).trigger('keydown', { key: 'z', ctrlKey: true, repeat: true }).trigger('keydown', { key: 'z', ctrlKey: true });
        cy.get('@undo').should('have.been.calledOnce').its('firstCall.args.0.body.expected').should('equal', editor.undoNext.label);
        cy.then(() => answer());
      });
    });

    it('refuses a change from a page left behind by another tab', () => {
      cy.request('/api/board/editor.php').then(({ body: { sight } }) => {
        cy.request({ method: 'POST', url: '/api/editor/camera.php', body: { plan: sight.plan, x: sight.x, y: sight.y, z: sight.z - 1 } });
        cy.get('.tool-sidebar img.map.tile').first().click();
        cy.get('#svg-view').click(200, 200, { force: true });
        cy.get('#ajax-data').should('contain', 'La vue de l\'éditeur a changé');
        cy.get('#goto-z').should('have.value', String(sight.z - 1));
      });
    });

    it('takes back an outline\'s corner only with the outline tool in hand', () => {
      cy.get('body').then(([body]) => {
        if (!body.querySelector('.map[data-type="biome_outline"]')) {
          return; // the biomes are off on this plan
        }
        cy.intercept('POST', '**/api/editor/undo.php', { notes: [], refusals: [] });
        cy.get('.map[data-type="biome_outline"]').click({ force: true });
        cy.get('#svg-view').click(200, 200, { force: true }).click(300, 200, { force: true });
        cy.get('#biome-outline-count').should('contain', '2 coins');
        cy.get('body').type('{ctrl}z');
        cy.get('#biome-outline-count').should('contain', '1 coin :');
        cy.get('.tool-sidebar img.map.tile').first().click();
        cy.get('body').type('{ctrl}z');
        cy.get('#biome-outline-count').should('contain', '1 coin :');
      });
    });
  });
});
