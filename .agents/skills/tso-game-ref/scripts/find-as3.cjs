#!/usr/bin/env node
// Look up classes and members of the decompiled game client without opening the 21 MB dump.
// Data: docs/references/client_scripts.txt (AS3 Sorcerer output, one block per class).
// Run with --help for usage.
'use strict';
const fs = require('fs');
const path = require('path');

const argv = process.argv.slice(2);
function flag(name) { const i = argv.indexOf(name); if (i === -1) return false; argv.splice(i, 1); return true; }
function opt(name, def) { const i = argv.indexOf(name); if (i === -1) return def; const v = argv[i + 1]; argv.splice(i, 2); return v; }

const ROOT = path.resolve(opt('--root', path.resolve(__dirname, '../../../..')));
const FILE = path.join(ROOT, 'docs/references/client_scripts.txt');
const MAX = Math.max(0, parseInt(opt('--max', '0'), 10) || 0); // 0: the default of each command
const ALL = flag('--all');

const HELP = [
    'Look up the decompiled game client (ActionScript 3).',
    '',
    '  node find-as3.cjs class <Name>              classes whose name matches (exact simple name first, then substring)',
    '  node find-as3.cjs members <Class> [filter]  public members of one class (--all adds protected/private)',
    '  node find-as3.cjs show <Class> [member]     source of one member, or the head of the class (--max N lines, default 80)',
    '  node find-as3.cjs def <member>              classes that declare a function / var / const with this exact name',
    '  node find-as3.cjs grep <regex> [--in Name]  lines matching a JS regex, with their class (--max N, default 40)',
    '',
    '<Class> is a simple name (cLocaManager) or a full name (GUI.Loca.cLocaManager).',
    'In userscripts a class is reached as game.def(\'GUI.Loca::cLocaManager\'): package and class are joined with "::".',
    'Members of a parent class are not listed: follow "extends". The dump is a snapshot, the live game may differ.'
].join('\n');

function die(msg, code) { console.error(msg); process.exit(code === undefined ? 2 : code); }

function load() {
    if (!fs.existsSync(FILE)) die('Missing reference file: ' + FILE + '\nSee docs/agents/references.md.');
    let t = fs.readFileSync(FILE, 'utf8');
    if (t.charCodeAt(0) === 0xFEFF) t = t.slice(1);
    const lines = t.split('\n');
    const classes = [];
    for (let i = 0; i < lines.length - 1; i++) {
        if (lines[i].lastIndexOf('//----------', 0) === 0 && lines[i + 1].lastIndexOf('//', 0) === 0) {
            const fqn = lines[i + 1].slice(2).trim();
            if (!fqn) continue;
            if (classes.length) classes[classes.length - 1].end = i - 1;
            classes.push({ fqn: fqn, name: fqn.slice(fqn.lastIndexOf('.') + 1), start: i + 1, end: lines.length - 1 });
        }
    }
    return { lines: lines, classes: classes };
}

