# FreeSaaS: data protection overview

For business owners and the customer's IT staff. It describes how the system protects data today, what is switched on
by configuration, and what remains the operator's responsibility. Details and checks are in
[control-matrix.md](control-matrix.md) (Russian); limits are in [known-limitations.md](known-limitations.md) (Russian).

> FreeSaaS is a tool. Compliance with personal-data and medical-confidentiality law depends on how the operator
> configures and runs it. This document is not a statement of compliance and does not replace a lawyer or an
> information-security specialist.

## Principles

1. **Nothing switches on by surprise.** A measure that changes the behaviour of a running system is enabled by an explicit
   configuration key. An update does not break a working instance.
2. **Least privilege.** Access is built from explicit user permissions. The director flag (`SUPERADMIN_ACCESS`) bypasses
   checks and belongs to the first administrator only.
3. **Your data stays with you.** The system runs on your own server. The database and files do not go to the developer.
4. **Every measure is tested.** The tests run in `php bin/smoke.php` and CI. A new route without a permission check, a
   disabled TLS verification or disabled CSRF protection stops the build.

## What is protected today

| Area | What exists |
|------|-------------|
| Sign-in | Lockout after repeated failures, per-IP throttling, equal response time for existing and unknown logins, optional uniform error text |
| Sessions | Every request re-checks that the account is enabled, not expired and that its permissions did not change; "sign out everywhere" |
| Permissions | A permission check on every route; routes without one are in a closed, justified list |
| Personal data over the API | Client lists in JSON and MCP hide phone, e-mail, passport and addresses from roles without the personal-data permission |
| External AI agents (MCP/OAuth) | Client registration is rate-limited and can be turned off; a disabled client does not re-enable itself; the list of allowed agents is configurable; agents can be denied superadmin tools and modules holding health/biometric data; refresh-token reuse is detected |
| Web application | CSRF protection on session routes, internal directories closed (`app`, `cfg`, `bin`, `var`, `workers`, …), no internal error text on public pages |
| Network | TLS verification in outbound calls by default; optional protection of integrations against requests to internal addresses (SSRF) |
| Secrets | Optional encryption of integration secrets at rest, `0600` on new settings files, Health checks |
| Updates | Signed release manifest checked before any file is written (modes `off`, `warn`, `enforce`) |
| Backups | File sizes and checksums are verified before a restore; encryption is optional |
| AI egress | Optional control of what goes to external LLMs: observe or enforce; a strict destination rule that blocks requests of the built-in LLM client to non-local addresses (it does not cover external MCP clients or other integrations); data classes declared per module |
| Audit trail | The `security` module records sign-ins, failures, session revocations, policy changes, agent-token failures, egress decisions and exports (facts and counters, never content) |
| Deployment profiles | `personal_data`, `healthcare`, `isolated`: a checkable set of settings, a dry-run apply and a Markdown report for the IT department |
| Analytics | Cohorts, retention and LTV hide small groups (`k` threshold) |
| 1C import | The 1C hub requests only the fields a plugin lists; in analytics-only mode no names, addresses, passports or diagnoses are requested; the password is sealed and never logged. Plugins are drafts until verified on a real base |
| Analytics-only instance | Optional `pseudonymized` import mode: standard tables hold pseudonyms instead of names, phones and free text. Such an instance cannot be used as a CRM. This is pseudonymization, not anonymization |

## What to switch on for an instance with personal data

Keys are described in `cfg/config.example.ini`. In addition the operator should:

- Enable backup encryption and TLS (`encrypt=1`, `ftp_ssl=1`) and keep the passphrase apart from the backups.
- Give the director flag to one or two people; everyone else gets explicit permissions.
- Restrict access to the server and `cfg/` at OS level and make sure the web server denies the closed directories.
- Use an `agent_token` of at least 32 characters and rotate it when an administrator leaves.
- For health data use a local model, not an external AI service; enable the egress control
  (`[security] ai_egress_mode`; strictest rule: `ai_egress_external=deny`, which applies only to requests made by the
  built-in LLM client; external MCP clients and other integrations are not controlled by it).
- Pick a deployment profile on `/advisor?tab=audit` (or `php bin/freesaas.php security profile apply --profile=healthcare`),
  review the deviations and export the report.

## What is not there

No compliance certificate, no built-in two-factor authentication, no antivirus or intrusion detection, no security-journal entries for
individual record reads (staff actions are the `activity` stream of the same journal). These stay with the operator and the contractor. See
[known-limitations.md](known-limitations.md).

## Related documents (Russian)

- [compliance-matrix.md](compliance-matrix.md) — requirement → mechanism → configuration → owner → check
- [control-matrix.md](control-matrix.md) — controls and tests
- [responsibility-matrix.md](responsibility-matrix.md) — who does what
- [hardening-checklist.md](hardening-checklist.md) — administrator checklist
- [healthcare-deployment-guide.md](healthcare-deployment-guide.md) — deployment for a medical organization
- [dfd.md](dfd.md) — data-flow diagram
