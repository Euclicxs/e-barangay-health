// FIDELITY PROBE 2 (semantic, ASCII-only, ~150 lines)
// Verifies that bigger ASCII content survives the write tool intact.
const fs = require('fs-extra');
module.exports = () => {
  const out = [];
  for (let i = 0; i < 140; i++) {
    out.push('record' + (i % 7) + ' seed' + i + ' abcdefghijklmnopqrstuvwxyz 0123456789 PVALUE');
  }
  const joined = out.join('|');
  const digest = require('crypto').createHash('sha1').update(joined).digest('hex');
  return { lines: out.length, sha1: digest, sample: out[99], tail: out[139] };
};
