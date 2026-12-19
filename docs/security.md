# Security

How Reckoner protects data, and the review it passed before release.

## Model

- **Access follows Kanboard.** Reading a sheet needs project read access; editing it needs the right to edit subtasks in that project, so viewers are read-only and custom roles act as members. App admins see every project, as in core. Inactive users are refused.
- **A task sheet belongs to its task.** Its project is always the task's current project. Once a task moves, the destination project's members can see its sheets and the old project's members can't, as with comments and subtasks.
- **Unknown and forbidden look alike.** A sheet, task or project the user can't read gets the same answer as one that doesn't exist.
- **Writes are POST-only and CSRF-checked** before any data is read. Every write re-checks the owner inside its database transaction, so a task moved mid-request can't receive a sheet change.
- **Output is escaped** in every template. The browser script writes text with `textContent` only. Markdown export is plain text with Markdown and HTML neutralised.
- **The evaluator is hand-written,** with no `eval`, and bounded:
  - 500 characters, 200 tokens and 32 levels of nesting per line;
  - result and literal magnitude caps;
  - date and working-day offset caps;
  - 200 lines per sheet, 50 sheets per task or project, and 128 KiB request bodies.
- **List views evaluate at most 2,000 lines per request.** Past that, a sheet shows "Open to calculate".
- **JSON-RPC is read-only.** It takes a user's API credentials, and the application token is refused. Per request, including batches, it allows at most 20 Reckoner calls and evaluates at most 2,000 lines.
- **MCP tools use the same checks.** With McpServer installed, agents read and write sheets through the same access class, owner lock, revision check and limits as the web pages. One call reads or writes one sheet. No tool deletes a sheet.

## Security review gates

| Date | Commit | Review | Result |
|---|---|---|---|
| 2026-12-01 | `308771f` | Automated security review, round 1 | Hardening: evaluation cost of working-day shifts and list summaries; owner re-check under lock for writes; result cap applied to every power |
| 2026-12-01 | `63cc1dc` | Round 2 | Hardening: evaluation budget for JSON-RPC sheet reads; owner re-check after reads |
| 2026-12-01 | `bf37a74` | Round 3 | Hardening: JSON-RPC call budget; owner re-check on list summaries |
| 2026-12-01 | `320afa5` | Round 4, independent adversarial review, local penetration test | No findings; ready for release |

Report a vulnerability privately to the maintainer through GitHub's security advisory form on this repository, not in a public issue.
