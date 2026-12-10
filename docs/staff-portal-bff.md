# P1 staff portal backend and BFF contract

See the [staff email invitation contract](staff-invitation-email.md) for the supervisor send and resend endpoints.

The pilot uses the existing canonical School and Foundation IDs. Drafts start empty with status `unreviewed`. The registry contributes read-only identity and links. Six new tables record sessions, assignments, invitations, current drafts, revision events, and invitation/assignment audit events. The migration has no registry backfill. Public directory policy and `strict-v1` routes are inherited from P0.

## Session and transport

- All Laravel endpoints below use the prefix `/api/staff`. Run them over HTTPS. The same-origin Next.js BFF supplies a server-only `X-Staff-BFF-Key` on every upstream call. Configure `STAFF_BFF_KEY` with at least 32 characters of cryptographically random material and `STAFF_PORTAL_ORIGIN` with the exact HTTPS FE origin without a trailing slash. Missing configuration disables the API.
- The BFF checks the browser's exact Origin and its own CSRF token on every unsafe request, including login and acceptance. Use an anonymous browser CSRF handshake bound to a short-lived BFF cookie before login. Forward the validated Origin and `X-Staff-CSRF` to Laravel. For guest writes the BFF obtains the upstream CSRF challenge from `GET /csrf` and keeps it server-side. Laravel also validates its own Origin and CSRF checks. Unsafe requests require `Content-Type: application/json`.
- `POST /session` accepts `email` and `password`. It returns `201` with `token`, `csrf`, `expires_at`, and a minimal `user` with `audience` set to `staff` or `supervisor`. New and existing account invitation acceptance returns the same fields plus `membership_id`. These bodies are server-to-server. The BFF must construct its own safe browser response and never forward the Laravel token or CSRF secret.
- Store the upstream bearer and CSRF credential in a protected BFF server-side session keyed by an opaque browser cookie. Use a host-only `__Host-` cookie with `Secure; HttpOnly; SameSite=Lax; Path=/`, no Domain, and at most the backend's 30-minute lifetime. Rotate the browser session handle on login and acceptance. Never forward Filament cookies. Clear the BFF state on logout or an upstream `401`. Send `Authorization: Bearer <token>` for authenticated upstream calls and `X-Staff-CSRF: <session csrf>` on writes. `DELETE /session` with an empty JSON object revokes that backend session and returns `204`.
- Retain `Cache-Control: no-store, private` at the BFF and render portal routes dynamically. Redact Authorization, cookies, BFF/CSRF headers, login and invitation request bodies, private drafts, and session response bodies in logs, traces and analytics. Set a body limit at the BFF. Apply browser-level rate limits in addition to Laravel's upstream IP and email/token limits. The shared service key stays off client bundles, `NEXT_PUBLIC_*` variables and URLs.

## Staff endpoints

| Endpoint | Contract |
| --- | --- |
| `GET /me/scopes` | Returns `audience` and active `scopes[]` with identity, role and draft status. Supervisors use the separate monitoring endpoints. |
| `GET /scopes/{kind}/{id}/profile` and `/preview` | Returns read-only canonical identity, `draft`, `version`, `status`, `feedback`, `updated_at`, `missing_for_submit` and `read_only`. Preview leads to no public URL. |
| `PATCH /scopes/{kind}/{id}/draft` | Provide the quoted numeric `If-Match` from the last `ETag`, initially `"0"`. Omitted fields stay unchanged. Nullable fields can be cleared. Lists are replaced as a unit. |
| `POST /scopes/{kind}/{id}/submit` | Send an empty JSON object, current `If-Match`, and an `Idempotency-Key` of 16–80 ASCII letters, digits, hyphens or underscores. Retry a lost response with the same key and version. Returns the frozen submission event and its ETag. |
| `GET /scopes/{kind}/{id}/revisions` | Returns paginated submission and review events. Feedback is available to current members of the scope. |
| `GET /scopes/foundation/{id}/schools/statuses` | Paginated ID, label and status of linked schools. Contact, draft, and edit rights require a separate assignment. |

