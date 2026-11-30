# P0 DEV release and rollback runbook

**P0 DEV release remains BLOCKED.** A strict-TLS guard must pass the separate Railway DEV acceptance gate before the P0 release window. Execute the P0 window only after Sparky reviews the evidence and Aga gives explicit **GO RELEASE P0 DEV**. Scope is Railway `development` and the approved FE DEV deployment. [Publication decision](https://github.com/AeryIce/empk-be/pull/14#issuecomment-7184135590)

## Verified evidence

| Item | Evidence |
| --- | --- |
| Railway target | `reliable-luck` project `77e47620-6ea9-4cbf-9882-2bb572bc697c`, `development` environment `69ac85c2-4427-4e36-a403-10ad1d07536e`, `empk-be` service `86562782-e249-40ee-9ddc-f2e726ae100a`, and `Postgres` service `e56b03de-ac5b-4410-80a6-5e0b80c3816a`. The public DEV origin is `https://empk-be-development.up.railway.app`. |
| Current guard using `prefer` | Deployment `85cb0072-58e1-4e02-ad71-575b14bd7f2a` was last verified active and `SUCCESS`, with rollback and redeploy available. Its configuration snapshot is `f04513cd-dcf1-4b31-8ccb-f072a9a21497`. Its source is PR #15 `58a396288a380353ce002eca72d3e8eef6723876`, and its retained source archive SHA-256 is `8efe1ab4319e34fc37bbde2670199b92d800578c0cd24008fbc068994fcdf309`. This is the baseline for strict-guard acceptance. [Guard deployment evidence](https://github.com/AeryIce/empk-be/pull/15#issuecomment-7240163838) |
| Direct-origin containment | The live guard returned `503` with `Cache-Control: no-store, private` for both directory lists and details, including HEAD and conditional requests. Health, Filament entry, activation and news checks returned `200`. [Guard smoke procedure](https://github.com/AeryIce/empk-be/blob/58a396288a380353ce002eca72d3e8eef6723876/docs/dev-directory-recovery.md) |
| Human UAT on the current guard | Aga / SuperModerator **PASS** for login, School/LPK registry reads and System Status. Benito / SuperAdmin **PASS** for login, School/LPK registry reads and the diagnostics widget correctly hidden. Repeat read-only UAT on the strict guard and on P0 when each is separately authorized. [Human UAT checkpoint](https://github.com/AeryIce/empk-be/pull/15#issuecomment-7267736831) |
| Strict-TLS guard candidate | PR #16 `5350f389e14e6ce9d6bd67cb7df5ada9bf06bc47` passed source review and isolated PHP 8.3/PostgreSQL 17 CI. Railway DEV acceptance is pending. [Guard review](https://github.com/AeryIce/empk-be/pull/16#pullrequestreview-6108432678) · [Guard CI](https://github.com/AeryIce/empk-be/actions/runs/46375139699) |
| Strict-TLS BE P0 candidate | PR #14 `2012a0128a8dc3639b5a9dce2aa83cd31e29e895` is the pinned implementation revision. Its isolated Docker build, PostgreSQL TLS fixtures, full PHP 8.3 regression suite and HTTP smoke passed. The documentation commit records this pin without changing the tested runtime source. [BE CI](https://github.com/AeryIce/empk-be/actions/runs/46376428551) |
| FE P0 candidate | PR #32 `f588943db3a77c6479861da8287855d350db78cc` passed its isolated build, HTTP smoke and paired BE publication contract tests. [FE CI](https://github.com/AeryIce/empk-fe/actions/runs/45795734088) |
| DEV database binding and TLS | Verified metadata matched the app's database name, host and port to the DEV Postgres TCP proxy. The reviewed binding used individual `DB_*` values with an empty `DB_URL`. On the current guard, Laravel PDO reported `ssl=true`, `TLSv1.3`, and `read_only=true` from its own `pg_stat_ssl` row. The current guard still permits plaintext fallback through `sslmode=prefer`. |

The live evidence covers the current guard. Isolated CI covers the two strict source revisions. Strict-guard live acceptance, native rollback, restored-variable parity, the current registry fingerprint, cache purge across DEV aliases and previews, and P0 traffic cutover still require release-specific evidence.

## Verify TLS on the effective application connection

The pinned strict guard and P0 revisions require PostgreSQL TLS with `sslmode=require`. The `pgsql` definition omits `DB_URL`, and startup rejects a populated `DB_URL` when PostgreSQL is the default connection. Set the connection through individual `DB_*` fields. The preflight must also exclude stale cached configuration and confirm that the resolved Laravel connection uses `require`. That mode refuses plaintext fallback. Hostname verification remains a separate `verify-full` design. [PostgreSQL SSL modes](https://www.postgresql.org/docs/17/libpq-ssl.html)

1. From an authorized operator path into the running DEV BE container, confirm the project, environment, service and deployment IDs before opening the connection. Privately match the resolved Laravel driver, endpoint and effective `sslmode=require` with the verified DEV Postgres service. Check for pooled or split read/write paths and verify each applicable path. Keep connection details out of output.
2. Use the same Laravel PDO connection for the entire probe. Start a read-only transaction, read only the current session's row from `pg_stat_ssl`, and close the transaction. Record the deployment ID, time, effective mode, read-only result, TLS boolean and protocol. [PostgreSQL session SSL statistics](https://www.postgresql.org/docs/17/monitoring-stats.html#MONITORING-PG-STAT-SSL-VIEW)

   ~~~sql
   BEGIN TRANSACTION READ ONLY;
   SELECT ssl, version AS tls_protocol,
          current_setting('transaction_read_only') = 'on' AS read_only
   FROM pg_catalog.pg_stat_ssl
   WHERE pid = pg_backend_pid();
   ROLLBACK;
   ~~~

3. Stop if identity or binding differs, the effective mode differs from `require`, the application session cannot be verified, or its SSL flag is false. A local `railway run` or direct `psql` session serves as a control only. Repeat the in-container check on the strict guard, P0, and after an authorized rollback.

## Separate strict-guard DEV acceptance gate

Aga must issue **GO STRICT GUARD DEV** for the pinned PR #16 artifact before any guard deployment. The isolated CI result and the current guard's UAT are evidence for planning. Live acceptance applies to the new deployment only after these checks pass.

1. Confirm the exact DEV target, current deployment, retained recovery archive and authorized stop or recovery path. Check the current DEV `DB_CONNECTION=pgsql`, individual `DB_*` binding, empty `DB_URL`, absence of a stale configuration cache, and private `APP_KEY` and session compatibility.
2. Under that separate authorization, cut over only the pinned strict guard. Record the deployed source SHA, deployment ID, artifact hash and configuration snapshot. Verify the direct origin and DEV aliases return `503` with `no-store, private` for directory lists and details, including HEAD and conditional requests. Check health, a DB-backed read, Filament login and activation, and the same-PDO TLS evidence above.
3. Obtain fresh read-only UAT from Aga and Benito, including the diagnostics visibility rules. Confirm the exact accepted strict deployment is eligible and compatible for rollback, and retain its verified re-upload artifact. Record that deployment ID as the P0 rollback target. Stop on a failed or missing check. Reverting to the original `prefer` guard during this acceptance stage requires its own approved recovery trigger and leaves P0 blocked.

## Release preflight

- [ ] **Scope and approvals.** Confirm strict-guard DEV acceptance is PASS. Record its rollback deployment ID, the pinned FE and strict BE P0 artifacts, current deployment IDs, DEV aliases, operators, release window, abort conditions and authorized rollback trigger. Execute only after Aga gives the separate P0 release authorization.
- [ ] **Guard and rollback configuration.** Recheck that the accepted strict guard is active, directly fail-closed and eligible for rollback under current Railway retention. Verify the retained archive hash and embedded Git commit. Compare the guard deployment snapshot, current effective runtime and planned P0 settings privately. Record match or mismatch only for the DEV database/role/SSL binding, `APP_KEY` and cookie/session settings, including driver, name, domain, secure and SameSite. Confirm empty `DB_URL`, effective `sslmode=require`, PHP/PostgreSQL compatibility, start command, router, port, pre-deploy hooks and health check. Keep credentials, secret fingerprints, cookies and tokens out of evidence. Railway rollback can restore the image and deployment variables together. Stop on unexpected drift. [Railway rollback and retention](https://docs.railway.com/deployments/deployment-actions)
- [ ] **Prevent unintended deployment.** The service tracks `AeryIce/empk-be:dev`, whose pre-P0 revision `1a503a2984fbf46210e55f94ae750372079f3dff` serves legacy directory data. Confirm the release mechanism cannot replace the guard before FE passes. Check branch triggers, pending deploys and staged changes. The old staged marker had zero changes at review. Leave it alone and stop for any unexpected pending change or competing rollout. A tracking/configuration change requires separate authorization.
- [ ] **Health and traffic.** The guard's live service has no HTTP startup health check configured. Agree on the approved cutover method and failure response before the window. Validate readiness and how traffic switches, then check `/up` and `/healthz` plus a DB-backed read and Filament. An HTTP startup probe alone covers only its endpoint. Stop if safe cutover or immediate containment cannot be established. [Railway startup health checks](https://docs.railway.com/deployments/healthchecks)
- [ ] **Registry integrity.** The last approved baseline is **487 schools and 70 LPK**. From the verified DEV database, capture fresh counts, publication eligibility, and a deterministic private fingerprint over all School/LPK record values, IDs and relationships, sorted by stable keys in a read-only snapshot. Record the algorithm and a match result alongside aggregate counts. School eligibility requires the publication flag, verified status, verifier and verification timestamp. P0 holds LPK publication regardless of active status. Stop on drift or nonzero eligibility and refer it for review. Use the same method after cutover and recovery. The release includes no migration, seeder, backfill, synchronization or flag update.
- [ ] **Cache and reachability.** Inventory direct BE and FE DEV hostnames, aliases, old preview URLs, CDN/proxy caches, Next.js responses, sitemap, legacy assets and browser cache. Approve which DEV paths can be purged or isolated and who can do it. Record one previously exposed School slug and one LPK slug and any old validators privately. Header changes apply to new responses while old cache objects need separate invalidation or isolation.

## Authorized FE-first, BE-second window

1. **FE first, with the accepted strict guard still active.** Deploy the approved fail-closed FE DEV build and verify its SHA and DEV BE binding. With guard `503` responses, require a closed or unavailable directory without demo fallback. Check legacy details, Favorites, home, Jakarta, Tanya MPK, sitemap and old static/preview URLs. Confirm the guard still protects the Railway origin and DEV BE aliases. If FE fails, stop before replacing the guard. [FE DEV release checks](https://github.com/AeryIce/empk-fe/blob/f588943db3a77c6479861da8287855d350db78cc/docs/public-directory-dev-release.md)
2. **BE second after FE passes.** Deploy the pinned strict BE P0 artifact in the same controlled window. Verify its source, service identity, health, effective `sslmode=require` and current-session TLS. Run the following checks directly at the Railway origin and every DEV BE alias. Repeat through the FE DEV alias where applicable.

   | Probe | Required result |
   | --- | --- |
   | `GET /api/schools` and `GET /api/foundations` | `200`, JSON `[]`, `X-EMPK-Publication: strict-v1`, and `Cache-Control` containing `no-store`. |
   | `GET` known legacy and unknown School/LPK slugs | `404`, `no-store`, and no profile data. |
   | HEAD, original and cache-busted GET, and old conditional validators | Preserve the expected `200` or `404` and `no-store`. HEAD has an empty body. A stale payload or `304` stops cutover. |
   | `/up`, `/healthz`, news, Filament login and activation | `200` on the supported endpoints. Run a separate read-only database and role check. |

3. **Verify cache and data.** Run only the approved DEV purge or preview isolation actions. Repeat original URL probes as well as cache-busters from a clean client and a client with cached history. Inspect `Age` and cache-hit headers when present and verify response content, including FE-derived pages and sitemap. Compare the registry fingerprint. Aga and Benito repeat fresh-session read-only role checks on P0. Verify Benito's diagnostics, delete, bulk delete, DAPO sync, and restricted fields or actions are unavailable. Use isolated tests as evidence for denied mutations and action replay.
4. **Stop on any deviation.** Identity, TLS, runtime provenance, health, authorization, stale cache, public contract or registry drift stops the window. Escalate to Aga and use the approved recovery trigger.

## Authorized recovery

- **FE failure before BE cutover.** Leave the accepted strict guard serving DEV. Use the approved fail-closed FE build or a maintenance page and repeat FE and guard probes.
- **BE failure or public data exposure.** Keep FE fail-closed. In Railway `reliable-luck / development / empk-be`, select only the deployment ID recorded by the strict-guard acceptance gate. Match it against PR #16 source `5350f389e14e6ce9d6bd67cb7df5ada9bf06bc47` and recheck snapshot compatibility. If the image is no longer selectable, use the retained strict-guard archive under the separately authorized re-upload procedure. Stop and escalate to Aga if neither path is safe. The original `prefer` guard and the earlier unguarded deployment are ineligible for P0 rollback.
- **FE failure after BE cutover.** Keep P0's BE publication protection in place and use the approved fail-closed FE build or maintenance page. Legacy FE builds with demo fallback are ineligible for recovery.
- **Authorization while recovered.** The guard restores the earlier, broader Filament authorization behavior. Restrict operational use to internal reads while it is active. Keep P0's tighter mutation controls as a requirement for resuming normal P0 operations.
- **Verify recovery.** Record the resulting deployment ID and source. Repeat guard `503` and `no-store` checks on origin and aliases, health checks, authorized cache checks, fresh-session access checks, TLS and the registry fingerprint. A service rollback uses the existing DEV database. Schema rollback and database restore are outside this release and require separate authorization.

P0 serves canonical School fields only after explicit verification and publication approval. Keep publication flags and approved canonical records fixed during release. Independent LPK publication, immutable public snapshots and staff assignments remain P1 work.
