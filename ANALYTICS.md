# Analytics Data and Chart Definitions

## Data source

Analytics are generated from MariaDB through dedicated `/analytics/*` API endpoints. The frontend does not create live chart values. Purok and date filters are enforced by server-side queries.

## KPI definitions

- Total patients: active, non-deleted patient records in scope.
- Total children: active child records in scope.
- Total maternal records: active maternal records in scope.
- Total immunization records: immunization rows linked to active children in scope.
- Total BP records: BP readings linked to active patients in scope.
- Total animal-bite cases: active cases in scope.
- Total referrals: active referrals in scope.
- Overdue records: scheduled immunizations past their date, maternal follow-ups past their date, bite PEP follow-ups past their date, and pending referrals.

## Purok distribution

- Patients by Purok: vertical bar. It answers where the registered patient population is concentrated.
- Overdue records by Purok: horizontal/bar ranking. It highlights operational follow-up workload.
- Purok activity: uses maternal, child, BP, bite, and referral counts only as compatible count comparisons.

## Immunization

- Status: completed when administered, due on the scheduled date, overdue before the scheduled date, scheduled for future dates.
- Activity over time: number of immunization records with `administered_date` grouped by YYYY-MM.
- Coverage denominator: distinct children in the selected Purok scope.
- Coverage numerator: distinct children with at least one administered immunization record.
- Coverage formula: completed children / eligible children * 100.

## Maternal monitoring

- Prenatal activity: count of prenatal visits grouped by visit month.
- Monitoring status is operational: completed, due, overdue, or scheduled from maternal status and `next_visit_date`.
- Purok coverage numerator: maternal records with at least one prenatal visit.
- Purok coverage denominator: maternal records in the Purok.
- Coverage formula: monitored maternal records / maternal records * 100.

## Blood pressure

The system does not diagnose disease. Values at systolic 140 or above or diastolic 90 or above are labeled `"requires monitoring"` by a rule-based monitoring indicator.

- Monthly chart: BP records grouped by reading month.
- Purok chart: BP record count by Purok.
- Attention chart: reading count at or above the monitoring rule.

## Animal bites and referrals

- Bite trends: cases by `bite_date` month.
- Purok chart: active bite-case count by Purok.
- Referral distribution: referrals grouped by stored referral status.
- PEP status: completed, due, overdue, or pending based on case status and `next_pep_date`.

## BHW workload

Workload score is:

`overdue child follow-ups + overdue maternal follow-ups + pending referrals`

It excludes completed historical records and is not a clinical workload measure.

## Prescriptive rules

Rules are explainable and operational:

- Immunization overdue count of 5 or more: prioritize immunization follow-up.
- Maternal overdue count of 3 or more: schedule maternal follow-up visits.
- One or more pending referrals: review and follow up.
- A BHW workload score of at least 10 and more than 1.5 times the BHW average: review workload distribution.

## Filters

- All time
- Current month
- Previous month
- Current quarter
- Current year
- Custom date range
- All Puroks or an individually selected Purok

BHW users receive only Puroks assigned in `bhw_puroks`.

## API endpoints

- `GET /analytics/overview`
- `GET /analytics/puroks`
- `GET /analytics/immunization`
- `GET /analytics/maternal`
- `GET /analytics/blood-pressure`
- `GET /analytics/animal-bite`
- `GET /analytics/bhw-workload`
- `GET /analytics/prescriptive`

## Export

The reports page supports browser print and existing CSV report exports. PDF and Excel downloads are not claimed or implemented.
