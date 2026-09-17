// SHARED PUROK DATA & HELPERS
// Loaded by admin.html (Purok Masterlists & Data Analytics), child.html, maternal.html, reports.html.

// COMPUTE STATUS FROM DATES
function computeStatus(nextVisitDate, lastVisitDate) {
  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());

  if (lastVisitDate && nextVisitDate) {
    const next = new Date(nextVisitDate);
    const nextDay = new Date(next.getFullYear(), next.getMonth(), next.getDate());

    if (nextDay < today) {
      return 'Overdue';
    }
    if (nextDay.getMonth() === today.getMonth() && nextDay.getFullYear() === today.getFullYear()) {
      return 'Due This Month';
    }
    return 'Completed';
  }
  if (!nextVisitDate && lastVisitDate) {
    return 'Completed';
  }
  return 'Due This Month';
}

function getOverdueDays(nextVisitDate) {
  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  const next = new Date(nextVisitDate);
  const nextDay = new Date(next.getFullYear(), next.getMonth(), next.getDate());
  const diff = today - nextDay;
  return Math.ceil(diff / (1000 * 60 * 60 * 24));
}

const VACCINES = ['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'];

// DATABASE PER PUROK
const purokData = {
  panaghiusa: {
    name: "Panaghiusa",
    households: 7,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-C-001", name: "Amara Grace Dela Cruz", type: "Child", sex: "Female", address: "Blk 1 Lot 3, Purok Panaghiusa", birthDate: "2024-11-15", lastVisitDate: "2026-09-05", nextVisitDate: "2026-10-05", weight: 11.8, height: 88, temp: 36.5, rr: 26, muac: 16.2, motherGuardian: "Maria Luisa Aquino", contact: "0917-245-8871", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-002", name: "Liam Gabriel Santos", type: "Child", sex: "Male", address: "Phase 1 Lot 4, Purok Panaghiusa", birthDate: "2025-01-10", lastVisitDate: "2026-09-10", nextVisitDate: "2026-10-12", weight: 12.6, height: 90, temp: 36.4, rr: 25, muac: 16, motherGuardian: "Jennifer Anne Pascual", contact: "0917-402-1190", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-003", name: "Rafael Cruz Mendoza", type: "Child", sex: "Male", address: "Sitio 2 Blk B, Purok Panaghiusa", birthDate: "2026-04-10", lastVisitDate: "2026-08-20", nextVisitDate: "2026-09-20", weight: 6.9, height: 63, temp: 36.6, rr: 33, muac: 13.3, motherGuardian: "Merlinda Avenido Pahayahay", contact: "0918-118-9924", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV"] },
      { code: "POB-C-004", name: "Ashlyn Kate Dizon", type: "Child", sex: "Female", address: "Lot 10 Blk 1, Purok Panaghiusa", birthDate: "2024-10-05", lastVisitDate: "2026-09-08", nextVisitDate: "2026-10-08", weight: 13.1, height: 92, temp: 36.6, rr: 24, muac: 16.3, motherGuardian: "Janice Marie Quibranza", contact: "0918-552-6630", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-005", name: "Shania Cole Arbiol", type: "Child", sex: "Female", address: "Blk 6 Lot 1, Purok Panaghiusa", birthDate: "2026-07-22", lastVisitDate: "2026-08-24", nextVisitDate: "2026-09-24", weight: 5.6, height: 56, temp: 36.7, rr: 36, muac: 12.6, motherGuardian: "Marife G. Tulio", contact: "0919-437-6021", vaccines: ["BCG", "OPV"] },
      { code: "POB-C-006", name: "Jiro Ken Flores", type: "Child", sex: "Male", address: "Lot 7 Blk 2, Purok Panaghiusa", birthDate: "2025-06-02", lastVisitDate: "2026-08-04", nextVisitDate: "2026-09-04", weight: 10.8, height: 80, temp: 36.8, rr: 28, muac: 15.4, motherGuardian: "Novalyn C. Traya", contact: "0917-948-2276", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-M-001", name: "Tereza Mae Ballesteros", type: "Mother", address: "Phase A Lot 10, Purok Panaghiusa", birthDate: "1994-03-27", lastVisitDate: "2026-10-08", nextVisitDate: "2026-11-08", weight: 67.3, bp: "114/74", pr: 78, temp: 36.5, ttDose: "TT 4", iron: false },
    ]
  },
  mauswagon: {
    name: "Mauswagon",
    households: 7,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-C-007", name: "Kian Rafael De Guzman", type: "Child", sex: "Male", address: "Blk 1 Lot 6, Purok Mauswagon", birthDate: "2025-12-02", lastVisitDate: "2026-05-02", nextVisitDate: "2026-09-08", weight: 9.3, height: 74, temp: 36.6, rr: 30, muac: 14.2, motherGuardian: "Sheila Mae Bernardo", contact: "0918-332-4410", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1"] },
      { code: "POB-C-008", name: "Camille Faith Garcia", type: "Child", sex: "Female", address: "Phase 2 Lot 1, Purok Mauswagon", birthDate: "2025-03-05", lastVisitDate: "2026-11-05", nextVisitDate: "2026-12-05", weight: 11.5, height: 86, temp: 36.6, rr: 27, muac: 15.6, motherGuardian: "Jocelyn Dalisay Duque", contact: "0918-633-2201", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-009", name: "Hannah Mae Lagrimas", type: "Child", sex: "Female", address: "Sitio 1 Blk D, Purok Mauswagon", birthDate: "2025-08-20", lastVisitDate: "2026-07-15", nextVisitDate: "2026-08-15", weight: 9.8, height: 76, temp: 36.7, rr: 29, muac: 14.5, motherGuardian: "Clarissa Joy Maturan", contact: "0915-447-8820", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1"] },
      { code: "POB-C-010", name: "Gabriel Tristan Umali", type: "Child", sex: "Male", address: "Lot 11 Blk 2, Purok Mauswagon", birthDate: "2025-03-02", lastVisitDate: "2026-08-27", nextVisitDate: "2026-09-27", weight: 11.1, height: 83, temp: 36.7, rr: 27, muac: 15.7, motherGuardian: "Rhea Angela Gamboa", contact: "0915-339-8450", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-011", name: "Xander Kyle Bustamante", type: "Child", sex: "Male", address: "Blk 6 Lot 3, Purok Mauswagon", birthDate: "2026-09-01", lastVisitDate: "2026-09-10", nextVisitDate: "2026-09-30", weight: 4.8, height: 51, temp: 36.9, rr: 40, muac: 11.9, motherGuardian: "Babylyn Nacion", contact: "0917-883-5510", vaccines: ["BCG"] },
      { code: "POB-M-002", name: "Lorelai Dawn Magno", type: "Mother", address: "Lot 7 Blk 1, Purok Mauswagon", birthDate: "1996-06-28", lastVisitDate: "2026-10-18", nextVisitDate: "2026-11-18", weight: 63.5, bp: "112/72", pr: 78, temp: 36.5, ttDose: "TT 3", iron: true },
      { code: "POB-M-003", name: "Yvonne Claire Enopia", type: "Mother", address: "Phase B Lot 3, Purok Mauswagon", birthDate: "1996-09-11", lastVisitDate: "2026-08-24", nextVisitDate: "2026-09-24", weight: 62.1, bp: "118/78", pr: 80, temp: 36.7, ttDose: "TT 2", iron: true },
    ]
  },
  countryhomes: {
    name: "Country Homes",
    households: 7,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-C-012", name: "Zia Mae Salvacion", type: "Child", sex: "Female", address: "Blk 2 Lot 1, Purok Country Homes", birthDate: "2026-05-20", lastVisitDate: "2026-07-25", nextVisitDate: "2026-09-25", weight: 6.8, height: 62, temp: 36.8, rr: 34, muac: 13.1, motherGuardian: "Evelyn Rose Dagohoy", contact: "0917-556-2014", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV"] },
      { code: "POB-C-013", name: "Jhonna Marie Sales", type: "Child", sex: "Female", address: "Phase 2 Lot 4, Purok Country Homes", birthDate: "2026-01-22", lastVisitDate: "2026-07-28", nextVisitDate: "2026-09-30", weight: 7.9, height: 69, temp: 36.7, rr: 32, muac: 13.8, motherGuardian: "Marites Jandusay Bengco", contact: "0915-772-3341", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV"] },
      { code: "POB-C-014", name: "Ezekiel Domingo Rabanes", type: "Child", sex: "Male", address: "Sitio 2 Blk C, Purok Country Homes", birthDate: "2025-11-30", lastVisitDate: "2026-08-22", nextVisitDate: "2026-09-22", weight: 8.7, height: 72, temp: 36.5, rr: 30, muac: 14.1, motherGuardian: "Divina Gracia Saladino", contact: "0919-722-6641", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1"] },
      { code: "POB-C-015", name: "Serena Faith Villafuerte", type: "Child", sex: "Female", address: "Lot 12 Blk 3, Purok Country Homes", birthDate: "2025-02-12", lastVisitDate: "2026-09-09", nextVisitDate: "2026-09-09", weight: 10.9, height: 82, temp: 36.4, rr: 28, muac: 15.5, motherGuardian: "Catherine Joy Panaguiton", contact: "0919-908-1147", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-M-004", name: "Analiza Joy Soriano", type: "Mother", address: "Blk 5 Lot 6, Purok Country Homes", birthDate: "1999-11-03", lastVisitDate: "2026-07-03", nextVisitDate: "2026-09-03", weight: 58.6, bp: "116/76", pr: 79, temp: 36.6, ttDose: "TT 2", iron: true },
      { code: "POB-M-005", name: "Edith Claveria Oliva", type: "Mother", address: "Lot 4 Blk 2, Purok Country Homes", birthDate: "1995-04-19", lastVisitDate: "2026-08-17", nextVisitDate: "2026-09-17", weight: 60.8, bp: "116/76", pr: 80, temp: 36.6, ttDose: "TT 2", iron: true },
      { code: "POB-M-006", name: "Genalyn V. Sindol", type: "Mother", address: "Phase B Lot 6, Purok Country Homes", birthDate: "1990-07-07", lastVisitDate: "2026-09-20", nextVisitDate: "2026-10-20", weight: 70.9, bp: "130/85", pr: 88, temp: 36.9, ttDose: "TT 5", iron: false },
    ]
  },
  sanisidro: {
    name: "San Isidro",
    households: 7,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-C-016", name: "Marcus Levi Palencia", type: "Child", sex: "Male", address: "Blk 2 Lot 5, Purok San Isidro", birthDate: "2025-02-28", lastVisitDate: "2026-09-10", nextVisitDate: "2026-11-10", weight: 11.2, height: 84, temp: 36.4, rr: 27, muac: 15.8, motherGuardian: "Fe Corazon Lumibao", contact: "0919-118-7732", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-017", name: "Nathaniel Cipriano", type: "Child", sex: "Male", address: "Phase 3 Lot 2, Purok San Isidro", birthDate: "2024-08-14", lastVisitDate: "2026-10-20", nextVisitDate: "2026-11-20", weight: 13.4, height: 94, temp: 36.5, rr: 24, muac: 16.4, motherGuardian: "Glenda Rose Villarico", contact: "0919-044-7718", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-018", name: "Leanne Margaux Tupas", type: "Child", sex: "Female", address: "Sitio 3 Blk A, Purok San Isidro", birthDate: "2025-05-16", lastVisitDate: "2026-09-18", nextVisitDate: "2026-10-18", weight: 10.6, height: 82, temp: 36.4, rr: 28, muac: 15.2, motherGuardian: "Annalee F. Delgado", contact: "0917-660-3145", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-019", name: "Cayson Liam Del Rosario", type: "Child", sex: "Male", address: "Lot 13 Blk 1, Purok San Isidro", birthDate: "2026-07-01", lastVisitDate: "2026-08-22", nextVisitDate: "2026-08-22", weight: 5.9, height: 57, temp: 36.9, rr: 36, muac: 12.7, motherGuardian: "Imelda Rose Carumba", contact: "0917-270-5691", vaccines: ["BCG", "OPV", "IPV"] },
      { code: "POB-M-007", name: "Daisy May Tuyogon", type: "Mother", address: "Blk 5 Lot 5, Purok San Isidro", birthDate: "1992-02-14", lastVisitDate: "2026-11-08", nextVisitDate: "2026-12-08", weight: 66.4, bp: "124/82", pr: 84, temp: 36.8, ttDose: "TT 4", iron: false },
      { code: "POB-M-008", name: "Grace Ann Pelenio", type: "Mother", address: "Lot 5 Blk 1, Purok San Isidro", birthDate: "1988-12-25", lastVisitDate: "2026-09-05", nextVisitDate: "2026-10-05", weight: 71.8, bp: "128/84", pr: 87, temp: 36.9, ttDose: "TT 5", iron: false },
      { code: "POB-M-009", name: "Ma. Kristine Pasco", type: "Mother", address: "Phase B Lot 8, Purok San Isidro", birthDate: "1998-12-01", lastVisitDate: "2026-08-28", nextVisitDate: "2026-09-28", weight: 57.8, bp: "110/70", pr: 79, temp: 36.4, ttDose: "TT 1", iron: true },
    ]
  },
  santonino: {
    name: "Santo Nino",
    households: 7,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-C-020", name: "Ynez Claire Monteverde", type: "Child", sex: "Female", address: "Blk 3 Lot 2, Purok Santo Nino", birthDate: "2026-08-12", lastVisitDate: "2026-09-02", nextVisitDate: "2026-09-02", weight: 5.1, height: 54, temp: 36.9, rr: 38, muac: 12.4, motherGuardian: "Rowena Faith Daganta", contact: "0915-809-3345", vaccines: ["BCG", "OPV"] },
      { code: "POB-C-021", name: "Aira Belle Manansala", type: "Child", sex: "Female", address: "Phase 3 Lot 5, Purok Santo Nino", birthDate: "2026-06-09", lastVisitDate: "2026-08-06", nextVisitDate: "2026-09-06", weight: 6.2, height: 59, temp: 36.9, rr: 35, muac: 12.9, motherGuardian: "Noralyn Espina Cabig", contact: "0917-883-0067", vaccines: ["BCG", "OPV", "IPV"] },
      { code: "POB-M-010", name: "Rosario Blanca Torres", type: "Mother", address: "Sitio 1 Blk C, Purok Santo Nino", birthDate: "1994-09-14", lastVisitDate: "2026-10-15", nextVisitDate: "2026-11-15", weight: 64.8, bp: "112/72", pr: 79, temp: 36.5, ttDose: "TT 3", iron: true },
      { code: "POB-M-011", name: "Cristina Mae Navarro", type: "Mother", address: "Lot 12 Blk 1, Purok Santo Nino", birthDate: "1997-01-22", lastVisitDate: "2026-09-10", nextVisitDate: "2026-10-10", weight: 61, bp: "114/74", pr: 78, temp: 36.6, ttDose: "TT 2", iron: true },
      { code: "POB-M-012", name: "Liza Marie Bonganciso", type: "Mother", address: "Blk 5 Lot 7, Purok Santo Nino", birthDate: "1996-07-21", lastVisitDate: "2026-08-18", nextVisitDate: "2026-09-18", weight: 64.1, bp: "118/78", pr: 80, temp: 36.5, ttDose: "TT 3", iron: true },
      { code: "POB-M-013", name: "Sheryl Mae Quinones", type: "Mother", address: "Lot 6 Blk 2, Purok Santo Nino", birthDate: "1998-10-08", lastVisitDate: "2026-08-07", nextVisitDate: "2026-09-07", weight: 56.7, bp: "110/70", pr: 76, temp: 36.4, ttDose: "TT 1", iron: true },
      { code: "POB-AB-001", name: "Kevin A. Magnayon", type: "AnimalBite", sex: "Male", age: 23, address: "Phase A Lot 14, Purok Santo Nino", contact: "0917-618-9165", biteDate: "2026-08-25", animal: "Dog", animalStatus: "Stray", animalVaccinated: false, category: "Category III", woundCare: "Washed with soap and water", rig: false, doses: ["D0", "D3", "D7"], nextPepDate: "2026-09-01", pepStatus: "Referred", referredTo: "Municipal Health Office \u2014 Matanao (ABTC)", reasonForReferral: "Category III bite \u2014 requires RIG", referredBy: "Flora L. Tangoan" },
    ]
  },
  tahimik: {
    name: "Tahimik",
    households: 7,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-M-014", name: "Maria Luisa Aquino", type: "Mother", address: "Blk 1 Lot 5, Purok Tahimik", birthDate: "1995-03-20", lastVisitDate: "2026-08-01", nextVisitDate: "2026-10-01", weight: 62.4, bp: "110/70", pr: 78, temp: 36.6, ttDose: "TT 2", iron: true },
      { code: "POB-M-015", name: "Jennifer Anne Pascual", type: "Mother", address: "Phase 1 Lot 8, Purok Tahimik", birthDate: "1991-05-08", lastVisitDate: "2026-10-05", nextVisitDate: "2026-11-05", weight: 70.1, bp: "130/85", pr: 88, temp: 37, ttDose: "TT 4", iron: false },
      { code: "POB-M-016", name: "Merlinda Avenido Pahayahay", type: "Mother", address: "Sitio 2 Blk A, Purok Tahimik", birthDate: "1992-04-03", lastVisitDate: "2026-07-08", nextVisitDate: "2026-09-08", weight: 71.3, bp: "135/88", pr: 90, temp: 37.1, ttDose: "TT 2", iron: false },
      { code: "POB-M-017", name: "Janice Marie Quibranza", type: "Mother", address: "Lot 10 Blk 2, Purok Tahimik", birthDate: "1993-12-08", lastVisitDate: "2026-07-20", nextVisitDate: "2026-08-20", weight: 67.7, bp: "128/84", pr: 85, temp: 36.9, ttDose: "TT 4", iron: true },
      { code: "POB-M-018", name: "Marife G. Tulio", type: "Mother", address: "Blk 6 Lot 2, Purok Tahimik", birthDate: "1989-05-30", lastVisitDate: "2026-09-30", nextVisitDate: "2026-10-30", weight: 72, bp: "132/86", pr: 89, temp: 37, ttDose: "TT 5", iron: false },
      { code: "POB-M-019", name: "Novalyn C. Traya", type: "Mother", address: "Lot 7 Blk 4, Purok Tahimik", birthDate: "1997-02-23", lastVisitDate: "2026-08-29", nextVisitDate: "2026-09-29", weight: 59.9, bp: "118/78", pr: 82, temp: 36.7, ttDose: "TT 2", iron: false },
      { code: "POB-AB-002", name: "Jenny Rose C. Paera", type: "AnimalBite", sex: "Female", age: 19, address: "Phase B Lot 10, Purok Tahimik", contact: "0918-902-4471", biteDate: "2026-09-13", animal: "Cat", animalStatus: "Owned", animalVaccinated: true, category: "Category I", woundCare: "Cleaned & disinfected", rig: false, doses: ["D0", "D3"], nextPepDate: "2026-09-16", pepStatus: "On-going", referredBy: "Prelin L. Veri\u00F1o" },
    ]
  },
  bayanihan: {
    name: "Bayanihan",
    households: 7,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-M-020", name: "Sheila Mae Bernardo", type: "Mother", address: "Blk 3 Lot 2, Purok Bayanihan", birthDate: "1993-07-12", lastVisitDate: "2026-06-20", nextVisitDate: "2026-09-05", weight: 58.9, bp: "120/80", pr: 82, temp: 37, ttDose: "TT 3", iron: true },
      { code: "POB-M-021", name: "Jocelyn Dalisay Duque", type: "Mother", address: "Phase 1 Lot 10, Purok Bayanihan", birthDate: "1994-12-19", lastVisitDate: "2026-08-22", nextVisitDate: "2026-09-22", weight: 59.2, bp: "110/70", pr: 74, temp: 36.5, ttDose: "TT 2", iron: true },
      { code: "POB-M-022", name: "Clarissa Joy Maturan", type: "Mother", address: "Sitio 1 Blk E, Purok Bayanihan", birthDate: "1997-08-25", lastVisitDate: "2026-08-26", nextVisitDate: "2026-09-26", weight: 57.4, bp: "108/68", pr: 75, temp: 36.6, ttDose: "TT 1", iron: true },
      { code: "POB-M-023", name: "Rhea Angela Gamboa", type: "Mother", address: "Lot 11 Blk 1, Purok Bayanihan", birthDate: "1995-06-30", lastVisitDate: "2026-08-23", nextVisitDate: "2026-09-23", weight: 59.5, bp: "110/70", pr: 76, temp: 36.5, ttDose: "TT 3", iron: false },
      { code: "POB-M-024", name: "Babylyn Nacion", type: "Mother", address: "Blk 6 Lot 4, Purok Bayanihan", birthDate: "2001-01-09", lastVisitDate: "2026-07-26", nextVisitDate: "2026-08-26", weight: 52.9, bp: "108/68", pr: 75, temp: 36.4, ttDose: "TT 1", iron: true },
      { code: "POB-AB-003", name: "Suriga T. Mambuay", type: "AnimalBite", sex: "Male", age: 8, address: "Lot 9 Blk 3, Purok Bayanihan", contact: "0915-770-1834", biteDate: "2026-09-12", animal: "Dog", animalStatus: "Owned", animalVaccinated: true, category: "Category II", woundCare: "Washed with soap and water", rig: false, doses: ["D0"], nextPepDate: "2026-09-15", pepStatus: "Due", referredBy: "Bernardita T. Caduada" },
      { code: "POB-R-001", name: "Ismael V. Dela Fuente", type: "Referral", patientType: "General", address: "Phase A Lot 6, Purok Bayanihan", referredBy: "Flora L. Tangoan", referDate: "2026-09-11", referredTo: "RHU Matanao", reason: "Laceration wound \u2014 possible tetanus", referralStatus: "Completed" },
    ]
  },
  pagasa: {
    name: "Pag asa",
    households: 6,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-M-025", name: "Evelyn Rose Dagohoy", type: "Mother", address: "Blk 2 Lot 3, Purok Pag asa", birthDate: "1997-10-02", lastVisitDate: "2026-08-15", nextVisitDate: "2026-09-19", weight: 66.3, bp: "115/75", pr: 76, temp: 36.5, ttDose: "TT 1", iron: false },
      { code: "POB-M-026", name: "Marites Jandusay Bengco", type: "Mother", address: "Phase 2 Lot 6, Purok Pag asa", birthDate: "1996-02-11", lastVisitDate: "2026-07-25", nextVisitDate: "2026-08-25", weight: 63.7, bp: "118/78", pr: 79, temp: 36.6, ttDose: "TT 1", iron: true },
      { code: "POB-M-027", name: "Divina Gracia Saladino", type: "Mother", address: "Sitio 2 Blk D, Purok Pag asa", birthDate: "1990-11-17", lastVisitDate: "2026-11-15", nextVisitDate: "2026-12-15", weight: 69, bp: "120/80", pr: 82, temp: 36.7, ttDose: "TT 5", iron: false },
      { code: "POB-M-028", name: "Catherine Joy Panaguiton", type: "Mother", address: "Lot 12 Blk 4, Purok Pag asa", birthDate: "1991-10-12", lastVisitDate: "2026-10-30", nextVisitDate: "2026-11-30", weight: 70.2, bp: "121/79", pr: 83, temp: 36.7, ttDose: "TT 5", iron: false },
      { code: "POB-AB-004", name: "Ebrado V. Tinoy", type: "AnimalBite", sex: "Male", age: 29, address: "Blk 7 Lot 2, Purok Pag asa", contact: "0918-144-5092", biteDate: "2026-09-14", animal: "Dog", animalStatus: "Owned", animalVaccinated: true, category: "Category II", woundCare: "Washed with soap and water", rig: false, doses: ["D0"], nextPepDate: "2026-09-17", pepStatus: "On-going", referredBy: "Margarita G. Millan" },
      { code: "POB-R-002", name: "Herminia Q. Batnag", type: "Referral", patientType: "Senior", address: "Lot 8 Blk 4, Purok Pag asa", referredBy: "Bernardita T. Caduada", referDate: "2026-09-14", referredTo: "Davao Regional Medical Center", reason: "Severe hypertension (BP 180/110)", referralStatus: "Accepted" },
      { code: "POB-R-003", name: "Jeaneth A. Balbin", type: "Referral", patientType: "Mother", address: "Phase B Lot 12, Purok Pag asa", referredBy: "Prelin L. Veri\u00F1o", referDate: "2026-09-09", referredTo: "RHU Matanao", reason: "Anemia (Hb 8.2 g/dL)", referralStatus: "Rejected" },
    ]
  },
  pagibig: {
    name: "Pag ibig",
    households: 6,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-M-029", name: "Fe Corazon Lumibao", type: "Mother", address: "Blk 2 Lot 7, Purok Pag ibig", birthDate: "1990-01-28", lastVisitDate: "2026-10-01", nextVisitDate: "2026-12-01", weight: 70.5, bp: "110/70", pr: 80, temp: 36.7, ttDose: "TT 5", iron: false },
      { code: "POB-M-030", name: "Glenda Rose Villarico", type: "Mother", address: "Phase 3 Lot 3, Purok Pag ibig", birthDate: "1989-09-04", lastVisitDate: "2026-09-25", nextVisitDate: "2026-10-25", weight: 68.9, bp: "122/80", pr: 81, temp: 36.7, ttDose: "TT 5", iron: false },
      { code: "POB-M-031", name: "Annalee F. Delgado", type: "Mother", address: "Sitio 3 Blk B, Purok Pag ibig", birthDate: "2001-04-20", lastVisitDate: "2026-08-20", nextVisitDate: "2026-09-20", weight: 53.6, bp: "110/70", pr: 78, temp: 36.4, ttDose: "TT 1", iron: true },
      { code: "POB-M-032", name: "Imelda Rose Carumba", type: "Mother", address: "Lot 13 Blk 4, Purok Pag ibig", birthDate: "2000-03-15", lastVisitDate: "2026-08-25", nextVisitDate: "2026-09-25", weight: 54.3, bp: "108/68", pr: 74, temp: 36.4, ttDose: "TT 1", iron: true },
      { code: "POB-AB-005", name: "Grace L. Madrilejos", type: "AnimalBite", sex: "Female", age: 33, address: "Blk 6 Lot 8, Purok Pag ibig", contact: "0917-866-3207", biteDate: "2026-08-10", animal: "Cat", animalStatus: "Stray", animalVaccinated: false, category: "Category II", woundCare: "Cleaned & disinfected", rig: false, doses: ["D0", "D3", "D7", "D28"], nextPepDate: "2026-09-07", pepStatus: "Complete", referredBy: "Margarita G. Millan" },
      { code: "POB-C-022", name: "Mia Joy Castillo", type: "Child", sex: "Female", address: "Phase A Lot 5, Purok Pag ibig", birthDate: "2026-03-15", lastVisitDate: "2026-08-21", nextVisitDate: "2026-09-21", weight: 7.2, height: 65, temp: 36.7, rr: 32, muac: 13.5, motherGuardian: "Patricia Grace Ocampo", contact: "0917-335-9102", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV"] },
    ]
  },
  acacia: {
    name: "Acacia",
    households: 6,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-M-033", name: "Rowena Faith Daganta", type: "Mother", address: "Blk 3 Lot 4, Purok Acacia", birthDate: "1998-05-16", lastVisitDate: "2026-08-25", nextVisitDate: "2026-09-28", weight: 61.8, bp: "128/84", pr: 84, temp: 36.8, ttDose: "TT 4", iron: true },
      { code: "POB-M-034", name: "Noralyn Espina Cabig", type: "Mother", address: "Phase 3 Lot 7, Purok Acacia", birthDate: "1999-06-27", lastVisitDate: "2026-08-16", nextVisitDate: "2026-09-16", weight: 55.8, bp: "110/70", pr: 77, temp: 36.4, ttDose: "TT 1", iron: true },
      { code: "POB-AB-006", name: "Marco P. Habala", type: "AnimalBite", sex: "Male", age: 12, address: "Sitio 1 Blk A, Purok Acacia", contact: "0917-533-2290", biteDate: "2026-08-28", animal: "Cat", animalStatus: "Owned", animalVaccinated: true, category: "Category I", woundCare: "Cleaned & disinfected", rig: false, doses: ["D0", "D3", "D7"], nextPepDate: "2026-09-25", pepStatus: "On-going", referredBy: "Rosalie E. Villarin" },
      { code: "POB-AB-007", name: "Lito S. Alcantara", type: "AnimalBite", sex: "Male", age: 48, address: "Lot 14 Blk 2, Purok Acacia", contact: "0917-390-7765", biteDate: "2026-08-18", animal: "Dog", animalStatus: "Stray", animalVaccinated: false, category: "Category III", woundCare: "Washed with soap and water", rig: false, doses: ["D0", "D3"], nextPepDate: "2026-08-25", pepStatus: "Due", referredBy: "Rosevilla A. Siarez" },
      { code: "POB-R-004", name: "Roman T. Valdevieso", type: "Referral", patientType: "General", address: "Blk 7 Lot 4, Purok Acacia", referredBy: "Margarita G. Millan", referDate: "2026-09-16", referredTo: "Provincial Health Office \u2014 Digos", reason: "Animal bite exposure (Category III)", referralStatus: "Pending" },
      { code: "POB-C-023", name: "Adrian Kyle Tobias", type: "Child", sex: "Male", address: "Phase A Lot 7, Purok Acacia", birthDate: "2025-09-10", lastVisitDate: "2026-07-18", nextVisitDate: "2026-08-18", weight: 10.1, height: 78, temp: 36.8, rr: 29, muac: 14.6, motherGuardian: "Tereza Mae Ballesteros", contact: "0918-480-2273", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1"] },
    ]
  },
  pobmatanao: {
    name: "Pob Matanao",
    households: 6,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-AB-008", name: "Juanito D. Bautista", type: "AnimalBite", sex: "Male", age: 34, address: "Blk 1 Lot 8, Purok Pob Matanao", contact: "0917-482-1163", biteDate: "2026-09-02", animal: "Dog", animalStatus: "Stray", animalVaccinated: false, category: "Category III", woundCare: "Washed with soap and water", rig: true, doses: ["D0", "D3"], nextPepDate: "2026-09-09", pepStatus: "Due", referredBy: "Prelin L. Veri\u00F1o" },
      { code: "POB-AB-009", name: "David P. Manalo", type: "AnimalBite", sex: "Male", age: 41, address: "Phase 1 Lot 12, Purok Pob Matanao", contact: "0919-661-4472", biteDate: "2026-09-14", animal: "Dog", animalStatus: "Stray", animalVaccinated: false, category: "Category III", woundCare: "Cleaned & disinfected", rig: false, doses: ["D0"], nextPepDate: "2026-09-17", pepStatus: "On-going", referredBy: "Virginia A. Escorial" },
      { code: "POB-AB-010", name: "Analyn C. Robrigado", type: "AnimalBite", sex: "Female", age: 38, address: "Sitio 2 Blk D, Purok Pob Matanao", contact: "0918-776-9034", biteDate: "2026-09-01", animal: "Dog", animalStatus: "Stray", animalVaccinated: false, category: "Category III", woundCare: "Washed with soap and water", rig: false, doses: ["D0"], nextPepDate: "2026-09-04", pepStatus: "Referred", referredTo: "Municipal Health Office \u2014 Matanao (ABTC)", reasonForReferral: "Category III bite \u2014 requires RIG", referredBy: "Jessie A. Pia" },
      { code: "POB-R-005", name: "Carmela B. Nazareno", type: "Referral", patientType: "Child", address: "Lot 15 Blk 1, Purok Pob Matanao", referredBy: "Rosevilla A. Siarez", referDate: "2026-09-13", referredTo: "RHU Matanao", reason: "Severe acute malnutrition (MUAC 10.5cm)", referralStatus: "Accepted" },
      { code: "POB-C-024", name: "Noah David Ramos", type: "Child", sex: "Male", address: "Lot 3 Blk 2, Purok Pob Matanao", birthDate: "2024-11-08", lastVisitDate: "2026-11-10", nextVisitDate: "2026-12-10", weight: 13.2, height: 93, temp: 36.4, rr: 24, muac: 16.5, motherGuardian: "Lorelai Dawn Magno", contact: "0917-614-9320", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-025", name: "Reign Ashley Julian", type: "Child", sex: "Female", address: "Phase B Lot 2, Purok Pob Matanao", birthDate: "2025-04-22", lastVisitDate: "2026-09-22", nextVisitDate: "2026-10-22", weight: 11.6, height: 84, temp: 36.5, rr: 27, muac: 15.8, motherGuardian: "Yvonne Claire Enopia", contact: "0915-660-9814", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
    ]
  },
  malinawon: {
    name: "Malinawon",
    households: 6,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-AB-011", name: "Leonora Sombrado-Adora", type: "AnimalBite", sex: "Female", age: 27, address: "Blk 3 Lot 6, Purok Malinawon", contact: "0918-220-6981", biteDate: "2026-08-12", animal: "Cat", animalStatus: "Owned", animalVaccinated: true, category: "Category I", woundCare: "Cleaned & disinfected", rig: false, doses: ["D0", "D3", "D7", "D28"], nextPepDate: "2026-09-09", pepStatus: "Complete", referredBy: "Flora L. Tangoan" },
      { code: "POB-AB-012", name: "Clarissa D. Avellano", type: "AnimalBite", sex: "Female", age: 52, address: "Phase 2 Lot 9, Purok Malinawon", contact: "0917-290-5581", biteDate: "2026-08-05", animal: "Dog", animalStatus: "Owned", animalVaccinated: true, category: "Category II", woundCare: "Washed with soap and water", rig: false, doses: ["D0", "D3", "D7", "D28"], nextPepDate: "2026-09-02", pepStatus: "Complete", referredBy: "Virginia A. Escorial" },
      { code: "POB-R-006", name: "Fulgencio C. Arandia", type: "Referral", patientType: "Senior", address: "Sitio 3 Blk B, Purok Malinawon", referredBy: "Rosalie E. Villarin", referDate: "2026-09-12", referredTo: "Matanao District Hospital", reason: "Suspected stroke (facial droop)", referralStatus: "Pending" },
      { code: "POB-C-026", name: "Isabella Rose Villanueva", type: "Child", sex: "Female", address: "Blk 5 Lot 2, Purok Malinawon", birthDate: "2026-05-30", lastVisitDate: "2026-08-05", nextVisitDate: "2026-09-05", weight: 6.6, height: 61, temp: 36.8, rr: 33, muac: 13, motherGuardian: "Analiza Joy Soriano", contact: "0917-515-8840", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV"] },
      { code: "POB-C-027", name: "Kassy Ysabel Lim", type: "Child", sex: "Female", address: "Lot 4 Blk 1, Purok Malinawon", birthDate: "2025-01-25", lastVisitDate: "2026-09-15", nextVisitDate: "2026-10-15", weight: 12.2, height: 88, temp: 36.6, rr: 26, muac: 16, motherGuardian: "Edith Claveria Oliva", contact: "0918-209-4451", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-028", name: "Jethro Andrei Salas", type: "Child", sex: "Male", address: "Phase B Lot 5, Purok Malinawon", birthDate: "2026-05-11", lastVisitDate: "2026-08-29", nextVisitDate: "2026-09-29", weight: 6.9, height: 63, temp: 36.9, rr: 34, muac: 13.2, motherGuardian: "Genalyn V. Sindol", contact: "0917-813-5607", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV"] },
    ]
  },
  mahayahay: {
    name: "Mahayahay",
    households: 6,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-R-007", name: "Nathan A. Bernal", type: "Referral", patientType: "General", address: "Blk 2 Lot 3, Purok Mahayahay", referredBy: "Prelin L. Veri\u00F1o", referDate: "2026-09-14", referredTo: "RHU Matanao", reason: "Suspected dengue fever", referralStatus: "Pending" },
      { code: "POB-R-008", name: "Virgilio L. Esperanza", type: "Referral", patientType: "General", address: "Phase 3 Lot 1, Purok Mahayahay", referredBy: "Virginia A. Escorial", referDate: "2026-09-15", referredTo: "RHU Matanao", reason: "Dog bite \u2014 Category II (wound cleansing)", referralStatus: "Pending" },
      { code: "POB-R-009", name: "Merry Jane D. Beltran", type: "Referral", patientType: "Mother", address: "Sitio 1 Blk C, Purok Mahayahay", referredBy: "Jessie A. Pia", referDate: "2026-09-08", referredTo: "RHU Matanao", reason: "Preterm labor risk", referralStatus: "Completed" },
      { code: "POB-C-029", name: "Mikaela Bianca Arceo", type: "Child", sex: "Female", address: "Blk 5 Lot 4, Purok Mahayahay", birthDate: "2026-08-01", lastVisitDate: "2026-08-26", nextVisitDate: "2026-09-26", weight: 5.3, height: 55, temp: 36.9, rr: 37, muac: 12.5, motherGuardian: "Daisy May Tuyogon", contact: "0918-671-2049", vaccines: ["BCG", "OPV"] },
      { code: "POB-C-030", name: "Miles Adrian Natividad", type: "Child", sex: "Male", address: "Lot 5 Blk 2, Purok Mahayahay", birthDate: "2024-09-30", lastVisitDate: "2026-10-12", nextVisitDate: "2026-11-12", weight: 13.6, height: 95, temp: 36.5, rr: 25, muac: 16.6, motherGuardian: "Grace Ann Pelenio", contact: "0915-771-2083", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-031", name: "Bonnie Marie Alvarico", type: "Child", sex: "Female", address: "Phase B Lot 7, Purok Mahayahay", birthDate: "2025-03-19", lastVisitDate: "2026-10-15", nextVisitDate: "2026-11-15", weight: 12, height: 87, temp: 36.4, rr: 26, muac: 16, motherGuardian: "Ma. Kristine Pasco", contact: "0919-224-8736", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
    ]
  },
  santoninovillage: {
    name: "Santo Nino Village",
    households: 6,
    bhws: "Poblacion BHW Team",
    bhwCount: 1,
    records: [
      { code: "POB-R-010", name: "Rosemarie T. Vitug", type: "Referral", patientType: "Mother", address: "Blk 1 Lot 5, Purok Santo Nino Village", referredBy: "Flora L. Tangoan", referDate: "2026-09-10", referredTo: "Matanao District Hospital", reason: "High-risk pregnancy (hypertension, BP 150/95)", referralStatus: "Accepted" },
      { code: "POB-C-032", name: "Sofia Marie Reyes", type: "Child", sex: "Female", address: "Sitio 1 Blk A, Purok Santo Nino Village", birthDate: "2026-02-25", lastVisitDate: "2026-07-28", nextVisitDate: "2026-08-28", weight: 7.4, height: 67, temp: 36.8, rr: 31, muac: 13.6, motherGuardian: "Rosario Blanca Torres", contact: "0917-301-5587", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV"] },
      { code: "POB-C-033", name: "Ethan James Fernandez", type: "Child", sex: "Male", address: "Lot 9 Blk 3, Purok Santo Nino Village", birthDate: "2024-12-20", lastVisitDate: "2026-10-25", nextVisitDate: "2026-11-25", weight: 12.9, height: 91, temp: 36.5, rr: 25, muac: 16.1, motherGuardian: "Cristina Mae Navarro", contact: "0917-413-2210", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-C-034", name: "Prince Andrei Lachica", type: "Child", sex: "Male", address: "Blk 5 Lot 6, Purok Santo Nino Village", birthDate: "2026-06-18", lastVisitDate: "2026-08-30", nextVisitDate: "2026-08-30", weight: 6.1, height: 58, temp: 37, rr: 35, muac: 12.8, motherGuardian: "Liza Marie Bonganciso", contact: "0915-284-7713", vaccines: ["BCG", "OPV", "IPV"] },
      { code: "POB-C-035", name: "Precious Gail Mier", type: "Child", sex: "Female", address: "Lot 6 Blk 1, Purok Santo Nino Village", birthDate: "2025-04-14", lastVisitDate: "2026-08-28", nextVisitDate: "2026-09-28", weight: 11.8, height: 85, temp: 36.7, rr: 27, muac: 15.9, motherGuardian: "Sheryl Mae Quinones", contact: "0919-336-8904", vaccines: ["BCG", "OPV", "IPV", "PENTA", "PCV", "MCV1", "MCV2"] },
      { code: "POB-M-035", name: "Patricia Grace Ocampo", type: "Mother", address: "Phase A Lot 9, Purok Santo Nino Village", birthDate: "1992-08-19", lastVisitDate: "2026-07-12", nextVisitDate: "2026-08-12", weight: 65.2, bp: "120/80", pr: 81, temp: 36.6, ttDose: "TT 3", iron: true },
    ]
  }
};

// PEP (POST-EXPOSURE RABIES PROPHYLAXIS) DATES PER DOH ABRS
const PEP_DOSES = ['D0', 'D3', 'D7', 'D28'];

// COMPUTE PEP STATUS FROM THE DOSES ADMINISTERED + NEXT SCHEDULED DOSE
function computePepStatus(rec) {
  if (!rec) return 'On-going';
  if (Array.isArray(rec.doses) && rec.doses.length >= PEP_DOSES.length) return 'Complete';
  if (rec.referredTo) return 'Referred';
  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  const next = rec.nextPepDate ? new Date(rec.nextPepDate) : null;
  if (next) {
    const nextDay = new Date(next.getFullYear(), next.getMonth(), next.getDate());
    if (nextDay < today) return 'Due';
  }
  return 'On-going';
}

// ALL ANIMAL BITE RECORDS FLATTENED (decorated with purok + dynamic PEP status)
function getAnimalBiteRecords() {
  const list = [];
  Object.keys(purokData).forEach(key => {
    const purok = purokData[key];
    (purok.records || []).forEach(rec => {
      if (rec.type === 'AnimalBite') {
        list.push({ ...rec, purok: purok.name, purokKey: key, pepStatus: computePepStatus(rec) });
      }
    });
  });
  return list;
}

// ALL REFERRAL RECORDS FLATTENED (decorated with purok)
function getReferralRecords() {
  const list = [];
  Object.keys(purokData).forEach(key => {
    const purok = purokData[key];
    (purok.records || []).forEach(rec => {
      if (rec.type === 'Referral') {
        list.push({ ...rec, purok: purok.name, purokKey: key });
      }
    });
  });
  return list;
}

// GET ALL PUROK RECORDS FLATTENED (for analytics)
function getAllPurokRecords() {
  const allRecords = [];
  Object.keys(purokData).forEach(key => {
    const purok = purokData[key];
    purok.records.forEach(rec => {
      rec.status = computeStatus(rec.nextVisitDate, rec.lastVisitDate);
      allRecords.push({ ...rec, purok: purok.name, purokKey: key });
    });
  });
  return allRecords;
}