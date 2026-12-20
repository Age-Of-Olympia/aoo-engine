// Per JS function: lines and cyclomatic complexity; per file: lines, jQuery calls, window globals.
//   node code-metrics.cjs <folder>  -> one JSON object per line
const esprima = require('esprima');
const fs = require('fs');
const path = require('path');

const files = [];
(function walk(dir) {
    for (const name of fs.readdirSync(dir)) {
        const full = path.join(dir, name);
        if (fs.statSync(full).isDirectory()) walk(full);
        else if (full.endsWith('.js')) files.push(full);
    }
})(process.argv[2]);

const DECISIONS = new Set(['IfStatement', 'ForStatement', 'ForInStatement', 'ForOfStatement', 'WhileStatement', 'DoWhileStatement', 'CatchClause', 'ConditionalExpression']);
for (const file of files) {
    const code = fs.readFileSync(file, 'utf8');
    // esprima stops at ES2017: same complexity, older syntax
    const source = code.replace(/\?\.\(/g, '(').replace(/\?\.(?=[\w[])/g, '.').replace(/\?\?/g, '||').replace(/catch\s*\{/g, 'catch (_e) {');
    // Object spread (ES2018) becomes a plain property where esprima trips on it
    let ast;
    let text = source;
    for (let tries = 0; !ast && tries < 200; tries++) {
        try {
            ast = esprima.parseModule(text, { loc: true });
        } catch (e) {
            try { ast = esprima.parseScript(text, { loc: true }); break; } catch { /* retry below */ }
            if (!/Unexpected token \.\.\./.test(e.message)) { console.error(file, e.message); break; }
            const lines = text.split('\n');
            const at = lines[e.lineNumber - 1].indexOf('...', e.column - 1 >= 0 ? e.column - 1 : 0);
            lines[e.lineNumber - 1] = lines[e.lineNumber - 1].slice(0, at) + '__s:' + lines[e.lineNumber - 1].slice(at + 3);
            text = lines.join('\n');
        }
    }
    if (!ast) continue;
    const fns = [];
    (function visit(node, owner) {
        if (!node || typeof node.type !== 'string') return;
        let current = owner;
        if (/Function/.test(node.type)) {
            current = { lines: node.loc.end.line - node.loc.start.line + 1, cc: 1 };
            fns.push(current);
        } else if (current && (DECISIONS.has(node.type) || (node.type === 'SwitchCase' && node.test) || (node.type === 'LogicalExpression' && node.operator !== '??'))) {
            current.cc++;
        }
        for (const key of Object.keys(node)) {
            if (key === 'loc') continue;
            const child = node[key];
            if (Array.isArray(child)) child.forEach((c) => visit(c, current));
            else if (child && typeof child.type === 'string') visit(child, current);
        }
    })(ast, null);
    for (const f of fns) console.log(JSON.stringify({ file, lines: f.lines, cc: f.cc }));
    console.log(JSON.stringify({
        file,
        loc: code.split('\n').filter((l) => l.trim() !== '').length,
        jquery: (code.match(/(?<![\w.])\$\(|\bjQuery\(/g) || []).length,
        // window.x = …, and each key of Object.assign(window, { … })
        windowGlobals: (code.match(/window\.\w+\s*=/g) || []).length
            + [...code.matchAll(/Object\.assign\(window,\s*\{([\s\S]*?)\}\)/g)].reduce((n, [, keys]) => n + (keys.match(/^\s*\w+\s*:/gm) || []).length, 0),
    }));
}
