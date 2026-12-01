# Reckoner

A calculator and shared calculation sheets for Kanboard tasks and projects.

## Requirements

- Kanboard 1.2.47 or later.
- PHP 8.4 or later.
- Harbor 2.5.0 or later is recommended for the floating layout, sheet panes, action shortcuts, and the phone Apps entry. Reckoner also works with Kanboard's standard layout.

## Installation

Unzip a release into `plugins/Reckoner`, or install it from ModMenu.

## Calculator and sheets

- Open **Reckoner** from the user menu for live results, example expressions, a touch keypad, and a history tape. The tape keeps the last 50 calculations in the current browser. Use **Save tape as sheet…** to share them on a task or project.
- Open **Sheets** on a task to edit its sheets inline, or use **Sheets** in the project sidebar to browse project sheets and sheets attached to its tasks. A sheet follows its task when the task moves to another project.
- Sheets store ordered expressions and notes. Results are calculated each time you open a sheet, so dates relative to `today` stay current. Use **Copy as Markdown** to paste expressions and results into a comment or description.
- Project viewers can read sheets. Creating, editing, reordering, and deleting sheets follows Kanboard's subtask permissions.

With Harbor's dock available, **Reckoner** opens a floating calculator and the full calculator page remains available from the user menu. Harbor can bind the `=` shortcut to open Reckoner. On phones with Harbor, find Reckoner under **Me → Apps**.

## Expression cheat sheet

| Use | Syntax and examples |
|---|---|
| Numbers and arithmetic | `1,234.5`, `1e3`, `+ - * / ^`, parentheses, and unary minus as in `-(2 + 3)` |
| Percentages | `15%`, `15% of 240`, `240 + 15%`, `240 - 15%` |
| Functions and constants | `sqrt(81)`, `round(2.6)`, `abs(-3)`, `min(3, 7)`, `max(3, 7)`, `pi` |
| Durations | `1:45`, `1h45m`, `90m`, `2h`. Results show decimal hours with an hours-and-minutes breakdown. |
| Dates and offsets | Use `YYYY-MM-DD`, `today`, `tomorrow`, or `yesterday` with offsets such as `3d`, `2w`, or `today + 10wd`. Working days (`wd`) are Monday through Friday. Subtract two dates to get a count in days. |
| Unit conversion | `5 km to mi` or `32 F in C` |
| Sheet references and notes | Use `#1 * 2` to refer to the result on line 1, or start a line with `//` to write a note. References to a missing line, a later line, the current line, a note, or an error affect only the referencing line. |

Numbers display up to 12 significant digits with thousands separators and trailing zeros trimmed. Dates display in ISO format with the weekday and distance from today.

## Supported units

| Category | Units |
|---|---|
| Length | `mm`, `cm`, `m`, `km`, `in`, `ft`, `yd`, `mi` |
| Mass | `g`, `kg`, `oz`, `lb` |
| Volume | `ml`, `l`, `gal-US` |
| Data | `B`, `KB`, `MB`, `GB`, `TB`, `KiB`, `MiB`, `GiB`, `TiB` |
| Temperature | `C`, `F` |
| Duration | `s`, `min`, `h`, `d`, `w` |

## Limits

- Expressions accept up to 500 characters, 200 tokens, and 32 levels of nesting. Text must be valid UTF-8 without NUL bytes.
- Absolute values are capped at 1,000 for exponents, 10^15 for numeric literals, and 10^300 for results.
- Date offsets are capped at 36,500 calendar days or 3,650 working days.
- Each sheet can have up to 200 lines and a title of up to 191 characters. Each task or project can own up to 50 sheets.
- JSON request bodies for calculator evaluation and tape saves are capped at 128 KiB.

## Data for agents

Use Kanboard's JSON-RPC endpoint with a user API token. Methods are read-only and enforce project read access. The application API token is refused, and inaccessible IDs receive the same response as unknown IDs. IDs must be positive JSON integers. Numeric strings such as `"42"` are refused.

| Method | Parameters | Returns |
|---|---|---|
| `getTaskSheets` | `task_id` | `[{id, title, line_count, updated_at}]` for the task |
| `getProjectSheets` | `project_id`, `include_task_sheets` (boolean, defaults to `false`) | `[{id, title, task_id, line_count, updated_at}]`. Set `include_task_sheets` to `true` to include sheets from the project's tasks. The response is capped at 500 entries. |
| `getSheet` | `sheet_id` | `{id, title, project_id, task_id, lines: [{n, expression, kind, text, sub, error}]}` with lines evaluated at read time |

`getSheet` evaluates up to 2,000 lines across all calls in one JSON-RPC request, including batches.
All three methods share a limit of 20 Reckoner calls per JSON-RPC request, including batches.

`task_id` is `null` for sheets owned by a project.
