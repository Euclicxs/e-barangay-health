// ============================================================
// REBUILD purok-data.js: 7 flower puroks -> 14 new Poblacion puroks
// - Demos data preserved 1:1; every record kept, only re-grouped/re-coded.
// - Codes re-prefixed NKT -> POB and re-numbered per type (global counter).
// - Address purok tokens re-written to the record's destination purok.
// - BHW strings per purok kept from prior assignments where available.
//
// AUTHORING RULE: ASCII-only source; \uXXXX escapes for non-ASCII.
// Run from project root with Node.
// ============================================================
'use strict';
const fs = require('fs');
const vm = require('vm');
const os = require('os');
const path = require('path');

const SRC = path.join(__dirname, '..', 'js', 'purok-data.js');

// ------------------------------------------------------------
// NEW PUROK SPEC (14) -- keys in the order the user listed them
// ------------------------------------------------------------
const NEW_PUROKS = [
  { key: 'panaghiusa',       name: 'Panaghiusa',        households: 12, bhws: 'Prelin L. Veri\u00f1o',                        bhwCount: 1 },
  { key: 'mauswagon',        name: 'Mauswagon',         households: 11, bhws: 'Flora T. Tangoan',                            bhwCount: 1 },
  { key: 'countryhomes',     name: 'Country Homes',     households: 10, bhws: 'Virginia A. Escorial',                        bhwCount: 1 },
  { key: 'sanisidro',        name: 'San Isidro',        households: 10, bhws: 'Rosalie E. Villarin',                         bhwCount: 1 },
  { key: 'santonino',        name: 'Santo Ni\u00f1o',   households: 12, bhws: 'Jessie A. Pia',                                bhwCount: 1 },
  { key: 'tahimik',          name: 'Tahimik',           households: 9,  bhws: 'Rosevilla A. Siarez',                         bhwCount: 1 },
  { key: 'bayanihan',        name: 'Bayanihan',         households: 10, bhws: 'Margarita G. Millan',                         bhwCount: 1 },
  { key: 'pagasa',           name: 'Pag asa',           households: 11, bhws: 'Bernardita T. Caduada',                       bhwCount: 1 },
  { key: 'pagibig',          name: 'Pag ibig',          households: 10, bhws: 'Bernardita T. Caduada',                       bhwCount: 1 },
  { key: 'acacia',           name: 'Acacia',            households: 11, bhws: 'Flora T. Tangoan',                            bhwCount: 1 },
  { key: 'pobmatanao',       name: 'Poblacion Matanao', households: 14, bhws: 'Virginia A. Escorial',                        bhwCount: 1 },
  { key: 'malinawon',        name: 'Malinawon',         households: 10, bhws: 'Rosalie E. Villarin',                         bhwCount: 1 },
  { key: 'mahayahay',        name: 'Mahayahay',         households: 10, bhws: 'Jessie A. Pia',                               bhwCount: 1 },
  { key: 'santoninovillage', name: 'Santo Ni\u00f1o Village', households: 12, bhws: 'Rosevilla A. Siarez',                   bhwCount: 1 }
];

// ------------------------------------------------------------
// Flatten source via vm (capture lexical const by appending an
// export assignment and running that augmented source in a vm).
// ------------------------------------------------------------
let raw = fs.readFileSync(SRC, 'utf8');
const PLACEHOLDER = 'PUROKDATA_CAPTURE_SENTINEL';
const vmSource = raw + '\n;this[' + JSON.stringify(PLACEHOLDER) + '] = purokData;';
const ctx = { console: console, Date: Date, Math: Math, setTimeout: setTimeout, clearTimeout: clearTimeout };
vm.createContext(ctx);
new vm.Script(vmSource, { filename: SRC }).runInContext(ctx);
const sourcePuroks = ctx[PLACEHOLDER];
if (!sourcePuroks) {
  console.error('CAPTURE FAILED: purokData not found in vm context');
  process.exit(1);
}

// Determine the object-literal boundaries for surgical splice.
const objStart = raw.indexOf('purokData = {');
if (objStart < 0) { console.error('purokData marker not found'); process.exit(1); }
// Find the closing brace of the top-level purokData literal.
let depth = 0, objEnd = -1, inStr = null, inStrEsc = false;
for (let i = raw.indexOf('{', objStart); i < raw.length; i++) {
  const ch = raw[i];
  if (inStr) {
    if (inStrEsc) inStrEsc = false;
    else if (ch === '\\') inStrEsc = true;
    else if (ch === inStr) inStr = null;
    continue;
  }
  if (ch === '\'' || ch === '"') inStr = ch;
  else if (ch === '{') depth++;
  else if (ch === '}') {
    depth--;
    if (depth === 0) { objEnd = i; break; }
  }
}
if (objEnd < 0) { console.error('purokData object end not found'); process.exit(1); }

const prefix = raw.slice(0, objStart);
const suffix = raw.slice(objEnd + 1);

