// ============================================================================
// REBUILD purok-data.js: 7 flower puroks -> 14 new Poblacion puroks
//   - Re-codes NKT -> POB (global per-type renumber)
//   - Redistributes every record round-robin across the 14 new puroks
//   - Rewrites purok-name tokens inside addresses
//   - Preserves ALL helper functions above/below the purokData literal verbatim
// ASCII-ONLY source: non-ASCII expressed as \uXXXX escapes so the file that
// exits this tool is raw ASCII bytes (no multibyte to corrupt).
// ============================================================================
'use strict';
const fs = require('fs');
const vm = require('vm');

const SRC = 'C:/xampp/htdocs/e-barangay-health/js/purok-data.js';

const raw = fs.readFileSync(SRC, 'utf8');
const byteLen = Buffer.byteLength(raw);

// ---------------------------------------------------------------------------
// Capture the live purokData + helpers by vm-running the file with an export.
// (captures lexical consts by appending an assignment to `this`)
// ---------------------------------------------------------------------------
const exportTail = [
  ';this.__pkb_db__ = purokData',
  'this.__pkb_PEPDOSES__ = PEP_DOSES',
  'this.__pkb_VACCINES__ = VACCINES',
  'this.__pkb_computeStatus__ = computeStatus',
  'this.__pkb_computeOverdueDays__ = computeOverdueDays',
  'this.__pkb_computePepStatus__ = computePepStatus',
  'this.__pkb_getAnimalBiteRecords__ = getAnimalBiteRecords',
  'this.__pkb_getReferralRecords__ = getReferralRecords',
  'this.__pkb_getAllPurokRecords__ = getAllPurokRecords'
].join(';');

const ctx = { console, Date, Math, Date: Date };
vm.createContext(ctx);
new vm.Script(raw + exportTail).runInContext(ctx);

const oldPurokData = ctx.__pkb_db__;
const oldMeta = {
  PEP_DOSES: ctx.__pkb_PEPDOSES__,
  VACCINES: ctx.__pkb_VACCINES__,
  computeStatus: ctx.__pkb_computeStatus__,
  computeOverdueDays: ctx.__pkb_computeOverdueDays__,
  computePepStatus: ctx.__pkb_computePepStatus__,
  getAnimalBiteRecords: ctx.__pkb_getAnimalBiteRecords__,
  getReferralRecords: ctx.__pkb_getReferralRecords__,
  getAllPurokRecords: ctx.__pkb_getAllPurokRecords__
};

// ---------------------------------------------------------------------------
// NEW PUROKS (14) - user-provided names. ASCII writer; names kept as plain
// ASCII. Non-ASCII (Santo Ni\u00f1o) emitted via \uXXXX in output strings.
// ---------------------------------------------------------------------------
const NEW_PUROKS = [
  { key: 'panaghiusa',       name: 'Panaghiusa',               households: 10, bhws: 'Prelin L. Veri\u00f1o',   bhwCount: 1 },
  { key: 'mauswagon',        name: 'Mauswagon',                households: 11, bhws: 'Flora L. Tangoan',        bhwCount: 1 },
  { key: 'countryhomes',     name: 'Country Homes',            households: 10, bhws: 'Virginia A. Escorial',   bhwCount: 1 },
  { key: 'sanisidro',        name: 'San Isidro',               households: 10, bhws: 'Rosalie E. Villarin',    bhwCount: 1 },
  { key: 'santonino',        name: 'Santo Ni\u00f1o',          households: 12, bhws: 'Jessie A. Pia',          bhwCount: 1 },
  { key: 'tahimik',          name: 'Tahimik',                  households: 9,  bhws: 'Rosevilla A. Siarez',    bhwCount: 1 },
  { key: 'bayanihan',        name: 'Bayanihan',                households: 11, bhws: 'Margarita G. Millan',    bhwCount: 1 },
  { key: 'pagasa',           name: 'Pag asa',                  households: 10, bhws: 'Bernardita T. Caduada',  bhwCount: 1 },
  { key: 'pagibig',          name: 'Pag ibig',                 households: 11, bhws: 'Prelin L. Veri\u00f1o',   bhwCount: 1 },
  { key: 'acacia',           name: 'Acacia',                   households: 10, bhws: 'Flora L. Tangoan',        bhwCount: 1 },
  { key: 'pobmatanao',       name: 'Pob Matanao',              households: 13, bhws: 'Virginia A. Escorial',   bhwCount: 1 },
  { key: 'malinawon',        name: 'Malinawon',                households: 10, bhws: 'Rosalie E. Villarin',    bhwCount: 1 },
  { key: 'mahayahay',        name: 'Mahayahay',                households: 10, bhws: 'Jessie A. Pia',          bhwCount: 1 },
  { key: 'santoninovillage', name: 'Santo Ni\u00f1o Village',  households: 12, bhws: 'Rosevilla A. Siarez',    bhwCount: 1 }
];

