/*
 * What the page's modules share beyond the DOM: the settings kept per tab
 * and per character (js/aoo-store.js), and whether a tutorial runs.
 */

/** The character's settings: get, set, remove; null where the browser keeps none. */
export const settings = () => window.aooStore ?? null;

/** A tutorial leads: the panels stay shut, the selection and the polls are its own. */
export const tutorialRuns = () => sessionStorage.getItem('tutorial_active') === 'true';

/** The server sends the tutorial's scripts while one runs or waits (TutorialGate): without them, a mark left by an old one goes. */
export function forgetEndedTutorial() {
    if (!window.initTutorial) {
        sessionStorage.removeItem('tutorial_active');
    }
}
