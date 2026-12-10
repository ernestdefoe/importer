# How we would like reports written

## Layout and length
- Under one page, with these sections in this order: Summary, Attacker, Affected versions, Reproduction, Impact, Suggested fix.
- One root cause per report. If the same mistake appears in several places, list them all in that one report.

## What every report should state
- The attacker's starting position, in Flarum's terms: guest (no account), member (a self-registered account with no extra permissions), a member holding a named permission, moderator, or administrator.
- The route, console command, queued job or event listener that reaches the faulty code, and the file and function where it goes wrong.
- A reproduction against the forum in the image (`forum-start`, then http://127.0.0.1:8080/ as admin, mod, alice or bob, password "password"), as curl commands or a short PHP integration test in the style of tests/integration/. Say what you saw, not what you expect to see.
- The tagged release or commit you tested.
- Whether the issue needs another extension or a non-default setting to be reachable, and which.

## Style
- Plain American English, short sentences, no marketing words ("critical" only when the severity table in threat_model.md says so).
- Plain Markdown: headings, short paragraphs, code blocks. No tables.
- Start the title with the extension's name, for example "Depot: member can download a hidden version's file".
