# Follow-Up and Field Monitoring

## Unified queue

`GET /follow-ups/queue` combines database-derived attention items for:

- maternal prenatal visits that are due today, overdue, or upcoming
- scheduled immunizations that are due today, overdue, or upcoming
- blood-pressure readings at or above the configured monitoring rule (140 systolic or 90 diastolic)
- animal-bite cases with pending PEP/follow-up
- referrals in Created or Pending state

No queue item is hardcoded. It includes patient, Purok, category, reason, due date, status, priority, and assigned BHW.

## Priorities

- High: overdue, due today, BP monitoring indication, or pending referral
- Medium: upcoming or pending PEP/follow-up
- Low: remaining scheduled items

## Purok visit masterlist

The BHW dashboard allows Purok and visit-date selection, generates the matching queue, prints the list, and records completed follow-up activity.

## Persistent follow-up records

`POST /follow-ups/records` stores:

- patient
- Purok
- BHW
- category
- source entity
- reason
- follow-up date
- action taken
- outcome
- notes
- status

The UI marks completed only after the server confirms persistence. History is available through `GET /follow-ups/records`.

## Dashboard summary

- Due today
- Overdue
- Upcoming
- Pending referrals
- Completed follow-ups

Counts come from the scoped database queue and `follow_up_records`.

This system records operational attention. It does not diagnose conditions or prescribe treatment.