function defName(c) { const i = c.fqn.lastIndexOf('.'); return i === -1 ? c.fqn : c.fqn.slice(0, i) + '::' + c.fqn.slice(i + 1); }
function headOf(db, c) {
    for (let i = c.start; i <= Math.min(c.end, c.start + 400); i++) {
        if (/\b(class|interface)\s+[\w$]+/.test(db.lines[i]) && /^\s*(public|internal|final|dynamic|\s)*(class|interface)\b/.test(db.lines[i])) return db.lines[i].trim();
    }
    return '';
}
function describe(db, c) {
    return c.fqn + '  [lines ' + (c.start + 1) + '-' + (c.end + 1) + "]  game.def('" + defName(c) + "')" + '\n    ' + (headOf(db, c) || '(no class declaration: package-level code)');
}
function findClasses(db, q) {
    const lq = String(q).toLowerCase();
    let hits = db.classes.filter(c => c.fqn.toLowerCase() === lq || defName(c).toLowerCase() === lq);
    if (!hits.length) hits = db.classes.filter(c => c.name.toLowerCase() === lq);
    if (!hits.length) hits = db.classes.filter(c => c.fqn.toLowerCase().indexOf(lq) !== -1);
    return hits;
}
function oneClass(db, q) {
    const hits = findClasses(db, q);
    if (!hits.length) die('No class matches "' + q + '". Try: node find-as3.cjs class <part of the name>', 1);
    if (hits.length > 1) {
        console.log(hits.length + ' classes match "' + q + '", pass the full name:');
        for (const c of hits.slice(0, 40)) console.log('  ' + c.fqn);
        process.exit(1);
    }
    return hits[0];
}
const MEMBER = /^\s*(?:\[[^\]]*\]\s*)?((?:(?:public|protected|private|internal|static|override|final|native)\s+)*)(function|var|const)\s+((?:get|set)\s+)?([\w$]+)\s*(.*)$/;
function members(db, c) {
    const out = [];
    let depth = 0, classDepth = -1;
    for (let i = c.start; i <= c.end; i++) {
        const l = db.lines[i];
        if (classDepth === -1 && /\b(class|interface)\s+[\w$]+/.test(l) && /^\s*(public|internal|final|dynamic|\s)*(class|interface)\b/.test(l)) classDepth = depth + 1;
        if (classDepth !== -1 && depth === classDepth) {
            const m = MEMBER.exec(l);
            if (m) out.push({ line: i + 1, mods: m[1].trim(), kind: m[2], acc: (m[3] || '').trim(), name: m[4], rest: m[5].replace(/\s*\{?\s*$/, ''), index: i });
        }
        for (let k = 0; k < l.length; k++) { const ch = l.charCodeAt(k); if (ch === 123) depth++; else if (ch === 125) depth--; }
    }
    return out;
}
function bodyEnd(db, from, limit) {
    let depth = 0, seen = false;
    for (let i = from; i <= limit; i++) {
        const l = db.lines[i];
        for (let k = 0; k < l.length; k++) { const ch = l.charCodeAt(k); if (ch === 123) { depth++; seen = true; } else if (ch === 125) depth--; }
        if (seen && depth <= 0) return i;
        if (!seen && /;\s*$/.test(l)) return i;
    }
    return limit;
}
function print(db, a, b, max) {
    const end = Math.min(b, a + max - 1);
    for (let i = a; i <= end; i++) console.log(String(i + 1).padStart(6) + ': ' + db.lines[i].replace(/\r$/, ''));
    if (end < b) console.log('   ... ' + (b - end) + ' more line(s), raise --max');
}

const cmd = argv.shift();
if (!cmd || cmd === '--help' || cmd === '-h' || flag('--help')) { console.log(HELP); process.exit(cmd ? 0 : 2); }
const db = load();

if (cmd === 'class') {
    if (!argv[0]) die('Usage: class <Name>');
    const hits = findClasses(db, argv[0]);
    if (!hits.length) { console.log('No class matches "' + argv[0] + '".'); process.exit(1); }
    const lim = MAX || 30;
    for (const c of hits.slice(0, lim)) console.log(describe(db, c));
    if (hits.length > lim) console.log('-- ' + hits.length + ' matches, first ' + lim + ' shown (--max N)');
} else if (cmd === 'members') {
    if (!argv[0]) die('Usage: members <Class> [filter]');
    const c = oneClass(db, argv[0]), f = String(argv[1] || '').toLowerCase();
    console.log(describe(db, c));
    let list = members(db, c).filter(m => ALL || /\bpublic\b/.test(m.mods)).filter(m => !f || m.name.toLowerCase().indexOf(f) !== -1);
    const lim = MAX || 400;
    for (const m of list.slice(0, lim)) {
        console.log(String(m.line).padStart(6) + ': ' + (ALL ? (m.mods + ' ').replace(/^ $/, '') : (/\bstatic\b/.test(m.mods) ? 'static ' : '')) + m.kind + ' ' + (m.acc ? m.acc + ' ' : '') + m.name + m.rest);
    }
    console.log('-- ' + list.length + (ALL ? '' : ' public') + ' member(s)' + (list.length > lim ? ', first ' + lim + ' shown' : '') + (ALL ? '' : ' (--all for protected/private)'));
} else if (cmd === 'show') {
    if (!argv[0]) die('Usage: show <Class> [member]');
    const c = oneClass(db, argv[0]);
    console.log(describe(db, c));
    if (!argv[1]) { print(db, c.start, c.end, MAX || 80); }
    else {
        const list = members(db, c).filter(m => m.name === argv[1]);
        if (!list.length) { console.log('No member "' + argv[1] + '" in ' + c.fqn + ' (inherited? see the class line above). Members: node find-as3.cjs members ' + c.name); process.exit(1); }
        for (const m of list) { print(db, m.index, bodyEnd(db, m.index, c.end), MAX || 80); console.log(''); }
    }
} else if (cmd === 'def') {
    if (!argv[0]) die('Usage: def <member>');
    const lim = MAX || 40; let n = 0;
    for (const c of db.classes) {
        for (const m of members(db, c)) {
            if (m.name !== argv[0]) continue;
            if (++n <= lim) console.log(String(m.line).padStart(6) + ': ' + c.fqn + '  ' + (m.mods ? m.mods + ' ' : '') + m.kind + ' ' + (m.acc ? m.acc + ' ' : '') + m.name + m.rest);
        }
    }
    console.log('-- ' + n + ' declaration(s)' + (n > lim ? ', first ' + lim + ' shown (--max N)' : ''));
    if (!n) process.exit(1);
} else if (cmd === 'grep') {
    const within = opt('--in', '');
    if (!argv[0]) die('Usage: grep <regex> [--in Name]');
    let re;
    try { re = new RegExp(argv[0], flag('--case') ? '' : 'i'); } catch (e) { die('Bad regex: ' + e.message); }
    const lim = MAX || 40; let n = 0;
    const scope = within ? findClasses(db, within) : db.classes;
    if (within && !scope.length) die('No class matches "' + within + '".', 1);
    for (const c of scope) {
        for (let i = c.start; i <= c.end; i++) {
            if (!re.test(db.lines[i])) continue;
            if (++n <= lim) console.log(String(i + 1).padStart(6) + ': [' + c.fqn + '] ' + db.lines[i].trim().slice(0, 200));
        }
    }
    console.log('-- ' + n + ' line(s)' + (n > lim ? ', first ' + lim + ' shown (--max N, or narrow with --in Class)' : ''));
    if (!n) process.exit(1);
} else {
    console.log(HELP); process.exit(2);
}
