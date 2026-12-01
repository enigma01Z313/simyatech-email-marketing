# Rules of work

These instructions are loaded automatically every session. Keep them short and specific.

## What this repo is

- The product is **one WordPress plugin**, and the repo root is the plugin folder:
  `simyatech-email-marketing.php`, `includes/`, `templates/`. That plus `doc/` and this file
  is the entire tracked contents of this repo.
- Any copy of a **third-party plugin** placed here for reference (Bookly, its add-ons,
  ban-users, an SMTP plugin) is **not ours**. It is not versioned here and it must never
  enter a commit.

## Staging — never use `git add -A` or `git add .`

- **Always stage explicit paths**: `git add includes/class-stem-audience.php`.
  Never `git add -A`, never `git add .`, never `git add :/`, never `git commit -a`.
- **Why:** in the sibling repo `simyatech-tagmanager-suite`, thousands of untracked vendor
  Bookly files sat next to the plugin. A single `git add -A` at the repo root swept
  **2,818** of them into a commit and pushed it to `main` (2026-09-27). Recovering that
  needed a history rewrite and a force-push.
- **Before every commit**, run `git status --porcelain` and check the staged list is
  *only* the files you meant to touch. If the count surprises you, unstage and start over.
- **After committing**, `git show --stat HEAD` and confirm the file count matches.

## Editing files

- All work goes in our plugin files. **Never edit a third-party plugin file** — it gets
  overwritten on plugin update. If a change seems to need one, solve it in our plugin
  (hooks, filters, reading its tables) instead, or stop and say so.
- Preserve each file's existing line endings — a whole-file rewrite with different endings
  turns a two-line change into a two-thousand-line diff.
- On `main`, confirm before editing. On a task branch, edit freely.

## Commits and pushes

- Conventional-commit format for messages.
- Never commit or push on `main` without asking first.
- **Never force-push without explicit permission**, and when it is granted use
  `--force-with-lease`, never bare `--force`.

## Updating markdown docs

- When work resolves something listed in a doc under `doc/`, mark it by **adding a ✅ on
  that existing line**. Never delete the item, never replace the section with a summary.
  Keep the original text; if the wording became inaccurate, strike it through and append the
  correction, but the original stays visible.
- When only part of an item is done (e.g. the plugin half of a task that also needs DNS or
  Brevo dashboard work), say so on the line instead of marking it ✅.
