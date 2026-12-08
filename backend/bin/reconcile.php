<?php
declare(strict_types=1);

/**
 * Database integrity and Purok/BHW coverage verification.
 * It uses live counts and never expects fixed/demo row totals.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = Database::pdo();
$unassignedPuroks = (int) $pdo->query(
    "SELECT COUNT(*) FROM puroks p
     WHERE p.status='active'
       AND NOT EXISTS (
         SELECT 1 FROM bhw_puroks bp
         JOIN users u ON u.id=bp.bhw_id
         WHERE bp.purok_id=p.id AND u.deleted_at IS NULL AND u.status='active'
       )"
)->fetchColumn();
$invalidBhwReferences = (int) $pdo->query(
    'SELECT COUNT(*) FROM bhw_puroks bp
     LEFT JOIN users u ON u.id=bp.bhw_id
     LEFT JOIN puroks p ON p.id=bp.purok_id
     WHERE u.id IS NULL OR p.id IS NULL'
)->fetchColumn();
$duplicateAssignments = (int) $pdo->query(
    'SELECT COUNT(*) FROM (
       SELECT bhw_id,purok_id FROM bhw_puroks GROUP BY bhw_id,purok_id HAVING COUNT(*)>1
     ) duplicates'
)->fetchColumn();
$guardianMismatch = (int) $pdo->query(
    'SELECT COUNT(*) FROM children c
     JOIN patients cp ON cp.id = c.patient_id
     JOIN patients gp ON gp.id = c.guardian_patient_id
     WHERE c.purok_id <> gp.purok_id'
)->fetchColumn();
$negativeLots = (int) $pdo->query('SELECT COUNT(*) FROM inventory_lots WHERE on_hand_units < 0')->fetchColumn();

printf("Unassigned active Puroks: %d\n", $unassignedPuroks);
printf("Invalid BHW/Purok references: %d\n", $invalidBhwReferences);
printf("Duplicate BHW/Purok assignments: %d\n", $duplicateAssignments);
printf("Child/guardian Purok mismatches: %d\n", $guardianMismatch);
printf("Negative vaccine/medicine lots: %d\n", $negativeLots);

exit(($unassignedPuroks || $invalidBhwReferences || $duplicateAssignments || $negativeLots) ? 1 : 0);