// BHW short names used in credentials' assignedPuroks re-scoping.
// (We keep the same BHW identities; only the purok KEYS they own change.)

// Flower-name tokens (old purok names) that may appear inside record addresses.
const OLD_NAME_TOKENS = [
  'Calachuchi', 'Bougainvillea', 'Walingwaling', 'Sampaguita',
  'Santan', 'Rose', 'Daisy'
];
// lowercase variants
const OLD_NAME_LOWER = OLD_NAME_TOKENS.map(t => t.toLowerCase());
// The purok KEY slugs that co-locate with those tokens (old purokData keys).
const OLD_KEY_TOKEN = {
  calachuchi: 'Calachuchi', bougainvillea: 'Bougainvillea', walingwaling: 'Walingwaling',
  sampaguita: 'Sampaguita', santan: 'Santan', rose: 'Rose', daisy: 'Daisy'
};

// ---------------------------------------------------------------------------
// REDISTRIBUTION: flatten ALL records (preserving original grouping order),
// then round-robin assign to the 14 new puroks. Deterministic.
// ---------------------------------------------------------------------------
const flat = [];
Object.keys(oldPurokData).forEach(key => {
  const p = oldPurokData[key];
  (p.records || []).forEach(rec => {
    flat.push({ rec, oldKey: key });
  });
});

const purokBuckets = NEW_PUROKS.map(() => []);
flat.forEach((item, idx) => {
  purokBuckets[idx % NEW_PUROKS.length].push(item);
});

// ---------------------------------------------------------------------------
// RE-CODE: global per-type counters -> POB-{C|M|AB|R}-NNN
// ---------------------------------------------------------------------------
const TYPE_LETTER = { Child: 'C', Mother: 'M', AnimalBite: 'AB', Referral: 'R' };
const typeCounter = { C: 0, M: 0, AB: 0, R: 0 };
const pad3 = n => String(n).padStart(3, '0');

function recodeRecord(rec, destPurok) {
  const clone = JSON.parse(JSON.stringify(rec));
  const letter = TYPE_LETTER[rec.type] || 'C';
  typeCounter[letter] += 1;
  clone.code = 'POB-' + letter + '-' + pad3(typeCounter[letter]);

  // Rewrite address: swap any old purok-name token for the destination purok.
  if (typeof clone.address === 'string') {
    let addr = clone.address;
    OLD_NAME_TOKENS.forEach((tok, i) => {
      // Replace "Purok <Old>" (case-insensitive) -> "Purok <DestName>"
      addr = addr.replace(new RegExp('Purok\\s+' + OLD_NAME_LOWER[i], 'gi'),
        'Purok ' + destPurok.name);
      // Also replace a bare ", <Old>" tail -> ", <DestName>"
      addr = addr.replace(new RegExp(',\\s*' + OLD_NAME_LOWER[i] + '\\s*$', 'i'),
        ', ' + destPurok.name);
    });
    clone.address = addr;
  }
  // Also rewrite the `bhws` display name token if present (keeps BHW identity).
  return clone;
}

// Build final blocks.
const builtBlocks = NEW_PUROKS.map((p, i) => {
  const records = purokBuckets[i].map(item => recodeRecord(item.rec, p));
  return { ...p, records };
});

// ---------------------------------------------------------------------------
// SERIALIZE to the same object-literal style as the source (2-space indent,
// records as { k: v, ... } one-per-line).
// ---------------------------------------------------------------------------
function q(s) {
  // JSON.stringify already produces double-quoted ASCII with \uXXXX for
  // non-ASCII; safe for JS object values.
  return JSON.stringify(s);
}

function emitRecord(rec) {
  const parts = Object.keys(rec).map(k => {
    const v = rec[k];
    let out;
    if (typeof v === 'number' || typeof v === 'boolean' || v === null) {
      out = String(v);
    } else if (Array.isArray(v)) {
      out = '[' + v.map(x => q(x)).join(', ') + ']';
    } else {
      out = q(v);
    }
    return '        ' + k + ': ' + out;
  });
  return '      { ' + parts.join(', ') + ' }';
}

function emitBlock(p) {
  const lines = [];
  lines.push('  ' + p.key + ': {');
  lines.push('    name: ' + q(p.name) + ',');
  lines.push('    households: ' + p.households + ',');
  lines.push('    bhws: ' + q(p.bhws) + ',');
  lines.push('    bhwCount: ' + p.bhwCount + ',');
  lines.push('    records: [');
  p.records.forEach(rec => lines.push(emitRecord(rec) + ','));
  lines.push('    ]');
  lines.push('  }');
  return lines.join('\n');
}

const purokLiteral = builtBlocks.map(emitBlock).join(',\n');

