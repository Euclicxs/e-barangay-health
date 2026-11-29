#!/usr/bin/env node
/**
 * Exports the legacy JS fixtures (js/purok-data.js + js/credentials.js) to JSON
 * under backend/data/ so PHP seeders can consume them without a JS runtime.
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

function load(file, exportName) {
  const code = fs.readFileSync(path.join(root, file), 'utf8');
  const ctx = { console, Date, Math, JSON };
  vm.createContext(ctx);
  vm.runInContext(code + `\n;globalThis.__export = ${exportName};`, ctx);
  return ctx.__export;
}

const purokData = load('js/purok-data.js', 'purokData');
const bhwCredentials = load('js/credentials.js', 'BHW_CREDENTIALS');
const adminCredentials = load('js/credentials.js', 'ADMIN_CREDENTIALS');

fs.writeFileSync(
  path.join(outDir, 'purok_data.json'),
  JSON.stringify({ puroks: purokData }, null, 2),
  'utf8'
);

fs.writeFileSync(
  path.join(outDir, 'credentials.json'),
  JSON.stringify({ admin: adminCredentials, bhws: bhwCredentials }, null, 2),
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
counts.users = 1 + bhwCredentials.length;
counts.bhwPurokAssignments = bhwCredentials.reduce((n, u) => n + (u.assignedPuroks || []).length, 0);

console.log(JSON.stringify(counts, null, 2));