Kinds are `school` and `foundation`. Status is `unreviewed`, `draft`, `submitted`, `needs_changes`, or `approved`. Staff can continue an incomplete draft. Submission requires an address, a phone or email, and a description. A submission is frozen. A `needs_changes` review unlocks editing and the prior submitted snapshot remains in history. `approved` locks the private revision for this pilot.

Editable sections are `contact` (address, city, province, postal_code, latitude, longitude, phone, email, website), `about` (description, programs), and `facilities` (items). Arrays contain bounded plain-text strings. Website URLs must be HTTPS. Treat text as plain text in FE templates. Canonical IDs, codes, NPSN, relationships, bank/DAPO fields, and publication settings are outside the write contract. Media metadata and upload are follow-up work.

Handle `401` by clearing the session, `403` as a capability failure, `404` as scope/invitation unavailable, `409` as a workflow conflict, `412` by reloading the current version and offering a comparison, `419` by refreshing CSRF, `422` as field validation, `428` by retrieving the ETag, and `429` using Retry-After. Keep unsaved private text in tab memory during network errors.

## Supervisor and manual delivery

Aga and Benito sign in with their existing email/password and active panel roles. The API rechecks current roles and assignments. It never promotes a staff account into Filament.

- `GET /supervisor/summary` counts statuses per kind. `GET /supervisor/statuses?kind=school&status=submitted` gives the pending queue. Kind may be `foundation`. Omitting status returns all institutions for that kind.
- `GET /supervisor/scopes/{kind}/{id}/preview` is read-only and supports training preparation. `POST /supervisor/scopes/{kind}/{id}/review` requires the submitted version in `If-Match` and accepts a `decision` of `needs_changes` or `approved` plus plain-text `feedback`. The review cannot edit staff draft content or publish it.
- Use Filament **Petugas & Undangan** or `POST /supervisor/invitations` to prepare an invitation. The API accepts `kind`, canonical institution `id`, `name`, `email`, and optional matching `role` (`school_admin` or `foundation_admin`). The response contains a pending ID without a delivery code. Use `GET /supervisor/invitations` to list records, `DELETE /supervisor/invitations/{uuid}` to revoke a pending invite, and `GET /supervisor/memberships?kind=school&id=...` or `DELETE /supervisor/memberships/{id}` to inspect or revoke assignments.
- After separate pilot approval, verify the recipient and institution scope through an authorized channel. An authorized operator uses a private, unrecorded interactive terminal on the exact target and runs `php artisan staff:issue-invitation <pending-uuid> --actor=<authorized-user-id>`. The command refuses noninteractive use and shows the code once after confirmation. Hand it directly to the verified recipient over the approved private channel. Never copy it into tickets, chat, telemetry, shell arguments or HTTP URLs. Reissuing the same pending UUID invalidates the old code. Codes expire in 30 minutes and acceptance is atomic. Filament and the supervisor API do not return codes.
- `POST /invitations/accept` takes `token` in the JSON body. A new account also provides `password` and `password_confirmation` and signs out of any existing portal session first. Existing-account invitations require that exact user's portal bearer and CSRF, with no password fields. If the address became registered after preparation, revoke and prepare a new invitation for the confirmed account. Manual handoff never verifies email automatically. Configure `STAFF_EXCLUDED_USER_IDS` to exclude the retained DEV trial account and any other reserved IDs before enabling the portal.

## Pilot gate and integration order

Review against P0 Draft PR #14 at `59e8b71c925ff452da9cca3c9d20560aa56984de`. Preserve its strict publication and TLS behavior as the parent. Integrate P0 first and retarget this stacked PR to a base containing that reviewed P0 revision. Coordinate the real FE BFF implementation before pilot authorization.

Before a DEV pilot, obtain Aga's explicit authorization for the additive migration, exact backend and protected frontend revisions, configuration of the DEV-only BFF secret/origin and excluded IDs, and one identified School plus one LPK assignment. Verify registry counts and public strict-v1 before and after, then run owner UAT with separate accounts and confirm revocation. The migration, manual command and BFF cookie/CSRF implementation require pilot-environment acceptance. SMTP, media, publication, and post-approval editing are outside the pilot.
