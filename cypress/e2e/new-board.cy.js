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

  it('shows a skeleton the size of the board until it is there, each module fetched once', () => {
    cy.intercept('GET', '**/api/board/view.php*', (request) => request.on('response', (response) => response.setDelay(1500))).as('board');
    cy.visit('/board.php');
    // In the body, Firefox would show the page before it
    cy.get('head link[href*="hud.min.css"]').should('exist');
    cy.get('#svg-view .board-skeleton').should('exist');
    // On the parchment, not the grey behind missing tiles
    cy.get('#svg-view').should('have.css', 'background-color', 'rgba(0, 0, 0, 0)');
    cy.get('#ajax-data .skeleton-card').should('exist');
    cy.get('#svg-view').then(([svg]) => {
      const { x, width } = svg.getBoundingClientRect();
      cy.wait('@board');
      cy.get('#svg-view image').should('exist');
      cy.get('.board-skeleton, .skeleton-card').should('not.exist');
      cy.get('#svg-view').should('have.css', 'background-color', 'rgb(181, 181, 181)');
      cy.get('#svg-container').should('have.css', 'opacity', '1');
      cy.get('#svg-view').should(([drawn]) => {
        expect(drawn.getBoundingClientRect().width).to.be.closeTo(width, 1);
        expect(drawn.getBoundingClientRect().x).to.be.closeTo(x, 1);
      });
    });
    // Without its version, a module is fetched again, and may be an old one from the cache
    cy.window().then((page) => {
      const modules = page.performance.getEntriesByType('resource').map(({ name }) => name).filter((name) => name.includes('/js/board/'));
      expect(modules.filter((name) => !name.includes('?v='))).to.deep.equal([]);
    });
  });

  it('takes the tutorial along only when it concerns the player', () => {
    cy.visit('/board.php');
    cy.window().then((page) => {
      expect(Boolean(page.initTutorial)).to.equal(page.TUTORIAL_NO_SESSION !== undefined);
      expect(page.document.querySelectorAll('script[src*="build_picker"]').length).to.equal(0);
    });
  });

  it('says so when the board does not load', () => {
    cy.on('uncaught:exception', () => false);
    cy.intercept('GET', '**/api/board/view.php*', { statusCode: 500, body: '' });
    cy.visit('/board.php');
    cy.get('#board-status').should('contain', 'Le plateau ne charge pas');
  });

  it('tells what the server answered to a step', () => {
    cy.intercept('POST', '**/api/board/move.php', {
      status: 'refused', message: 'Test : pas cette fois.', biomeNotices: [], notices: [], deathReport: ''
    }).as('step');
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
    cy.get('body').type('{rightarrow}');
    cy.wait('@step');
    cy.get('#board-status').should('contain', 'Test : pas cette fois.');
  });

  // The board's shift, read on the group a step slides; null when nothing slides
  const slidBy = (svg) => {
    const group = [...svg.children].find((child) => child.tagName === 'g' && child.getAnimations().length);
    return group ? new DOMMatrix(getComputedStyle(group).transform).e : null;
  };
  // The step's answer comes after a second: a slow server. Moved, it brings all that the page shows (Scene::after)
  const answerStep = (status) => {
    const answer = { status, message: '', biomeNotices: [], notices: [], deathReports: [], scene: null };
    const reply = () => cy.intercept('POST', '**/api/board/move.php', { delay: 1000, body: answer }).as('step');
    if (status !== 'moved') {
      return reply();
    }
    return cy.request('/api/board/view.php').then(({ body: board }) => {
      cy.request('/api/board/character.php').then(({ body: character }) => {
        cy.request(`/api/board/observe.php?x=${board.sight.x}&y=${board.sight.y}`).then(({ body: cell }) => {
          answer.scene = { board, character, cell, feedChanged: false };
          reply();
        });
      });
    });
  };
  // The board as if nothing blocked the way, so every step slides
  const openBoard = () => {
    cy.intercept('GET', '**/api/board/view.php*', (request) => request.continue((response) => {
      response.body.blocked = [];
    })).as('board');
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
  };

  it('slides on the step without waiting for the server, and back when refused', () => {
    answerStep('refused');
    openBoard();
    cy.get('body').type('{rightarrow}');
    cy.get('#svg-view', { timeout: 900 }).should(([svg]) => expect(slidBy(svg)).to.equal(-50));
    cy.wait('@step');
    cy.get('#svg-view').should(([svg]) => expect(slidBy(svg)).to.equal(null));
  });

  it('sinks a character into an element by as much as its type says', () => {
    const element = { layer: 'element', name: 'test', image: 'img/elements/eau.png', opacity: 1, glows: false, fluid: false };
    const drawnOn = (elements) => {
      cy.intercept('GET', '**/api/board/view.php*', (request) => request.continue(({ body }) => {
        const { x, y } = body.sight;
        body.placed = [...body.placed.filter(({ layer }) => layer !== 'element'), ...elements.map((more) => ({ ...element, ...more, cells: [[x, y]] }))];
      }));
      cy.visit('/board.php');
      cy.get('#svg-view image[data-id]').should('exist');
    };
    const bottomOpacity = (svg, mask) => svg.querySelector(`${mask.slice(4, -1)}-fade stop:last-child`).getAttribute('stop-opacity');
    const viewerMask = (svg) => {
      const { x, y, width, height } = svg.getBoundingClientRect();
      return svg.ownerDocument.elementsFromPoint(x + width / 2, y + height / 2).find((node) => node.dataset.id).getAttribute('mask');
    };
    drawnOn([{}]);
    cy.get('#svg-view').should(([svg]) => expect(bottomOpacity(svg, viewerMask(svg)), 'untold: its feet are gone').to.equal('0'));
    drawnOn([{ sinks: 0 }, { sinks: 40 }]);
    cy.get('#svg-view').should(([svg]) => expect(bottomOpacity(svg, viewerMask(svg)), 'the deeper of two').to.equal('0.6'));
    drawnOn([{ sinks: 0 }]);
    cy.get('#svg-view').should(([svg]) => expect(viewerMask(svg), 'blood: whole').to.equal(null));
  });

  it('keeps the character, its shadow and its race hint in place while the board slides', () => {
    answerStep('refused');
    // The viewer's race hint shown, whatever its options
    cy.intercept('GET', '**/api/board/view.php*', (request) => request.continue(({ body }) => {
      body.blocked = [];
      body.options = ['raceHint'];
      body.entities.forEach((entity) => { entity.raceColor = '#ff0000'; });
    }));
    cy.visit('/board.php');
    cy.get('#svg-view rect[data-of]').should('exist');
    cy.get('#svg-view').then(([svg]) => {
      const { x, y, width, height } = svg.getBoundingClientRect();
      const middle = svg.ownerDocument.elementsFromPoint(x + width / 2, y + height / 2).find((node) => node.dataset.id);
      const own = () => [...svg.querySelectorAll(`[data-id="${middle.dataset.id}"], [data-of="${middle.dataset.id}"]`)];
      const places = () => own().map((node) => Math.round(node.getBoundingClientRect().x));
      const before = places();
      expect(own().map((node) => node.tagName)).to.deep.equal(['rect', 'image', 'image']);
      cy.get('body').type('{rightarrow}');
      cy.wrap(svg, { timeout: 900 }).should(() => {
        expect(slidBy(svg)).to.equal(-50);
        expect(places()).to.deep.equal(before);
      });
    });
  });

  it('draws the new board in place once the step is taken, from its one answer', () => {
    answerStep('moved');
    openBoard();
    cy.get('#ajax-data .hud-sel').should('exist');
    const asked = [];
    cy.intercept('**/api/board/**', (request) => { asked.push(new URL(request.url).pathname.split('/').pop()); });
    cy.get('body').type('{leftarrow}');
    cy.get('#svg-view', { timeout: 900 }).should(([svg]) => expect(slidBy(svg)).to.equal(50));
    cy.wait('@step');
    cy.get('#svg-view').should(([svg]) => expect(slidBy(svg)).to.equal(null));
    cy.wait(300).then(() => expect(asked).to.deep.equal(['move.php']));
  });

  it('shows an action\'s result in the sheet', () => {
    cy.intercept('POST', '**/api/board/act.php', {
      status: 'ran', message: '', deathReports: [], scene: null,
      report: { outcome: 'success', headline: 'Réussite !', shown: [{ parts: ['Résultat de test'], alert: false, reloadsOnClose: false, lineOfFire: null }], details: [], xp: { actor: 0, target: 0 } }
    }).as('act');
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
    cy.intercept('**/api/board/observe.php*').as('cell');
    cy.get('#svg-view').click('center');
    cy.wait('@cell');
    // The first click says what the button does, the second does it
    cy.get('#hud-actions .card-actions button.action').first().click();
    cy.get('#hud-actions .hud-action--armed').click();
    // An action asking for a text opens a dialog first
    cy.get('body').then(($body) => {
      if ($body.find('dialog.board-dialog[open]').length) {
        cy.get('dialog.board-dialog[open] button').last().click();
      }
    });
    cy.wait('@act');
    cy.get('#hud-action-modal').should('be.visible').and('contain', 'Réussite !').and('contain', 'Résultat de test');
  });

  // The card's actions, replaced by one shot, and what the radar answers for it
  const withShot = () => {
    const shot = { name: 'test', label: 'Test', icon: { glyph: 'ra-sword', color: null, plate: null }, incoming: false, costs: [], usable: true, askText: null, url: null };
    cy.intercept('GET', '**/api/board/observe.php*', (request) => request.continue((response) => {
      if (response.body.card) {
        response.body.card.actions = [shot];
      }
    }));
    cy.intercept('GET', '**/api/map/reach_radar.php*', (request) => {
      const { x, y } = shownSight;
      request.reply({ cells: [{ x, y, outlook: 'certain' }, { x: x + 1, y, outlook: 'possible' }, { x: x + 2, y, outlook: 'impossible' }], label: 'hors de portée' });
    }).as('radar');
  };
  let shownSight = null;

  it('shows how far the dice carry an armed action, until it is given up', () => {
    cy.intercept('GET', '**/api/board/view.php*', (request) => request.continue((response) => { shownSight = response.body.sight; }));
    withShot();
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
    const arm = () => cy.get('#hud-actions [data-action="test"]').click();
    arm();
    cy.wait('@radar').its('request.url').should('match', /action=test&targetId=-?\d+/);
    cy.get('.board-reach rect').should('have.length', 3);
    // The target has its frame, not a dot
    cy.get('.board-reach circle').should('have.length', 2);
    cy.get('#hud-action-hint').should('contain', 'hors de portée · cliquez à nouveau pour confirmer');
    // Elsewhere: given up
    cy.get('#hud-location').click();
    cy.get('.hud-action--armed, .board-reach, #hud-action-hint').should('not.exist');
    arm();
    cy.get('.board-reach').should('exist');
    cy.get('#svg-view').rightclick('topLeft', { force: true });
    cy.get('.hud-action--armed, .board-reach').should('not.exist');
  });

  it('shows no radar once hidden in the display options', () => {
    withShot();
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
    cy.get('.hud-layer[data-option="hideReachRadar"]').then(([layer]) => layer.classList.add('hud-layer--on'));
    cy.get('#hud-actions [data-action="test"]').click();
    cy.get('#hud-action-hint').should('contain', 'cliquez à nouveau pour confirmer');
    cy.get('@radar.all').should('have.length', 0);
  });

  it('keeps the line of fire red behind a wall', () => {
    cy.intercept('GET', '**/api/map/line_of_fire.php*', (request) => {
      const { x, y } = shownSight;
      request.reply({ tiles: [[x + 1, y], [x + 2, y]], from: [x, y], to: [x + 3, y], blocker: [x + 1, y], blockers: [[x + 1, y]], characters: [[x + 2, y]] });
    }).as('fire');
    cy.intercept('GET', '**/api/board/view.php*', (request) => request.continue((response) => { shownSight = response.body.sight; }));
    cy.visit('/board.php');
    cy.get('#svg-view image').should('exist');
    cy.get('#svg-view').rightclick('center');
    cy.wait('@fire');
    cy.get('.board-line-of-fire line').should('have.length', 3).then(($lines) => {
      const colors = [...$lines].map((line) => line.getAttribute('stroke'));
      expect(colors[1]).to.equal(colors[2]);
      expect(colors[0]).not.to.equal(colors[1]);
    });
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