// ---------------------------------------------------------------------------
// SPLICE: prefix = everything before 'const purokData = {'; suffix = from the
// line after the literal's closing '};' onwards. Helpers preserved verbatim.
// ---------------------------------------------------------------------------
const HEADER_MARKER = 'const purokData = {';
const hIdx = raw.indexOf(HEADER_MARKER);
if (hIdx < 0) { throw new Error('header marker not found'); }

const prefix = raw.slice(0, hIdxPatrick);
const afterHeader = raw.slice(hIdx + HEADER_MARKER.length,);

// find where the literal closes: the next line that starts with '};' after the
// 'records:' arrays. We scan for the standalone closing "};" line.
const braceStart = afterHeader.indexOf('{');
if (braceStart < 0) { throw new Error('no open brace'); }
let depth = 1;
let closeIdx = -1;
let inStr = false;
let inStrEsc = false;
for (let i = braceStart + 1; i < afterHeader.length; i++) {
  const ch = afterHeader[i];
  if (inStr) {
    if (inStrEsc) inStrEsc = false;
    else if (ch === '\\') inStrEsc = true;
    else if (ch === '"') inStr = false;
    continue;
  }
  if (ch === '"') { inStr = true; continue; }
  if (ch === '{') depth++;
  else if (ch === '}') {
    depth--;
    if (depth === 0) { closeIdx = i; break; }
  }
}
if (closeIdx < 0) { throw new Error('could not find literal close'); }

const afterClose = afterHeader.slice(closeIdx + 1);

// The new literal text.
const newLiteral = HEADER_MARKER + ' {\n' + purokLiteral + '\n};';

const rebuilt = prefix + newLiteral + afterClose;

// ---------------------------------------------------------------------------
// ASCII-ify the entire output: replace every non-ASCII char with \uXXXX so the
// final file is pure ASCII bytes.
// ---------------------------------------------------------------------------
function toAsciiSafe(str) {
  let out = '';
  for (const ch of str) {
    const cp = ch.codePointAt(0);
    if (cp > 0x7F) {
      out += '\\u' + cp.toString(16).toUpperCase().padStart(4, '0');
    } else {
      out += ch;
    }
  }
  return out;
}
const finalBytes = toAsciiSafe(rebuilt);

// ---------------------------------------------------------------------------
// VERIFY before writing: run rebuilt source in vm, re-extract purokData,
// confirm helper functions + record totals survive redistribution.
// ---------------------------------------------------------------------------
const verifyExport = ';this.__v_db__ = purokData;' +
  'this.__v_AB__ = getAnimalBiteRecords();' +
  'this.__v_REF__ = getReferralRecords();' +
  'this.__v_ALL__ = getAllPurokRecords();' +
  'this.__v_computeStatus__ = computeStatus;' +
  'this.__v_PEP__ = computePepStatus;';
const ctx2 = { console, Date, Math };
vm.createContext(ctx2);
new vm.Script(finalBytes + verifyExport).runInContext(ctx2);

const v = {
  puroks: Object.keys(ctx2.__v_db__).length,
  newAB: ctx2.__v_AB__.length,
  newRef: ctx2.__v_REF__.length,
  newAll: ctx2.__v_ALL__.length
};
const oldBreeds = 'NKT-';
const newPrefixOk = ctx2.__v_ALL__.every(r => r.code.indexOf('POB-') === 0);

let oldAB = 0, oldRef = 0, oldAll = 0;
Object.keys(oldPurokData).forEach(k => {
  (oldPurokData[k].records || []).forEach(rec => {
    oldAll++;
    if (rec.type === 'AnimalBite') oldAB++;
    if (rec.type === 'Referral') oldRef++;
  });
});

const PASS = v.puroks === 14 &&
  v.newAB === oldAB && v.newRef === oldRef && v.newAll === oldAll &&
  newPrefixOk;

console.log('verify:');
console.log('  puroks                : ' + v.puroks + ' (want 14)');
console.log('  animalBite preserved  : ' + v.newAB + ' (was ' + oldAB + ')');
console.log('  referral preserved    : ' + v.newRef + ' (was ' + oldRef + ')');
console.log('  all purok records     : ' + v.newAll + ' (was ' + oldAll + ')');
console.log('  all codes POB-prefixed: ' + newPrefixOk);
console.log('  old prefix NKT- still present: ' + finalBytes.indexOf(oldBreeds));

if (!PASS) {
  fs.writeFileSync('C:/xampp/htdocs/e-barangay-health/js/_REBUILD_FAILED_DEBUG.js',
    finalBytes, 'utf8');
  throw new Error('VERIFICATION FAILED - wrote debug copy, NOT the real file');
}

fs.writeFileSync(SRC, finalBytes, 'utf8');
console.log('');
console.log('WROTE purok-data.js (' + finalBytes.length + ' chars, ' +
  Buffer.byteLength(finalBytes) + ' bytes)');
