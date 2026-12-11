#!/usr/bin/env node
// Find in-game localization keys (loca.GetText) without opening the 5-8 MB XML files.
// Data: docs/references/xml/loca/localization_oasis.xml (ru_ru) and localization_oasis_en.xml (en_uk).
// Run with --help for usage.
'use strict';
const fs = require('fs');
const path = require('path');

const argv = process.argv.slice(2);
function flag(name) { const i = argv.indexOf(name); if (i === -1) return false; argv.splice(i, 1); return true; }
function opt(name, def) { const i = argv.indexOf(name); if (i === -1) return def; const v = argv[i + 1]; argv.splice(i, 2); return v; }

const ROOT = path.resolve(opt('--root', path.resolve(__dirname, '../../../..')));
const FILES = {
    en: path.join(ROOT, 'docs/references/xml/loca/localization_oasis_en.xml'),
    ru: path.join(ROOT, 'docs/references/xml/loca/localization_oasis.xml')
};
// Enums.LOCA_GROUP of the game client; WLC, NTL and UIS exist only in the XML.
const GROUPS = {
    LAB: 'labels (UI words and phrases)', RES: 'resources, buffs, items', BUI: 'buildings', SPE: 'specialists',
    DES: 'descriptions', MES: 'messages', MEL: 'message labels', GML: 'game message labels', GMS: 'game messages',
    FOR: 'formats (time, units)', QUL: 'quest labels', QSD: 'quest start descriptions', QRD: 'quest reward descriptions',
    SHG: 'shop groups', SHI: 'shop items', SIT: 'shop item tooltips', SD1: 'shop item descriptions 1',
    SD2: 'shop item descriptions 2', SD3: 'shop item descriptions 3', ALT: 'alert titles', ALM: 'alert messages',
    CHA: 'chat messages', ADN: 'adventure names', ADO: 'adventure opener', ADT: 'adventure todo', ADL: 'adventure lost',
    ADW: 'adventure won', GUL: 'guild log records', QTG: 'quest triggers', HIL: 'help item labels',
    HID: 'help item descriptions', PCD: 'pre-combat descriptions', HOT: 'hotkeys', COL: 'collections', TOT: 'tooltips',
    ACL: 'achievement labels', ACD: 'achievement descriptions', TSK: 'tasks', WLC: '(XML only)', NTL: '(XML only)', UIS: '(XML only)'
};
// Short UI-like groups first, long descriptions last.
const ORDER = ['LAB', 'RES', 'BUI', 'SPE', 'ALT', 'TOT', 'MEL', 'FOR', 'HOT', 'SHG', 'SHI', 'COL', 'ACL', 'GML', 'ADN', 'QUL', 'HIL'];

const HELP = [
    'Find in-game localization keys for loca.GetText(group, key).',
    '',
    '  node find-loca.cjs <query> [options]      search texts (ru + en) and key names, substring, case-insensitive',
    '  node find-loca.cjs --get <GROUP> <Key>    print one key in both languages (exit 1 when it does not exist)',
    '  node find-loca.cjs --sections             list groups with their sizes',
    '',
    'Options:',
    '  --section LAB[,RES]   search only these groups',
    '  --text                match only texts          --id      match only key names',
    '  --exact               whole text / key equals the query',
    '  --limit N             rows to print (default 25)',
    '  --json                machine-readable output',
    '  --root <dir>          repository root (default: four levels above this script)',
    '',
    'Keys are case-insensitive in the game. "{0}" in a text is filled from the third GetText argument (an Array).',
    'The XML is a snapshot: guard every key in code (loca.hasText / fallback), the live game may differ.'
].join('\n');

function decode(s) {
    return s.replace(/&(#x[0-9a-fA-F]+|#\d+|amp|lt|gt|quot|apos);/g, function (m, e) {
        if (e === 'amp') return '&'; if (e === 'lt') return '<'; if (e === 'gt') return '>';
        if (e === 'quot') return '"'; if (e === 'apos') return "'";
        const code = e.charAt(1) === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10);
        return isFinite(code) ? String.fromCodePoint(code) : m;
    });
}

function load(file) {
    if (!fs.existsSync(file)) {
        console.error('Missing reference file: ' + file + '\nSee docs/agents/references.md.');
        process.exit(2);
    }
    const xml = fs.readFileSync(file, 'utf8');
    const out = new Map();
    const secRe = /<s\s+name="([^"]+)"\s*>([\s\S]*?)<\/s>/g;
    let s;
    while ((s = secRe.exec(xml))) {
        const map = out.get(s[1]) || new Map();
        const tRe = /<t\s+id="([^"]*)"\s+text="([^"]*)"\s*\/>/g;
        let t;
        while ((t = tRe.exec(s[2]))) map.set(t[1].toLowerCase(), { id: t[1], text: decode(t[2]) });
        out.set(s[1], map);
    }
    return out;
}

