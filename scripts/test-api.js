#!/usr/bin/env node
/**
 * Runs the PHP API test suites sequentially.
 * Resolves the PHP binary from PHP_BIN, a local XAMPP install, or PATH.
 */
'use strict';

const fs = require('fs');
const { spawnSync } = require('child_process');
const path = require('path');

const root = path.resolve(__dirname, '..');
const requiredTestSecrets = [
  'EBH_TEST_ADMIN_PASSWORD',
  'EBH_TEST_BHW001_PASSWORD',
  'EBH_TEST_BHW002_PASSWORD',
  'EBH_TEST_NEW_PASSWORD',
];
const missingTestSecrets = requiredTestSecrets.filter((name) => !process.env[name]);

if (missingTestSecrets.length > 0) {
  console.error(`Set these environment variables before running API tests: ${missingTestSecrets.join(', ')}`);
  process.exit(1);
}

function resolvePhp() {
  const candidates = [
    process.env.PHP_BIN,
    'C:\\xampp\\php\\php.exe',
    '/usr/bin/php',
    'php',
  ].filter(Boolean);

  for (const candidate of candidates) {
    if (candidate === 'php') return candidate;
    if (fs.existsSync(candidate)) return candidate;
  }
  return 'php';
}

const php = resolvePhp();
const suites = [
  'backend/tests/api_auth.php',
  'backend/tests/api_crud.php',
  'backend/tests/api_rbac.php',
  'backend/tests/api_analytics.php',
  'backend/tests/api_closed_loop.php',
  'backend/tests/api_followups.php',
  'backend/tests/api_reporting.php',
];

console.log(`Using PHP: ${php}`);
for (const suite of suites) {
  console.log(`\n=== ${suite} ===`);
  const result = spawnSync(php, [suite], {
    cwd: root,
    stdio: 'inherit',
    env: process.env,
  });
  if (result.error) {
    console.error(`Failed to run ${suite}: ${result.error.message}`);
    process.exit(1);
  }
  if (result.status !== 0) {
    process.exit(result.status || 1);
  }
}

console.log('\nAll API suites passed.');
