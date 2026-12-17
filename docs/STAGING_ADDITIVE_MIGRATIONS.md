# Staging rollout for additive table migrations

The manual **Deploy staging** mode accepts one explicitly approved migration that creates new, empty tables. Its first supported version is `015_create_pending_signups`. It reuses the established pinned SSH connection, deploy lock, private backup and managed restore target, HTTPS gate and retained release. The normal main-push workflow requires the candidate schema to be ready and stops before maintenance while 015 is pending.

## Before dispatch

1. Verify the currently served frontend and API revisions and independently verify the staging database pin. Require the exact 001–014 ledger and absence of `pending_signups` for the 015 candidate. The workflow rechecks both under the gate before DDL.
2. Verify capacity and confirm the separately pinned managed restore database is empty, with the original scoped credentials. The current tool reuses the private `myfunlist-staging-014-restore` pin and credential files. [Managed restore setup and cleanup](STAGING_MIGRATION_014.md#managed-restore-target)
3. Confirm the staging DDL login and recovery plan. The optional private `~/myfunlist-staging-015-ddl.env` file must be mode 600 with only `DB_USERNAME` and `DB_PASSWORD`. If absent, the workflow uses the existing staging connection for DDL under the owner's explicit approval. It verifies the staging pin on that connection.
4. Pause cron and other non-web writers, drain the mail worker, and verify that signup, recovery, mail delivery and scheduling are all off. Confirm the maintenance window and that the 30-second HTTPS request drain covers existing requests.
5. After explicit owner approval, dispatch **Deploy staging** from `main` with `confirm_migration` enabled, `migration` set to `015_create_pending_signups` and the full `expected_main_sha` and `expected_staging_sha`. The workflow refuses reruns of the same dispatch.

## Execution and recovery

The workflow requires that the selected migration is the only added migration file, with existing migration files untouched. It verifies the private archive and restores it to the separately pinned target before maintenance. After draining requests, it compares the live schema, row counts and digests with that restored baseline, checks current main again and applies the sole pending migration.

Before activation, the candidate verifier checks the full ledger and schema. The rollout checks that `pending_signups` is empty and that the existing table layout and row digests match the baseline, excluding the new ledger entry. HTTPS probes verify the candidate while maintenance is active and confirm the signup and recovery routes are disabled. After traffic resumes, independently verify HTTPS health and both full release IDs, then arrange the separately authorized restore cleanup. Keep the archive and evidence private.

After unexpected ledger or object state, a restore mismatch, or failed DDL, inspect privately before any retry. The workflow retains maintenance after DDL or activation begins and records `migration-015-started` and `migration-015-verified` in private rollout state as those milestones are reached. A failure before DDL can restore access only after re-verifying the active gate, old release, pinned database and exact pending schema state. [Deployment recovery](DEPLOYMENT.md#application-recovery)

A future table-only migration can use the same path after review by adding its exact filename stem to the dispatch choices and its expected empty tables to the PHP allowlist. Changes to existing tables require their own preservation checks.
