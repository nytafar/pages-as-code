# Publish Workflow

Push `.html` page files from `wp-content/pages/` into WordPress via WP-CLI.

## Command

```bash
wp pac push <file> [--format=<format>] [--user=<id>]
```

- `<file>` — path relative to `wp-content/pages/`
- `--format` — `human` (default) or `json`
- `--user` — WordPress user ID with `edit_pages` capability

## Steps

### 1. Find an admin user

```bash
wp user list --role=administrator --fields=ID,user_login
```

Note the ID for `--user`.

### 2. Push the page

```bash
wp pac push about.html --user=1
```

### 3. Verify

```bash
wp post list --post_type=page --meta_key=_pac_managed --fields=ID,post_title,post_name,post_status
```

## Push behavior

1. Read the file and find the page by its slug
2. **No page** → made → "created" (a draft unless the file has `status:`)
3. **File and page say the same** → nothing written → "unchanged"
4. **They differ** → only the differences are written → "updated", and it names them. A `meta:` key, `template:` or `parent:` pac wrote and the file no longer has is taken away; without `status:` the page keeps the one it has
5. **The push would write over something changed in WordPress** since the last push → **refused, nothing written**, unless the file's `expect_hash:` shows it has seen the change, or `--force`

`--dry-run` says which of these it would be, and writes nothing.

A refused push means someone edited the page in WordPress. Pull it (`wp pac pull <slug> --revision-suffix`), merge the edits and the pulled `expect_hash:` line into your file, then push again. `--force` discards their edits: only on the site owner's word.

## Multi-page ordering

Push parent pages before children:

```bash
wp pac push company.html --user=1
wp pac push company/about.html --user=1
wp pac push company/team.html --user=1
```

Re-pushing unchanged files is safe — nothing is written.

## Output

### Human-readable (default)

```
Success: Created page "About" (ID 42, slug: about).
Success: Updated page "About" (ID 42, slug: about).
Success: Page "About" unchanged, skipping.
```

### JSON (`--format=json`)

```json
{"status":"created","id":42,"slug":"about","title":"About","file":"about.html"}
{"status":"unchanged","id":42,"slug":"about","title":"About","file":"about.html"}
```

## Environment detection

Always try standard `wp` CLI first. If it fails with "command not found" or permission errors, detect the hosting environment:

```bash
# Check for GridPane
if command -v gp &>/dev/null || [ -x /usr/local/bin/gp ]; then
  # GridPane detected — use gp wp <site> wrapper
  SITE=$(basename "$(wp eval 'echo ABSPATH;' 2>/dev/null)" || hostname -f)
  gp wp "$SITE" pac push about.html --user=1
fi
```

See [troubleshooting.md](troubleshooting.md) for environment-specific details.
