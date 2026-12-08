// SHARED PUROK READ-MODEL & HELPERS
// Operational Purok and health records are populated by /bootstrap from the database.
// This file intentionally contains no patient, BHW, or health-record fixtures.

const purokData = {};

function computeStatus(nextVisitDate, lastVisitDate) {
  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  if (lastVisitDate && nextVisitDate) {
    const next = new Date(nextVisitDate);
    if (next < today) return 'Overdue';
    if (next.getMonth() === today.getMonth() && next.getFullYear() === today.getFullYear()) return 'Due This Month';
    return 'Completed';
  }
  if (!nextVisitDate && lastVisitDate) return 'Completed';
  return 'Due This Month';
}

function getOverdueDays(nextVisitDate) {
  const today = new Date();
  const next = new Date(nextVisitDate);
  return Math.max(0, Math.ceil((today - next) / 86400000));
}

const VACCINES = ['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'];
const PEP_DOSES = ['D0', 'D3', 'D7', 'D28'];

function getAllPurokRecords() {
  const records = [];
  Object.keys(purokData).forEach((key) => {
    const purok = purokData[key];
    (purok.records || []).forEach((record) => {
      records.push({ ...record, purok: purok.name, purokKey: key });
    });
  });
  return records;
}

function getPurokRecords(purokKey) {
  const purok = purokData[purokKey];
  if (!purok) return [];
  return (purok.records || []).map((record) => ({
    ...record,
    purok: purok.name,
    purokKey,
  }));
}

function getAnimalBiteRecords() {
  return getAllPurokRecords().filter((record) => record.type === 'AnimalBite');
}

function getReferralRecords() {
  return getAllPurokRecords().filter((record) => record.type === 'Referral');
}
