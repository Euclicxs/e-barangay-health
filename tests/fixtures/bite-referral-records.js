function createBiteReferralFixtures() {
  const bite = (code, name, category, pepStatus) => ({
    code,
    name,
    type: 'AnimalBite',
    age: 30,
    sex: 'Female',
    address: 'Test address',
    biteDate: '2025-01-15',
    animal: 'Dog',
    animalStatus: 'Stray',
    category,
    pepStatus,
    rig: false,
    doses: [],
    nextPepDate: null,
    referredTo: 'Test ABTC',
  });
  const referral = (code, name, status) => ({
    code,
    name,
    type: 'Referral',
    patientType: 'General',
    referredBy: 'Test BHW',
    referDate: '2025-01-15',
    referredTo: 'Test RHU',
    reason: 'Test referral reason',
    referralStatus: status,
  });

  return {
    panaghiusa: {
      id: 1,
      name: 'Panaghiusa',
      households: 0,
      bhwCount: 0,
      records: [
        bite('POB-AB-010', 'Bernal Test Patient', 'Category III', 'Due'),
        referral('POB-R-005', 'Referral Test Patient', 'Pending'),
      ],
    },
    malinawon: {
      id: 2,
      name: 'Maliwanon',
      households: 0,
      bhwCount: 0,
      records: [
        bite('POB-AB-012', 'Maliwanon Test Patient', 'Category II', 'Complete'),
        referral('POB-R-006', 'Maliwanon Referral Patient', 'Received'),
      ],
    },
    santoninovillage: {
      id: 3,
      name: 'Santo Niño Village',
      households: 0,
      bhwCount: 0,
      records: [
        bite('POB-AB-013', 'Santo Niño Test Patient', 'Category I', 'Due'),
        referral('POB-R-007', 'Santo Niño Referral Patient', 'Completed'),
      ],
    },
  };
}

module.exports = { createBiteReferralFixtures };
