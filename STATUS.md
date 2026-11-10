# STATUS: Bank Nkhonde Website

**Read this first.** Any agent (Claude, Cline, another provider) should be able to continue from this file alone.

Last updated: **2026-11-10**. This was first written from the repository; confirm with the owner where marked.

## What this is
- **Purpose:** a web platform for village-banking groups (ROSCAs). It handles groups, members, monthly contributions,
  seed money, loans with interest and penalties, arrears, analytics, the end-of-cycle share-out, and PDF / Excel reports.
- **Stack:** a PHP front (pages, `api/`, `config.php`) on a Firebase backend: Auth, Firestore, Storage, and Functions for
  SMTP email.
- **GitHub:** `papauri/Bank-Nkhonde-Website`, branch `master`.
- **Production:** `config.php` holds the environment switch; the default is UAT. Where production is hosted:
  Unknown, confirm with the owner.

## Instructions and trackers (source of truth; read before working)
- `CLAUDE.md`: project rules. Default mode is `/build-loop`, which runs with full autonomy, and commit/push needs the
  owner's sign-off.
- `.claude/BUILD_PLAN.md`: what is next and what is blocked; section 1 is "CURRENT STATE". `.claude/SYSTEM_MAP.md`:
  what exists. `.claude/archive/`: history (grep it, never read it whole).
- `APP_DOCUMENTATION.md`, `DATABASE_DOCUMENTATION.md`, `SHARED_NAV_GUIDE.md`.

## How to run safely
- `php -S 127.0.0.1:8000` in this folder, then open http://127.0.0.1:8000.
- **Warning:** it talks to the real Firebase project configured in `config.php` / `.env`. Logging in and recording
  payments writes real data. Use the UAT setup and test accounts only.

## Current state
- **Last commit:** `1986bfc`, 2026-08-11, "fix: table alignment, modal width, My Standing drilldown, and 3 money-logic
  bugs". The working tree was clean on 2026-11-10.
- **Per `.claude/BUILD_PLAN.md`:**
  - The fixed A–F scope is ticked.
  - G, H, I and J1–J4 are closed.
  - The browser pass was closed on 2026-08-07.
  - The share-out (deliverable K) is closed.
  - L31 / L32 (the advanced-payment overdue-month bug class) were closed on 2026-08-11.
- **Open owner call:** J11, the profile picture's sidebar-avatar divergence.
- `BUILD_PLAN.md` is over its own 400-line / 60 KB cap. A doc-curator rotation is due (noted in the plan).
- No activity since 2026-08-11 (about 3 months).

## Next steps
1. Read `.claude/BUILD_PLAN.md` §1, §3 and §8 for any remaining open items or owner calls.
2. Trim `BUILD_PLAN.md` under its cap by moving closed blocks to `.claude/archive/`.
3. Ask the owner: is the app live for real groups now, and which group / Firebase project is production?

## Known issues / risks
- **`cookies.txt` is committed to git and not ignored.** It looks like a saved browser / session cookie file (values not
  read). Ask the owner, then remove it from git and add it to `.gitignore`. If the session is still valid, rotate it.
- **`.mcp.json` is committed.** Check it holds no tokens.
- `.env` exists locally and is not tracked (good).
- Several screenshot PNGs sit in the repo root; tidy-up candidates.

## Key files
- `index.html`, `login.html`, `pages/`: the UI.
- `api/`: PHP endpoints.
- `config.php`, `config/`: environment and Firebase settings.
- `scripts/`: tooling.
- `deploy-check.sh`: pre-deploy checks.
- `Money Masters Saving Rules and Regulations.pdf`: the group rules the money logic follows.
