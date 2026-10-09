# Template Audit Log

A must-use plugin for block themes. It logs when templates and template parts are customized in the Site Editor (moved from theme files to the database), when they are reverted, and when a database-only template is deleted, and shows the log under Tools → Template Audit Log. Each row records what changed, which theme and slug, and which user made the change (login as well as ID, so the record survives the user being deleted).

## Install

Copy `template-audit-log.php` into `wp-content/mu-plugins/`.

## Testing

`tests/run-tests.sh` boots a real WordPress with the plugin installed as an mu-plugin (WordPress
Playground, via `npx`), drives the REST routes the Site Editor itself uses, and checks what the audit
log recorded: one row per save, event names, `differs_from_file`, the acting user, and that the Tools
page renders every row. Needs node and python3.

```
tests/run-tests.sh
```

Defects that the harness cannot assert yet are listed in `tests/playground/assert.py` as
`KNOWN_DEFECTS` and reported as `xfail`; the change that fixes one removes its entry in the same
commit, and a check that starts passing while still listed fails the run.
