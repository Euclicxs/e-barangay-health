# Closed-Loop Animal-Bite Referrals

## Workflow

1. A BHW creates an animal-bite case and referral.
2. The system generates a unique referral ID and 64-character QR token.
3. The printed slip contains only the secure token in QR payload form, prefixed with `EBH-REF:`. It does not embed patient name, diagnosis, address, or other medical details.
4. A receiving-facility or administrator user verifies the token.
5. The receiving facility marks the referral Received.
6. A BHW marks it Under Follow-up.
7. PEP doses and bite follow-up information are recorded through the bite-case endpoints.
8. A BHW marks the referral Completed. Rejection or cancellation terminates the workflow.

## State machine

- Created
- Pending
- Received
- Under Follow-up
- Completed
- Rejected
- Cancelled

Allowed transitions:

- Created/Pending -> Received, Rejected, Cancelled
- Received -> Under Follow-up, Completed, Rejected, Cancelled
- Under Follow-up -> Completed, Rejected, Cancelled
- Completed, Rejected, Cancelled -> terminal

`Accepted` is treated as a legacy alias for `Received`. Existing pending referrals remain supported.

## Authorization

- BHW users can create referrals and perform BHW follow-up/completion.
- Only receiving-facility users or admins can receive/verify referrals.
- Receiving-facility users are limited to referrals whose `facility` matches `receiving_facility`.
- Receiving-facility users cannot complete, reject, or cancel referrals.
- Admin users have oversight and lifecycle permissions.

## API

- `GET /referrals/verify/{64-character-token}`
- `POST /referrals/{id}/receive`
- `POST /referrals/{id}/follow-up`
- `POST /referrals/{id}/complete`
- `POST /referrals/{id}/reject`
- `POST /referrals/{id}/cancel`

The existing referral CRUD endpoints remain available with Purok and role enforcement.

## Audit

The audit trail records referral creation, QR verification, status transitions, receiving user, timestamps, and relevant before/after values.

## External integration

This workflow is internal to e-Barangay Health. No external government health-system API or interoperability claim is made.
