# P0 DEV release and rollback runbook

**P0 DEV release remains BLOCKED.** The recovery guard and its human UAT have passed. Execute this runbook only after Sparky reviews the preflight evidence and Aga gives explicit **GO RELEASE P0 DEV**. Scope is Railway `development` and the approved FE DEV deployment. [Publication decision](https://github.com/AeryIce/empk-be/pull/14#issuecomment-7184135590) · [Latest BE review](https://github.com/AeryIce/empk-be/pull/14#pullrequestreview-6106596672)

## Verified evidence

| Item | Evidence |
| --- | --- |
| Railway target | `reliable-luck` project `77e47620-6ea9-4cbf-9882-2bb572bc697c`, `development` environment `69ac85c2-4427-4e36-a403-10ad1d07536e`, `empk-be` service `86562782-e249-40ee-9ddc-f2e726ae100a`, and `Postgres` service `e56b03de-ac5b-4410-80a6-5e0b80c3816a`. The public DEV origin is `https://empk-be-development.up.railway.app`. |
| Live guard and exact BE rollback target | Deployment `85cb0072-58e1-4e02-ad71-575b14bd7f2a` was rechecked on 30 November 2026 as active and `SUCCESS`, with `canRollback=true` and `canRedeploy=true`. Its deployment configuration snapshot is `f04513cd-dcf1-4b31-8ccb-f072a9a21497`. Its source is PR #15 commit `58a396288a380353ce002eca72d3e8eef6723876`. Retained source archive SHA-256 is `8efe1ab4319e34fc37bbde2670199b92d800578c0cd24008fbc068994fcdf309`. [Guard deployment evidence](https://github.com/AeryIce/empk-be/pull/15#issuecomment-7240163838) |
| Direct-origin containment | The live guard returned `503` with `Cache-Control: no-store, private` for both directory lists and details, including HEAD and conditional requests. Health, Filament entry, activation and news checks returned `200`. [Guard smoke procedure](https://github.com/AeryIce/empk-be/blob/58a396288a380353ce002eca72d3e8eef6723876/docs/dev-directory-recovery.md) |
| Human UAT on the guard | Aga / SuperModerator **PASS** for login, School/LPK registry reads and System Status. Benito / SuperAdmin **PASS** for login, School/LPK registry reads and the diagnostics widget correctly hidden. Repeat the relevant read-only UAT on the eventual P0 deployment. [Human UAT checkpoint](https://github.com/AeryIce/empk-be/pull/15#issuecomment-7267736831) |
| Reviewed P0 candidates | BE #14 `4506a1bf0c63a2fa2e490aa6689d84a673957b4e` passed the isolated PHP 8.3.37 Docker build, 38 tests with 425 assertions, and 27 HTTP checks. The optional build-time cache-clear and test-layer lint warnings were nonfatal. FE #32 `f588943db3a77c6479861da8287855d350db78cc` passed its isolated build, HTTP smoke and paired BE contract tests. [BE CI](https://github.com/AeryIce/empk-be/actions/runs/46347948564) · [FE CI](https://github.com/AeryIce/empk-fe/actions/runs/45795734088) |
| DEV database binding and TLS | Allowlisted metadata matched the app's database name, host and port to the DEV Postgres TCP proxy. No `DB_URL` override was present. A read-only operator session through that endpoint with `sslmode=require` negotiated TLS 1.3. Runtime SSH to the guard timed out, so the effective Laravel session's TLS status remains unverified. |

The guard evidence establishes the current containment and human acceptance. Native rollback, restored-variable parity, the current registry fingerprint, cache purge across DEV aliases and previews, and traffic cutover for P0 still need release-specific evidence. CI used synthetic fixtures and loopback.

## Verify TLS on the effective application connection

Both the guard and reviewed P0 set PostgreSQL `sslmode` to `prefer` in `config/database.php`. Laravel's configuration ignores `DB_SSLMODE` for this option. The DEV variable `DB_SSLMODE=require` therefore does not change the configured mode. `prefer` tries TLS first and permits fallback to an unencrypted connection. TLS observed in an operator session proves endpoint support. TLS observed in one application session establishes encryption for that session. Enforcing TLS and verifying server identity require separate client configuration. [Laravel PostgreSQL configuration](https://github.com/AeryIce/empk-be/blob/4506a1bf0c63a2fa2e490aa6689d84a673957b4e/config/database.php) · [PostgreSQL SSL modes](https://www.postgresql.org/docs/17/libpq-ssl.html)

1. From an authorized operator path into the running DEV BE container, confirm the project, environment, service and deployment IDs before opening the connection. Privately match the effective Laravel driver and database endpoint with the verified DEV Postgres service. Check for pooled or split read/write paths and verify each applicable path. Use the application's existing connection settings and keep connection details out of output.
2. Use the same Laravel PDO connection for the entire probe. Start a read-only transaction, read only the current session's row from `pg_stat_ssl`, and close the transaction. Record the deployment ID, time, effective mode, read-only result, TLS boolean and protocol. [PostgreSQL session SSL statistics](https://www.postgresql.org/docs/17/monitoring-stats.html#MONITORING-PG-STAT-SSL-VIEW)

   ~~~sql
   BEGIN TRANSACTION READ ONLY;
   SELECT ssl, version AS tls_protocol,
          current_setting('transaction_read_only') = 'on' AS read_only
   FROM pg_catalog.pg_stat_ssl
   WHERE pid = pg_backend_pid();
   ROLLBACK;
   ~~~

3. Stop if identity or binding differs, the application session cannot be verified, or its SSL flag is false. A local `railway run` or direct `psql` session is useful as a control. Keep its result separate from the in-container application result. Close the `prefer` fallback question with Sparky and Aga before release. Any enforcement change needs separate approval and compatibility testing for both P0 and the guard. Retest the application connection on P0 and after any authorized rollback.

## Release preflight

- [ ] **Scope and approvals.** Record the exact approved FE and BE artifacts, current deployment IDs, DEV aliases, operators, release window, abort conditions and authorized rollback trigger. If the BE release uses a documentation-only descendant of the reviewed SHA, verify the runtime tree is identical and bind acceptance evidence to the actual artifact. Keep the reviewed PRs Draft until Aga authorizes the release path.
- [ ] **Guard and rollback configuration.** Recheck that the exact guard is active, directly fail-closed and eligible for rollback under current Railway retention. Verify the retained archive hash and embedded Git commit. Compare the guard deployment snapshot, current effective runtime and planned P0 settings privately. Record match or mismatch only for the DEV database/role/SSL binding, `APP_KEY` and cookie/session settings, including driver, name, domain, secure and SameSite. Also check start command, router, port, pre-deploy hooks and health check. Use an in-memory keyed comparison when checking secrets. Keep credentials, secret fingerprints, cookies and tokens out of evidence. Railway rollback can restore the image and deployment variables together. Stop on unexpected drift. [Railway rollback and retention](https://docs.railway.com/deployments/deployment-actions)
- [ ] **Prevent unintended deployment.** The service tracks `AeryIce/empk-be:dev`, whose pre-P0 revision `1a503a2984fbf46210e55f94ae750372079f3dff` serves legacy directory data. Confirm the release mechanism cannot replace the guard before FE passes. Check branch triggers, pending deploys and staged changes. The old staged marker had zero changes at review. Leave it alone and stop for any unexpected pending change or competing rollout. A tracking/configuration change requires separate authorization.
- [ ] **Health and traffic.** The guard's live service has no HTTP startup health check configured. Agree on the approved cutover method and failure response before the window. Validate readiness and how traffic switches, then check `/up` and `/healthz` plus a DB-backed read and Filament. An HTTP startup probe alone covers only its endpoint. Stop if safe cutover or immediate containment cannot be established. [Railway startup health checks](https://docs.railway.com/deployments/healthchecks)
- [ ] **Registry integrity.** The last approved baseline is **487 schools and 70 LPK**. From the verified DEV database, capture fresh counts, publication eligibility, and a deterministic private fingerprint over all School/LPK record values, IDs and relationships, sorted by stable keys in a read-only snapshot. Record the algorithm and a match result alongside aggregate counts. School eligibility requires the publication flag, verified status, verifier and verification timestamp. P0 holds LPK publication regardless of active status. Stop on drift or nonzero eligibility and refer it for review. Use the same method after cutover and recovery. The release includes no migration, seeder, backfill, synchronization or flag update.
- [ ] **Cache and reachability.** Inventory direct BE and FE DEV hostnames, aliases, old preview URLs, CDN/proxy caches, Next.js responses, sitemap, legacy assets and browser cache. Approve which DEV paths can be purged or isolated and who can do it. Record one previously exposed School slug and one LPK slug and any old validators privately. Header changes apply to new responses while old cache objects need separate invalidation or isolation.

## Authorized FE-first, BE-second window

1. **FE first, with the guard still active.** Deploy the approved fail-closed FE DEV build and verify its SHA and DEV BE binding. With guard `503` responses, require a closed or unavailable directory without demo fallback. Check legacy details, Favorites, home, Jakarta, Tanya MPK, sitemap and old static/preview URLs. Confirm the guard still protects the Railway origin and DEV BE aliases. If FE fails, stop before replacing the guard. [FE DEV release checks](https://github.com/AeryIce/empk-fe/blob/f588943db3a77c6479861da8287855d350db78cc/docs/public-directory-dev-release.md)
2. **BE second after FE passes.** Deploy the approved BE P0 artifact in the same controlled window. Verify the actual source, service identity, health and current-session TLS. Run the following checks directly at the Railway origin and every DEV BE alias. Repeat through the FE DEV alias where applicable.

   | Probe | Required result |
   | --- | --- |
   | `GET /api/schools` and `GET /api/foundations` | `200`, JSON `[]`, `X-EMPK-Publication: strict-v1`, and `Cache-Control` containing `no-store`. |
   | `GET` known legacy and unknown School/LPK slugs | `404`, `no-store`, and no profile data. |
   | HEAD, original and cache-busted GET, and old conditional validators | Preserve the expected `200` or `404` and `no-store`. HEAD has an empty body. A stale payload or `304` stops cutover. |
   | `/up`, `/healthz`, news, Filament login and activation | `200` on the supported endpoints. Run a separate read-only database and role check. |

3. **Verify cache and data.** Run only the approved DEV purge or preview isolation actions. Repeat original URL probes as well as cache-busters from a clean client and a client with cached history. Inspect `Age` and cache-hit headers when present and verify response content, including FE-derived pages and sitemap. Compare the registry fingerprint. Aga and Benito repeat fresh-session read-only role checks on P0. Verify Benito's diagnostics, delete, bulk delete, DAPO sync, and restricted fields or actions are unavailable. Use isolated tests as evidence for denied mutations and action replay.
4. **Stop on any deviation.** Identity, TLS, runtime provenance, health, authorization, stale cache, public contract or registry drift stops the window. Escalate to Aga and use the approved recovery trigger.

## Authorized recovery

- **FE failure before BE cutover.** leave the guard serving DEV. Use the approved fail-closed FE build or a maintenance page and repeat FE and guard probes.
- **BE failure or public data exposure.** keep FE fail-closed. In Railway `reliable-luck / development / empk-be` deployment history, select **only** `85cb0072-58e1-4e02-ad71-575b14bd7f2a` for rollback after rechecking snapshot compatibility. If the image is no longer selectable, use the verified archive for `58a396288a380353ce002eca72d3e8eef6723876` via the separately approved same-service re-upload procedure. If neither path is safe, stop and escalate to Aga. The old unguarded deployment `f7a2ed53-66b8-4969-a047-b3c96382e7cb` is ineligible for P0 recovery.
- **FE failure after BE cutover.** Keep P0's BE publication protection in place and use the approved fail-closed FE build or maintenance page. Legacy FE builds with demo fallback are ineligible for recovery.
- **Authorization while recovered.** the guard restores the earlier, broader Filament authorization behavior. Restrict operational use to internal reads while it is active. Keep P0's tighter mutation controls as a requirement for resuming normal P0 operations.
- **Verify recovery.** record the resulting deployment ID and source. Repeat guard `503` and `no-store` checks on origin and aliases, health checks, authorized cache checks, fresh-session access checks, TLS and the registry fingerprint. A service rollback uses the existing DEV database. Schema rollback and database restore are outside this release and require separate authorization.

P0 serves canonical School fields only after explicit verification and publication approval. Keep publication flags and approved canonical records fixed during release. Independent LPK publication, immutable public snapshots and staff assignments remain P1 work.
