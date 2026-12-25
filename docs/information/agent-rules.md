---
{
  "schema": "wellmanifest.docs/document/v2",
  "id": "agent-rules",
  "kind": "information",
  "version": 1,
  "title": "Repository rules for agents",
  "status": "accepted",
  "owner": "maskservice/pay-mask-services",
  "scope": "repository",
  "updated": "2026-12-26",
  "source_revision": "46970e828266e7f454357db79a188ffa58f7fa92",
  "priority": "P2",
  "evidence": [
    "repo://maskservice/pay-mask-services/AGENTS.md"
  ]
}
---
# Repository rules for agents

<!-- docs:section summary -->
These are the repository-specific rules of `maskservice/pay-mask-services`. They were part of `AGENTS.md` until ticket-005
adopted `wellmanifest/new-project`, whose managed `AGENTS.md` has no place for project rules.
They apply in addition to the managed instructions and never widen them.

<!-- docs:section details -->
## Rules

- Authentication through PersonAuth (client `pay-mask-services`) is mandatory: an unauthenticated request
  gets `HTTP 401`.
- Keep the channel HMAC secrets strictly outside Git, in
  `/var/www/vhosts/mask.services/pay-mask-services-private/channel.config.php`.
- Run `make test` and `wellman check` before claiming done.

<!-- docs:section validation -->
## Validation

The rules come from `AGENTS.md` at the source revision named above. Rules about branches and
publication are replaced by the managed instructions.

<!-- docs:section risks -->
## Risks

No check enforces these rules. The managed governance check covers tickets, leases and changed
paths only.
