# Ticket 005: Adopt new-project governance

- **ID**: ticket-005
- **Owner**: unresolved:human
- **Status**: IN_PROGRESS
- **Workflow state**: EDIT
- **Created**: 2026-12-25

## Goal and scope

Migrate the old two-key governance scaffold to the published `wellmanifest/new-project` 0.20.184 package (maskservice/update#545), following the pilot in maskservice/manager#19. The repository rules of the previous `AGENTS.md` are kept in `docs/information/agent-rules.md`. Code and tests are out of scope.

SESSION_EXECUTION_AUTHORIZATION: the owner asked on 2026-12-22 to adopt the wellmanifest standards that are worth adopting.

## Acceptance criteria

- [x] AC-01: `./project/governance-check.sh` passes on the ticket head.
- [x] AC-02: The existing tests still pass and every tracked code file belongs to one workstream.
- [x] AC-03: The repository rules are kept under `docs/` and the `wellmanifest/docs` check at the adopted revision passes.

## Tracking boundary

This directory contains the minimal reviewed intent. Optional participant prose
and raw command logs are not required delivery output.

<!-- ticket-radar:start -->
## Ticket Radar

Initial planned-scope estimate; advisory only, not execution or merge approval.

| Measure | Initial assessment |
| --- | --- |
| Impact score | 68/100 |
| Complexity | L |
| Estimated effort | 130 min |
| Planning budget | 30 min |
| Split recommended | yes |

Diagnostics: RADAR-ACCEPTANCE-MISSING, RADAR-BUDGET-EXCEEDED.
<!-- ticket-radar:end -->
