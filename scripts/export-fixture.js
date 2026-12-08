#!/usr/bin/env node
/**
 * Maintains an empty legacy fixture-compatible JSON file.
 * Operational Purok and health data must come from MySQL; this script does not
 * export or create patient, BHW, maternal, immunization, or service records.
 *
 * Usage: node scripts/export-fixture.js
 */
'use strict';

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const outDir = path.join(root, 'backend', 'data');
fs.mkdirSync(outDir, { recursive: true });

const obsoleteCredentialsFile = path.join(outDir, 'credentials.json');
if (fs.existsSync(obsoleteCredentialsFile)) fs.unlinkSync(obsoleteCredentialsFile);

const purokData = {};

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