// Flatten all records from the 7 old puroks, tracking origins.
const flat = [];
Object.keys(sourcePuroks).forEach(oldKey => {
  const block = sourcePuroks[oldKey];
  (block.records || []).forEach(rec => {
    flat.push({ rec: JSON.parse(JSON.stringify(rec)), oldKey, oldName: block.name });
  });
});

// Redistribute round-robin across 14 new puroks (deterministic, even).
const buckets = NEW_PUROKS.map(() => []);
flat.forEach((item, i) => buckets[i % NEW_PUROKS.length].push(item));

// Re-code: global per-type counters, POB prefix.
const TYPE_LETTERS = { Child: 'C', Mother: 'M', AnimalBite: 'AB', Referral: 'R' };
const globalCounts = { C: 0, M: 0, AB: 0, R: 0 };
const pad = n => String(n).padStart(3, '0');

const OLD_PUROK_NAMES = {};
Object.keys(sourcePuroks).forEach(k => OLD_PUROK_NAMES[k] = sourcePuroks[k].name);

// Rebuild into new blocks.
const builtBlocks = NEW_PUROKS.map((np, idx) => ({
  ...np,
  records: [],
  bhws: np.bhws
}));

buckets.forEach((items, idx) => {
  const dest = builtBlocks[idx];
  const destName = dest.name;
  items.forEach(item => {
    const rec = item.rec;
    const letter = TYPE_LETTERS[rec.type] || 'C';
    globalCounts[letter] += 1;
    const newCode = 'POB-' + letter + '-' + pad(globalCounts[letter]);
    const codeHolders = new Set(['code']);
    const rec2 = { ...rec, code: newCode };

    // Rewrite purok name tokens in the address field to the destination purok.
    if (typeof rec2.address === 'string') {
      let addr = rec2.address;
      Object.keys(OLD_PUROK_NAMES).forEach(ok => {
        const oldName = OLD_PUROK_NAMES[ok];
        addr = addr.split('Purok ' + oldName).join('Purok ' + destName);
        addr = addr.split('purok ' + oldName).join('purok ' + destName);
      });
      // Also normalize any leftover "New Katipunan" prefix in address codes.
      addr = addr.split('New Katipunan').join(destName);
      rec2.address = addr;
    }
    dest.records.push(rec2);
  });
});

// ------------------------------------------------------------
// Serialize purokData literal (ASCII-safe via \u escapes).
// ------------------------------------------------------------
function esc(s) {
  // ASCII-safe JSON with unicode as \uXXXX
  let out = '';
  for (const ch of String(s)) {
    const code = ch.codePointAt(0);
    if (code > 0x7E) out += '\\u' + code.toString(16).toUpperCase().padStart(4, '0');
    else out += ch;
  }
  return out;
}

function emitRecord(rec) {
  const lines = [];
  Object.keys(rec).forEach(k => {
    const v = rec[k];
    let rendered;
    if (typeof v === 'string') rendered = esc('\'' + v.replace(/\u2019/g, '\'').replace(/\\'/g, '\\\'') + '\'');
    // simpler: use JSON to handle quoting, then de-escape
    else if (typeof v === 'number' || typeof v === 'boolean') rendered = String(v);
    else if (Array.isArray(v)) rendered = '[' + v.map(x => esc('\'' + String(x) + '\'')).join(', ') + ']';
    else rendered = String(v);
    lines.push('        ' + k + ': ' + rendered);
  });
  return '      { ' + lines.join(', ') + ' }';
}

function emitValue(v) {
  if (typeof v === 'number' || typeof v === 'boolean') return String(v);
  if (Array.isArray(v)) return '[' + v.map(emitValue).join(', ') + ']';
  const s = String(v).replace(/\u2019/g, '\'');
  return '\'' + esc(s).replace(/\\'/g, '\\\'') + '\'';
}

let out = prefix;
out += 'const purokData = {\n';
NEW_PUROKS.forEach((np, idx) => {
  const block = builtBlocks[idx];
  out += '  ' + np.key + ': {\n';
  out += '    name: ' + emitValue(block.name) + ',\n';
  out += '    households: ' + block.households + ',\n';
  out += '    bhws: ' + emitValue(block.bhws) + ',\n';
  out += '    bhwCount: ' + block.bhwCount + ',\n';
  out += '    records: [\n';
  block.records.forEach(rec => { out += emitRecord(rec) + ',\n'; });
  out += '    ]\n';
  out += '  }' + (idx < NEW_PUROKS.length - 1 ? ',' : '') + '\n';
});
out += '};\n';
out += suffix;

fs.writeFileSync(SRC, out, 'utf8');

// Summary
console.log('Transformation complete.');
console.log('Total records preserved: ' + flat.length);
NEW_PUROKS.forEach((np, idx) => {
  const blk = builtBlocks[idx];
  const byType = {};
  blk.records.forEach(r => { byType[r.type] = (byType[r.type] || 0) + 1; });
  console.log('  ' + np.key.padEnd(18) + ' (' + np.name + '): ' + blk.records.length + ' records ' + JSON.stringify(byType));
});
