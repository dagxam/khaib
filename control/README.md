# KHAIB CONTROL SaaS — v0.2 alpha

Independent multi-account service for project management. Staging branch control-saas, not deployed. The name, domain control.khaib.ru, stack and plan limits are proposals. No real payments are collected.

## What works in source
- Login by email and password; scrypt, signed cookies, CSRF, rate limit, revocable database sessions.
- Each account has its own project list and audit history. Every project read/write is scoped by account_id, derived from the validated session rather than user input.
- Subscription expiration enforced server-side on writes; expired customers retain read-only access. Plan limits (5, 25, 100 records, including archived) enforced transactionally with account row locking.
- Operator creates and extends accounts using CLI. No public registration, password reset, payment provider or operator web console yet.
- No real monitoring, remote access, hosting integration, GitHub tokens or deployments.

## Start from a fresh database
Use Docker Compose and a new database volume; do not reuse the single-admin alpha data without a reviewed migration. Copy .env.example to .env, set unique POSTGRES_PASSWORD and CONTROL_SESSION_SECRET using independent hex secrets of at least 32 bytes, leave CONTROL_COOKIE_SECURE=1 for HTTPS (set 0 only for local testing).
Run docker compose up -d --build. Configure an HTTPS reverse proxy to 127.0.0.1:8765; restrict ingress, request size and rate limits; keep the database private.
Create the first account only after the application has initialized its schema:
docker compose exec web python app.py create-account owner@example.com --plan studio --days 365
Create a customer:
docker compose exec web python app.py create-account customer@example.com --plan starter --days 30
Extend a paid period manually after confirming payment:
docker compose exec web python app.py renew-account customer@example.com --plan pro --days 30
Passwords are entered interactively. Never commit secrets or place them in command line arguments.
Before production: independent tenant isolation tests (including cross-account object IDs, concurrent limits, sessions and expiration), migration strategy, backup/restore, MFA, abuse prevention, audited operator console and payment reconciliation.
## Commercial roadmap
Paid SaaS subscriptions; provider selection pending merchant jurisdiction, tax and business requirements. Add hosted checkout, signed webhook verification, idempotency and payment ledger, refunds, invoice/receipt integration, subscription state transitions. Never trust checkout redirects for entitlement.
Separate account from workspace in later team release: invitations, owner/member roles, per-workspace membership and audit. Add GitHub App, job worker with egress protection, tenant-scoped secrets and monitoring before remote operations.
## Repository separation
Transfer control/ into a new private repository dagxam/khaib-control (suggested name) and move .github/workflows/control-ci.yml, adjusting working-directory paths. No transfer or deployment has yet occurred. The original studio main branch is unchanged by SaaS work.
