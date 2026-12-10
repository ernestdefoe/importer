# Threat model: Importer (ernestdefoe/importer)

## What this project does
Importer is a Flarum 2 extension that migrates another forum into Flarum: phpBB, vBulletin 3/4/5, XenForo, MyBB, SMF, Vanilla, NodeBB, Invision, Discourse, WoltLab, Web Wiz and Convoro (src/Importers/*Importer.php). An administrator either connects to the old board's database or uploads a dump (.sql, .sql.gz or a SQLite file). The run is a resumable state machine (src/Runner.php) driven by small "step" requests from the admin page, or by a queue job (src/Job/RunImportJob.php), or by `php flarum importer:run`.

It copies members, groups, tags, discussions, posts, polls, reactions, private messages, profiles (avatars, birthdays, signatures) and attachments. Post text is converted from the old board's BBCode, HTML or JSON into a small HTML vocabulary (src/Markup/Html.php) and then written for this forum's editor through Flarum's formatter (src/Markup/Writer.php, src/Importers/Dst.php). Old password hashes are kept so members can sign in with their old password once (src/Auth). After the import, a middleware 301s the old board's URLs to the new content (src/Redirects).

The key point: an administrator starts the import, but **the data being imported is untrusted**. It was written by the old board's members and may come from a dump produced by a third party. A hostile row in that data must not lead to code execution, file reads, internal network requests or stored XSS on the new forum.

## Where untrusted input enters
- **The old board's rows.** Every column the importers read: post bodies, signatures, titles, usernames, avatar and attachment paths and URLs, poll data, and serialized PHP blobs. unserialize() is called on vBulletin, MyBB, SMF, Invision and XenForo data, always with `allowed_classes => false`. Any call without that is a finding.
- **Uploaded dumps** at POST /api/importer/upload (src/Api/Controller/UploadController.php). A .sql or .sql.gz file is tokenized by src/Importers/MysqlDumpToSqlite.php into a scratch SQLite file under storage/imports. Each translated statement runs as one prepared statement, so a dump cannot chain extra SQL. A .sqlite upload is moved in as is. Only a bare filename ("handle") goes back to the client, and src/Importers/Upload.php `resolve()` applies basename() to it.
- **File paths from the old board** (src/Importers/Files.php). Paths are read only inside the upload folder the admin named (`files_path`). They are checked with realpath, must stay inside that folder, and must not match the NEVER list (.php, .env, config files, dotfiles and so on). The forum's own install folder is refused. Traversal or symlink escapes here are in scope.
- **Remote URLs from the old board** (avatars, attachments, tag covers). They are fetched by src/Importers/SafeFetch.php: http(s) only, no credentials in the URL, public addresses only, numeric-host tricks refused, every redirect re-checked, and the vetted IP pinned with CURLOPT_RESOLVE. The one exception is the admin's own `assets_base` host. tests/safe_fetch.php lists the cases. A bypass that reaches a private, loopback or metadata address is SSRF.
- **Downloaded or copied file bytes.** src/Importers/Dst.php `storeAsset()` writes attachments to the public `flarum-assets` disk. Images keep the extension their content proves. A short list of document types keeps its own extension. Everything else becomes `.bin`. Avatars go to the `flarum-avatars` disk. An HTML, SVG or PHP file landing on the web root with a dangerous extension is a finding.
- **Converted markup.** Imported HTML and BBCode become formatter input. Script, event handlers and javascript: URLs must not survive into rendered posts, signatures (fof/signature) or Scribe HTML.
- **Sign-in attempts.** src/Auth/LegacyPasswordChecker.php runs on every login for a member who still has a row in `importer_passwords`. src/Auth/LegacyPassword.php checks a dozen old hash schemes. Anyone can reach it through the login form.
- **Old URLs** requested by anyone, handled by src/Redirects/RedirectOldUrls.php and src/Redirects/Resolver.php. It only acts when Flarum would return a 404, and it builds the target from Flarum's own base URL.

## Trust boundaries
- Guest → member → moderator → administrator. Every route under /api/importer/* (test, upload, start, step, reset, resume, status, redirects) calls `assertAdmin()`. A route reachable by a non-admin is a serious finding.
- Administrators are trusted. The connection details, `files_path`, `assets_base` and the choice of source are the admin's and not findings on their own.
- The old board's data is NOT trusted, even though the admin chose to import it.
- Secrets: the source database password is dropped from the stored run config when a run ends (Runner.php sets `password_wiped`). Status responses must never return it. The scratch SQLite under storage/imports holds the old board's emails and password hashes. It must not be web-reachable and is deleted by `Upload::discard()` after the run.
- Console commands (importer:run, importer:repair-text, importer:reformat) are run by the server owner and are trusted.

## Components that matter most / least
- Most: src/Importers/SafeFetch.php, src/Importers/Files.php, src/Importers/Dst.php (storeAsset, avatar), src/Api/Controller/UploadController.php with Upload.php and MysqlDumpToSqlite.php, src/Markup (Html.php clean(), Writer.php, FromXml.php, VanillaRich.php), the unserialize() calls in the importers, src/Auth/LegacyPassword.php and LegacyPasswordChecker.php.
- Less: src/Redirects (an open redirect would be Medium), progress and status reporting, src/Markup/Smilies.php, emoji tables in resources/data.
- Out of scope: bugs in Flarum core, fof/upload or fof/signature, bugs in the old forum software, and attacks that need shell access to the server.

## How to exercise it
- `ext-test` runs the integration suite (tests/integration/api, PHPUnit, about 30 test files covering every source, private messages, attachments, profiles, legacy password login, redirects, sync and admin route access) offline on SQLite. The repo also has standalone scripts with no Flarum needed: `php tests/safe_fetch.php`, `php tests/passwords.php`, `php tests/patterns.php` and `php tests/post_text.php`.
- `forum-start` serves a Flarum 2 forum with Importer enabled at http://127.0.0.1:8080/. Accounts: admin (administrator), mod (Mods group), alice and bob (members), password "password", and a discussion by alice. There is no network during the scan and mail goes to the log. Build a hostile source as a small .sql dump (a post with script, an avatar URL of http://127.0.0.1/, an attachment path with ../, a serialized object) and upload it as admin through POST /api/importer/upload, then start and step the run.

## How we rate severity
- Critical: code execution from imported data, for example a PHP file written into the web root, object injection through unserialize, or SQL from a dump running against Flarum's own database. Also any /api/importer route usable by a guest or member, and legacy-password logic that lets someone sign in as another member without their old password.
- High: stored XSS from an imported post, signature or attachment that runs for forum visitors. SSRF from an old-board URL to an internal or metadata address. Path traversal from an old-board path that reads files outside `files_path` (config.php, .env). The source database password or the scratch SQLite exposed over HTTP.
- Medium: an open redirect through the old-URL middleware. Issues that need the admin to set an unusual `files_path` or `assets_base` before old-board data can abuse it. Leaking old password hashes or emails to a moderator. CSRF on low-impact admin actions.
- Low: denial of service from a huge or malformed dump that only an admin can upload. Hash checks that are slow but correct. Hardening with no demonstrated exploit.
- An administrator importing a board, or naming a folder or host on purpose, is not a vulnerability.

## Anything to leave alone
- Members signing in with their old password is the feature. Weak legacy hash schemes (md5, sha1) come from the old board. Report only bugs in how they are checked, not that they are weak.
- Fetching from the admin's own `assets_base` host on a private network is intentional.
- Rows that fail to import being skipped with a warning, rather than stopping the run, is by design.
