# Show of the Day (SMF 2.1)

A Simple Machines Forum (SMF) 2.1 modification that automatically posts a daily live show to a single stickied thread using the [Relisten](https://relisten.net/) v2 API.

Each day, the scheduled task checks the configured bands for shows played on that date, scores the candidates, prioritises soundboard recordings and well-known tapers/transferrers, and appends the winning show as a reply with its setlist and Relisten link.

## Features

- **Automated daily posting:** Registers an SMF scheduled task (`show_of_the_day`) that runs once a day (08:00 by default) using `createPost()`.
- **Single stickied thread:** Automatically creates a stickied **Show of the Day** topic on the first run and posts subsequent shows as daily replies inside it.
- **Soundboard & taper priority:** Scores available sources to favour soundboards (SBD), respected tapers/transferrers (e.g. Charlie Miller, Betty Cantor, Hunter Seamons), and higher weighted ratings.
- **Weekly fallback & duplicate protection:** If no configured band played on the exact date, expands outward day by day up to ±3 days and tracks recently posted show IDs in a rolling 60-entry buffer.
- **Editable band list:** Configure bands directly from the SMF admin panel using `slug|Display Name` pairs (stored in `smf_settings` under `sotd_artists`).
- **Bot post count increment:** Increments the configured bot account's post count on each new show (`'update_post_count' => true`).
- **Manual test trigger:** Includes a **Post Show Now** button in the admin settings page for immediate testing.

## Requirements

- Simple Machines Forum (SMF) `2.1` – `2.1.99`
- Outbound HTTPS access to `api.relisten.net` (via SMF's `fetch_web_data()`)

## Installation

1. Download `show-of-the-day.zip` from the releases page (or package the repository root files without a wrapper directory):

   ```bash
   zip -r show-of-the-day.zip package-info.xml install.php uninstall.php Sources/
   ```

2. Log in to your SMF admin panel and go to **Admin → Package Manager → Download Packages → Upload a Package**.
3. Upload `show-of-the-day.zip` and install it. You will be redirected to the mod's settings page automatically.

## Configuration

Navigate to **Admin → Configuration → Modification Settings → Show of the Day** (`?action=admin;area=modsettings;sa=sotd`):

| Setting | Description |
| :--- | :--- |
| **Target Board ID** | Numeric ID of the board where the thread will be created and updated. |
| **Bot Poster Member ID** | Numeric member ID of the account used to post each show. |
| **Stickied Topic ID** | Leave as `0` to auto-create a new stickied thread on the first run. Populated automatically thereafter. |
| **Bands** | One band per line in `relisten-slug\|Display Name` format. Defaults to Grateful Dead, Phish, moe., and Widespread Panic if left blank. |

Example band list:

```text
grateful-dead|Grateful Dead
phish|Phish
moe|moe.
widespread-panic|Widespread Panic
goose|Goose
```

Click **Save**, then click **Post Show Now** to verify everything posts cleanly.

## How Scoring Works

1. **Show selection:** For each configured artist, queries:

   ```text
   https://api.relisten.net/api/v2/artists/{slug}/shows/on-date?month={m}&day={d}
   ```

   Candidates are ranked with a Bayesian-style weighted score using `avg_rating` and `source_count`:

   ```text
   ((votes * rating) + (10 * 4.0)) / (votes + 10)
   ```

   Ties within `0.05` points rotate deterministically by the day of the year.

2. **Source selection:** Hits the show detail endpoint (`.../shows/{YYYY-MM-DD}`) and scores each source with `+1000` for soundboards, `+100` for preferred tapers/transferrers, plus the source's weighted rating.

## Uninstallation

Uninstall via **Admin → Package Manager**. The uninstaller cleanly removes:

- `Sources/Subs-ShowOfTheDay.php`
- The `integrate_admin_areas` and `integrate_modify_modifications` hooks
- The `show_of_the_day` scheduled task
- All `sotd_*` entries from `smf_settings`

## Known SMF 2.1 / MariaDB Note

On newer versions of MariaDB, `deny` is a reserved SQL keyword. When `createPost()` triggers SMF's background notification task (`CreatePost-Notify.php`), an unescaped `deny` column in SMF core may log a database syntax error. Wrapping `` `deny` `` in backticks in SMF's `Sources/tasks/CreatePost-Notify.php` (line 126) resolves the error.

## Licence

MIT

