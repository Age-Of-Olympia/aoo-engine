/*
 * What the server tells the player, drawn from data as the game's page
 * writes it in HTML: a rule message (RuleMessageView), deaths
 * (DeathReportView), an action's result (ActionResultsView). No HTML comes
 * from the server.
 */

import { element } from './dom.js';

// How the game's page marks an action's outcome (ActionResultsView)
const OUTCOME_CLASSES = { success: 'tx-success', fail: 'tx-fail', blocked: 'action-blocked tx-blocked' };

function biome(className, title, icon, text) {
    const mark = element('strong', className);
    mark.title = title;
    mark.append(element('span', `ra ${icon}`), ` ${text}`);
    return mark;
}

const STYLES = {
    Bold: (text) => element('b', '', text),
    Italic: (text) => element('i', '', text),
    // Coloured by css/modal.css
    BiomeEntered: (text) => biome('biome-in', 'Entrée', 'ra-footprint', text),
    BiomeLeft: (text) => biome('biome-out', 'Sortie', 'ra-trail', text),
};

/* A value of a message: its style, underlined or with a detail on hover
 * in a span around it, then its icon */
function part(piece) {
    if (typeof piece === 'string') {
        return [piece];
    }
    let node = STYLES[piece.style]?.(piece.text) ?? document.createTextNode(piece.text);
    if (piece.style === 'Underlined' || piece.tooltip) {
        const span = element('span');
        if (piece.style === 'Underlined') {
            span.style.textDecoration = 'underline';
        }
        if (piece.tooltip) {
            span.setAttribute('flow', 'up');
            span.setAttribute('tooltip', piece.tooltip);
        }
        span.append(node);
        node = span;
    }
    return piece.icon ? [node, ' ', element('span', `ra ${piece.icon}`)] : [node];
}

/** A rule message (RuleMessage): its sentence and values, red when it alerts. */
export function ruleMessage(message) {
    const line = element('span');
    line.append(...message.parts.flatMap(part));
    if (message.alert) {
        line.style.color = 'red';
    }
    // The result changed more than the panels show (js/board/sheet.js reads it)
    if (message.reloadsOnClose) {
        line.append(element('span', 'hud-reload-on-close'));
    }
    return line;
}

const lines = (messages) => messages.flatMap((message) => [ruleMessage(message), element('br')]);

/** Who died (DeathReport): the headline in red, for a kill the experience shared. */
export function deathReports(reports) {
    return reports.flatMap((report) => {
        const headline = element('b', '', report.headline);
        headline.style.color = 'red';
        if (report.outcome !== 'killed') {
            return [headline];
        }
        const shared = element('div', 'action-details', `Partage de ${report.xpShared}Xp${report.xpShared === 0 && report.victimInactive ? ' (joueur inactif)' : ''}:`);
        shared.append(element('br'), ...report.xpGains.flatMap((gain) => [`${gain.name} +${gain.xp}Xp${gain.bonus ? ' bonus' : ''}`, element('br')]));
        return [headline, shared, ...(report.loot ? [element('div', 'action-details', report.loot)] : [])];
    });
}

/** The character died of what they did: closing the result opens the death screen (js/board/sheet.js). */
export function ownDeath() {
    const line = element('p', 'hud-reload-on-close');
    line.append(element('b', '', 'Vous êtes mort.'));
    return line;
}

/**
 * An action's result (ActionResultsView::data): its headline, what it did,
 * the rolls and costs folded in .action-details, the experience gained.
 */
export function actionReport(report) {
    const nodes = [element('div', OUTCOME_CLASSES[report.outcome], report.headline), ...lines(report.shown)];
    const details = element('div', 'action-details');
    details.append(...lines(report.details));
    nodes.push(details);
    if (report.xp.actor > 0) {
        nodes.push(element('div', '', `Vous gagnez ${report.xp.actor} XP`));
    }
    if (report.xp.target > 0) {
        nodes.push(element('div', '', `Votre cible gagne ${report.xp.target} XP`));
    }
    return nodes;
}

/** Whether a result rolled dice: one of its lines is a roll (App\ReadModel\RollMessage). */
export const rollsDice = (report) => [...report.shown, ...report.details].some((message) => /^Jet /.test(message.parts[0] ?? ''));

/** The line of fire an action's result carries (a shot), or null. */
export const traceOf = (report) => [...report.shown, ...report.details].find((message) => message.lineOfFire)?.lineOfFire ?? null;
