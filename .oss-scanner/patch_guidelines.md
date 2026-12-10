# How we would like patches made

## Size and scope of a fix
- As narrow as possible: change only what the fix needs. No refactoring, renaming or reformatting of code around it.
- If the same mistake appears in several call sites, fix them all in the one patch, through a shared helper when one already exists.
- Prefer an allow-list to a deny-list (accepted values, fields, hosts, mime types).
- Use Flarum's own tools where they exist: `$actor->assertCan()` / policies for access, the query builder (never string-built SQL; table prefixes must keep working), Flarum's validators, `e()` or the formatter for output.

## Code style
- PSR-12, typed parameters and returns, `declare(strict_types=1)` only where the file already has it.
- Comments only where the reason is not obvious from the code: one or two lines saying why, in plain American English.
- The patch must keep `vendor/bin/phpstan analyse` clean (the repository's phpstan.neon) and must not change public class or method names other extensions may call.
- Frontend (js/src, TypeScript) fixes: change the source only, never js/dist.

## Tests
- Add a regression test that fails before the fix and passes after: an integration test under tests/integration/ using flarum/testing (it runs on SQLite with `ext-test`), or a unit test under tests/unit/ where the repository has that suite.
- Run the full suite with `ext-test` and report the result.

## Commit message
- One commit, subject in the form `fix: what the user would notice, in plain words` (no ticket numbers).