function build() {
    const en = load(FILES.en), ru = load(FILES.ru), rows = [];
    const groups = new Set([...en.keys(), ...ru.keys()]);
    for (const g of groups) {
        const a = en.get(g) || new Map(), b = ru.get(g) || new Map();
        const ids = new Set([...a.keys(), ...b.keys()]);
        for (const k of ids) {
            const e = a.get(k), r = b.get(k);
            rows.push({ group: g, id: (e || r).id, en: e ? e.text : '', ru: r ? r.text : '' });
        }
    }
    return { rows, groups: [...groups] };
}

function cut(s, n) { s = String(s).replace(/\s+/g, ' '); return s.length > n ? s.slice(0, n - 1) + '…' : s; }
function call(r) { return "loca.GetText('" + r.group + "', '" + r.id + "')"; }
function line(r) {
    const args = /\{\d\}/.test(r.en + r.ru) ? '  [needs args]' : '';
    return (r.group + '/' + r.id).padEnd(34) + ' en: ' + (cut(r.en, 70) || '-') + ' | ru: ' + (cut(r.ru, 70) || '-') + args;
}

if (flag('--help') || flag('-h')) { console.log(HELP); process.exit(0); }
const asJson = flag('--json');

if (flag('--sections')) {
    const { rows, groups } = build();
    const counts = {};
    for (const r of rows) counts[r.group] = (counts[r.group] || 0) + 1;
    const list = groups.map(g => ({ group: g, keys: counts[g] || 0, meaning: GROUPS[g] || '' })).sort((a, b) => b.keys - a.keys);
    if (asJson) console.log(JSON.stringify(list, null, 1));
    else { for (const x of list) console.log(x.group + '  ' + String(x.keys).padStart(6) + '  ' + x.meaning); console.log('total keys: ' + rows.length); }
    process.exit(0);
}

if (flag('--get')) {
    const g = String(argv[0] || '').toUpperCase(), k = String(argv[1] || '');
    if (!g || !k) { console.error('Usage: --get <GROUP> <Key>'); process.exit(2); }
    const hit = build().rows.find(r => r.group === g && r.id.toLowerCase() === k.toLowerCase());
    if (!hit) { console.log('NOT FOUND: ' + g + '/' + k + ' (not in the reference snapshot)'); process.exit(1); }
    if (asJson) console.log(JSON.stringify(hit, null, 1));
    else console.log(g + '/' + hit.id + '\n  en: ' + hit.en + '\n  ru: ' + hit.ru + '\n  ' + call(hit));
    process.exit(0);
}

const sections = String(opt('--section', '') || '').toUpperCase().split(',').filter(Boolean);
const limit = Math.max(1, parseInt(opt('--limit', '25'), 10) || 25);
const onlyText = flag('--text'), onlyId = flag('--id'), exact = flag('--exact');
const query = argv.join(' ').trim();
if (!query) { console.log(HELP); process.exit(2); }

const q = query.toLowerCase();
function score(r) {
    let best = 99;
    const cands = [];
    if (!onlyId) cands.push(r.en, r.ru);
    if (!onlyText) cands.push(r.id);
    for (const c of cands) {
        const v = String(c).toLowerCase();
        if (!v) continue;
        const bare = v.replace(/[\s:.!\uFF1A]+$/, '');
        let s = 99;
        if (v === q || bare === q) s = 0;
        else if (!exact) {
            const i = v.indexOf(q);
            if (i === 0) s = 1;
            else if (i > 0) s = /[\s(\-/"']/.test(v.charAt(i - 1)) ? 2 : 3;
        }
        if (s < best) best = s;
    }
    return best;
}

const { rows } = build();
const hits = [];
for (const r of rows) {
    if (sections.length && sections.indexOf(r.group) === -1) continue;
    const s = score(r);
    if (s < 99) hits.push({ r, s });
}
function rank(g) { const i = ORDER.indexOf(g); return i === -1 ? ORDER.length : i; }
hits.sort((a, b) => a.s - b.s || rank(a.r.group) - rank(b.r.group) || (a.r.en.length || 999) - (b.r.en.length || 999) || a.r.id.localeCompare(b.r.id));

if (asJson) {
    console.log(JSON.stringify({ query, total: hits.length, rows: hits.slice(0, limit).map(h => Object.assign({ call: call(h.r) }, h.r)) }, null, 1));
    process.exit(hits.length ? 0 : 1);
}
if (!hits.length) {
    console.log('No in-game key matches "' + query + '"' + (sections.length ? ' in ' + sections.join(',') : '') + '.');
    console.log('Try one word, a synonym, the English or the Russian wording, or drop --exact / --section.');
    process.exit(1);
}
for (const h of hits.slice(0, limit)) console.log(line(h.r));
console.log('-- ' + hits.length + ' match(es)' + (hits.length > limit ? ', first ' + limit + ' shown: narrow with --section, --exact, --text or raise --limit' : '') +
    '. Use: loca.GetText(\'GROUP\', \'Key\')');
