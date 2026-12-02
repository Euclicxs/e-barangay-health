#!/usr/bin/env node
/**
 * Exports the legacy Purok and health-record fixtures to JSON under backend/data/.
 *
 * Usage: node scripts/export-fixture.js
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const outDir = path.join(root, 'backend', 'data');
fs.mkdirSync(outDir, { recursive: true });

const obsoleteCredentialsFile = path.join(outDir, 'credentials.json');
if (fs.existsSync(obsoleteCredentialsFile)) {
  fs.unlinkSync(obsoleteCredentialsFile);
}

function load(file, exportName) {
  const code = fs.readFileSync(path.join(root, file), 'utf8');
  const ctx = { console, Date, Math, JSON };
  vm.createContext(ctx);
  vm.runInContext(code + `\n;globalThis.__export = ${exportName};`, ctx);
  return ctx.__export;
}

const purokData = load('js/purok-data.js', 'purokData');

fs.writeFileSync(
  path.join(outDir, 'purok_data.json'),
  JSON.stringify({ puroks: purokData }, null, 2),
  'utf8'
);

const counts = { puroks: 0, records: 0, Child: 0, Mother: 0, AnimalBite: 0, Referral: 0 };
for (const key of Object.keys(purokData)) {
  counts.puroks += 1;
  for (const rec of purokData[key].records || []) {
    counts.records += 1;
    counts[rec.type] = (counts[rec.type] || 0) + 1;
  }
}

console.log(JSON.stringify(counts, null, 2));
