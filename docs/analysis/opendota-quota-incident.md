# Incident analysis: match notifications stopped (OpenDota quota)

Status: **proposal only, no app code changed.** Decision needed: which option to implement (section 3 and section 8).
Code read from the local checkout, `main` @ `7f01090`. I could not reach the production DB, crontab or prod IP from this session, so production numbers come from the brief and are marked *(brief)*. Numbers I measured myself on 2026-11-15 are marked *(measured)*. Anything inferred is marked *(unverified)*.

### Corrections to the brief

These came up while checking the brief's claims. They change the recommendation.

| Brief claim | What I found |
|---|---|
| "GetMatchHistory 18 × 1,440 = 25,920/day is 8.6× over OpenDota's cap" | Wrong. `GetMatchHistory` goes to `api.steampowered.com` (`SteamApiService.php:28`), not OpenDota. It uses 26% of the Steam key's 100k/day and costs nothing against OpenDota. |
| "A single sequence-poll design (1 call/min) = 1,440/day and returns details inline" | Doesn't work as described. The global match stream is ~470 matches/min *(unverified order of magnitude)*. OpenDota's own scanner pages it at 100 per call with a Valve limit of about 1 call per 5 s (`odota/core svc/scanner.ts`). At 1 call/min a single cursor falls further behind every minute and never catches up. The **targeted** form does work, see A′. |
| "404 = not ingested yet" | Confirmed, with a lag measured in hours. Match `9089830206` ended at 1794665913. OpenDota returned 404 at +4.1 h (earlier draft, other IP) and **200 at +5.1 h** (`od_data.has_api=true`, `has_parsed=false`, *measured*). For this match, OpenDota-first would have been 4–5 h late. **Historically it's much faster**: a local DB copy (2026-02-06 → 2026-06-21, 2,383 rows) has 2,131 rows (89%) created ≤ 10 min after `finished_at`, 171 (7%) > 60 min, and an average of 26 min *(measured)*. Today's lag looks like an outlier, possibly OpenDota-side. |
| Steam `GetMatchDetails` returns 500 | Confirmed for `9089830206` *(measured)*. |
| Steam seq endpoint returns full detail | Confirmed and narrowed: `start_at_match_seq_num=7632068137&matches_requested=1` returns **exactly** match 9089830206, 16.6 KB, 0.49 s, HTTP 200 *(measured)*. |

---

## 1. Root cause chain

1. No message on either channel because no `dota_matches` row exists. `ProcessMatchNotification` is dispatched only after `DotaMatch::create()` (`CheckMatchesCommand.php:143-153`).
2. No row because `SteamApiService::getMatchDetails()` (which calls OpenDota `/api/matches/{id}`, `SteamApiService.php:63`) returned `null`, and the caller `continue`s without remembering the attempt (`CheckMatchesCommand.php:131-135`).
3. Fresh matches are 404 on OpenDota for hours (ingest lag, see corrections). Each unknown id is retried every minute, and 404s count against the quota.
4. About 26 unknown ids × 1,440 runs/day *(brief)* ≫ the free 3,000/day. Once the day counter goes negative, OpenDota returns 429 `daily api limit exceeded` for every call, so even matches it has ingested can't be fetched.
5. Aggravating factor: `Log::error()` runs inside the `try`. While log files were root-owned the logger threw, the `catch` logged and threw again, and `matches:check` died mid-run. Infra is fixed, the code pattern isn't.

## 2. Quota math

OpenDota free tier: 3,000/day and 60/min per IP. That is a sustained 2.08 calls/min.

| Call source | Provider | Formula | Calls/day | Fits? |
|---|---|---|---|---|
| `GetMatchHistory` per member row (today) | Steam | 18 × 1,440 | 25,920 | yes (26% of 100k) |
| `GetMatchHistory` per distinct `steam_id` | Steam | 17 × 1,440 | 24,480 | yes |
| `/api/matches/{id}` retry-forever (today) | OpenDota | ~26 × 1,440 *(brief)* | ≤ 37,440 | **no: 12.5× cap** |
| Same, observed at failure time | OpenDota | 3,000 − (−2,129) *(brief)* | ~5,129 | no |
| One detail fetch per real match | either | ~20/day (5,839 rows ÷ ~294 days, *derived*) | ~20–40 | yes (1% of cap) |
| Parse path per qualifying loss | OpenDota | `/request` (10, *brief*) + status polls + 1 refetch, up to 5 cycles | 12–60 per loss | yes |
| OpenDota-only discovery (`/players/{id}/recentMatches`) | OpenDota | 17 per poll | ≤ 176 polls/day, i.e. **one poll per 8.2 min** | barely |

The real workload is about 1% of the free tier. The design spends almost all of the budget re-asking for ids it has already failed to get. On top of that, OpenDota-first can't be fast however much quota there is, because of the multi-hour ingest lag.

## 3. Option matrix

Fields the app reads from `match_data`: `radiant_win, game_mode, duration, radiant_score, dire_score, first_blood_time, players[account_id, player_slot, hero_id, kills, deaths, assists, hero_damage, tower_damage, hero_healing, last_hits, denies, net_worth, gold_per_min, xp_per_min, level, item_0-5, backpack_0-2, benchmarks]` (`CheckMatchesCommand.php:250-305`).
Steam seq payload *(measured)* has all of them **except `benchmarks`**, and it also has `hero_variant`, `ability_upgrades`, `item_neutral*` and `leaver_status`. Anonymous players come back as `account_id = 4294967295` (OpenDota omits them). That never matches a member, so no change in behavior.

`benchmarks` feeds one thing: the fantasy "Economy Percentile" component (10% weight, `FantasyWeights.php:42`, `ProcessMatchNotification.php:886-896`), which also appears in the weekly summary. When it's absent, the component is 0.

### A. Steam-only (global sequence cursor, as the brief wrote it): not viable
Falls behind (see corrections). It would also download about 11 GB/day onto a 2 GB VPS to find ~20 matches. Rejected.

### A′. Steam-only, targeted
Discovery stays on `GetMatchHistory`, deduped by `steam_id`. That call already returns `match_seq_num`. For each unknown id, call `GetMatchHistoryBySequenceNum?start_at_match_seq_num=<seq>&matches_requested=1` and require `matches[0].match_id == id`.

### B. OpenDota-only, inside 3,000/day
Per-match attempt memory and backoff on 404, a breaker on 429, header tracking, and discovery deduped by `steam_id`.

### C. B plus a paid OpenDota key
Same as B with a 300/min limit. Pricing *(brief, the pricing page is a JS app I couldn't fetch)*: $0.01 per 100 calls, and 404/429/500 are not billed.

### D. Hybrid (recommended): Steam primary, OpenDota enrichment only
A′ for every notification. OpenDota is used only for (1) replay parse and AI analysis of qualifying losses, (2) a later `benchmarks` top-up, and (3) a fallback when Steam can't return a match. Every OpenDota call goes through a DB-persisted circuit breaker.

### E. Third parties (STRATZ etc.)
Not evaluated. The STRATZ docs returned 403 and I found no citable limits, price or ToS. I'm not planning on it.

| | OpenDota calls/day | Steam calls/day | $/month | Latency (match end → message) | Effort | Main failure mode | Blast radius |
|---|---|---|---|---|---|---|---|
| A | 0 | ≥ 6,800, ~11 GB | 0 | never catches up | L | backlog grows | n/a |
| A′ | 0 | ~24.5k | 0 | ≤ 60 s + Steam history visibility lag *(unmeasured)* | M | Valve deprecates seq endpoint like `GetMatchDetails`; no fallback | Economy component 0 (10%), no parse/AI for losses |
| B | ≤ ~300 | ~24.5k | 0 | **hours** (OpenDota ingest lag, measured 4–5 h on this match) | M | quota shared per IP; lag unbounded | none |
| C | ≤ ~300 | ~24.5k | ≈ $0.00–0.60 | same as B | S on top of B | same lag; key leakage risk in logs | none |
| **D** | ~50–300 | ~24.5k | 0 | as A′ | M | both providers down → no rows, so alert | Economy component missing at notify time (mitigation below) |
| E | ? | ? | ? | ? | L | unverified | new mapper |

C: a key buys quota, not ingest speed, so C doesn't fix latency. If you ever want one, store it in `.env` → `config/services.php`, not the `settings` table. `Setting::clearCache()` calls `Cache::flush()` (`Setting.php:121`) and Filament shows settings in plaintext. Redact `api_key=` from every logged exception message.

---

## 4. Chosen architecture: B (OpenDota is the only match-data source)

**Decision (2026-11-15, user):** match data must come from OpenDota. Steam stays as the discovery source only (`GetMatchHistory` → match ids). Steam's seq endpoint is not used to build `match_data`. The D design below is kept for reference as the rejected alternative.

### Data flow, `matches:check` every minute, `withoutOverlapping`
```
members -> group by steam_id (17 Steam polls, free against OpenDota)
collect unknown match ids (not in dota_matches, after min date)
for each id where match_fetch_attempts.next_attempt_at <= now (or no attempt row yet):
    if opendota breaker open or remaining_day <= DETAIL_RESERVE: stop this tick
    OpenDota /api/matches/{id}
      200 -> map (unchanged buildRelevantMatchData), INSERT, dispatch, delete attempt row
      404 -> attempts++, next_attempt_at per ladder (Q6)
      429 / remaining<=0 -> open breaker, stop this tick
      5xx/timeout -> attempts++, short backoff; 3 in a row -> breaker 5 min
parse path (/api/request, cost 10): only if remaining_day > PARSE_RESERVE (Q8)
```
OpenDota budget at ~20 matches/day: about 1 call per match in 89% of cases. Even worst-case 404 ladders stay under ~700/day, which leaves more than 2,000/day for parsing and constants.

### Rejected alternative: D (Steam primary)

### Why no sequence cursor
The brief asks for a persisted `match_seq_num` cursor. That only makes sense when walking the global stream (option A). With targeted fetches, "have we processed this match?" is already answered by `dota_matches.match_id` (unique). A cursor would be a second source of truth that can disagree with the first. **I don't propose a cursor table.**

### Data flow, `matches:check` every minute, `withoutOverlapping`
```
members -> group by steam_id (17 polls, not 18)
for each steam_id:
    Steam GetMatchHistory(matches_requested=15)     # on failure: skip this steam_id this tick
    collect {match_id, match_seq_num, start_time} not in dota_matches, after min date
for each candidate (deduped by match_id), skipping those whose match_fetch_attempts.next_attempt_at > now:
    1. Steam GetMatchHistoryBySequenceNum(seq, 1); accept only if matches[0].match_id == id
    2. else if OpenDota breaker closed: OpenDota /api/matches/{id}
    3. else record attempt, backoff 1, 2, 5, 15, 60, 180 min; after ~6 h mark gave_up + admin alert
    on success:
        map -> match_data (same keys as today, benchmarks = [])
        INSERT dota_matches  (catch UniqueConstraintViolation -> already done, no dispatch)
        dispatch ProcessMatchNotification, EvaluateChallengesJob   (each in try/catch Throwable)
        delete attempt row
later (separate scheduled command, OpenDota breaker closed only):
    benchmark top-up: rows with data_source=steam and no benchmarks, older than 6 h -> 1 OpenDota call each
    existing parse path for qualifying losses
```

### Schema
- `match_fetch_attempts`: `match_id` (unique), `match_seq_num`, `attempts`, `next_attempt_at`, `state` (`pending|gave_up`), `last_provider`, `last_status`, `last_error` (sanitized), timestamps. Only failing matches live here, so it's normally empty.
- `provider_circuits`: one row per provider (`opendota`, `steam`): `remaining_day`, `remaining_minute`, `state` (`closed|open`), `open_until`, `consecutive_failures`, `updated_at`. This is where the OpenDota quota counter lives, refreshed from `X-Rate-Limit-Remaining-*` headers on every response. It's in the DB rather than the cache because `Setting::clearCache()` flushes the whole cache.
- `dota_matches`: add `match_seq_num` (bigint, nullable) and `data_source` (`opendota|steam|backfill`).

### Response handling

| Response | Action |
|---|---|
| Steam seq 200, id matches | success |
| Steam seq 200, id mismatch / empty | treat like 404, fall through to OpenDota |
| Steam 5xx / timeout / 429 | fall through to OpenDota this tick; 3 consecutive → Steam circuit open 5 min |
| Steam 403 | key problem: alert once, Steam circuit open 15 min |
| OpenDota 404 | per-match backoff; breaker untouched |
| OpenDota 429 or `remaining-day ≤ 0` | breaker open until next UTC midnight *(reset time unverified, so prefer header-driven)*; zero OpenDota calls until then; parse retries **deferred**, not counted |
| OpenDota `remaining-minute ≤ 0` | breaker open 60 s |
| OpenDota 5xx / timeout ×3 | breaker open 5 min, then one probe |
| Logger throws | `catch (\Throwable)` everywhere; never log inside `try`; log channel `permission => 0664` |

Fallback order for details: **Steam seq → OpenDota → backoff → gave_up + alert.** Parse/AI: OpenDota only. When the breaker is open, losses get `parse_status = 'skipped'` so `ChallengeReviewGuardService` isn't blocked by a permanent `pending`.

---

## 5. Migration plan (each step ships alone)

| # | Step | Schema | Rollback |
|---|---|---|---|
| 1 | Fail-safe logging: `Throwable` catches, logging moved out of `try`, dispatches wrapped, log permission 0664 | none | revert |
| 2 | Dedupe discovery by `steam_id`; keep every member row for notification (ids 1/16 = same player on two destinations, unique key is `(steam_id, destination)`) | none | revert |
| 3 | `match_fetch_attempts` + backoff. **This alone stops the quota burn**, but latency stays at hours | +1 table | `DOTA_FETCH_BACKOFF=false` |
| 4 | Steam seq fetch + mapper, behind `DOTA_DETAIL_SOURCE=steam_then_opendota` (default `opendota`). Includes `matches:compare-sources` shadow diff on 50 stored matches before flipping | +2 columns | flip env back |
| 5 | `provider_circuits` + OpenDota breaker around details, parse, constants sync | +1 table | revert |
| 6 | Benchmark top-up command + `skipped` parse status + guard fix | none | revert |
| 7 | Stall alert to admins (no new row for N hours while Steam history shows newer matches; breaker open; gave_up) | none | revert |

Steps 1+2+3+4 together restore notifications. 5–7 harden.

### Backfill
- Lower bound comes from the DB (`MAX(match_timestamp)`), not from the literal "22:45". The brief's times don't reconcile: 9089830206 ended at 21:18 WIB, which is before the stated last-recorded 22:45, but its id is higher than 9089441201. 22:45 is probably `created_at`.
- `matches:backfill --since=<ts> --dry-run` pages `GetMatchHistory` per distinct `steam_id` (`start_at_match_id`) back to the bound, fetches each via the Steam seq call, and inserts with `data_source='backfill'`. It takes the same mutex as `matches:check`.
- Notification and challenge behavior for backfilled matches: **decision pending (Q3, Q4).**

### Duplicate suppression
- `dota_matches.match_id` is unique, and dispatch happens only after an insert that wins. A losing insert catches `UniqueConstraintViolationException` and does nothing.
- One row produces one message per destination (already grouped in `ProcessMatchNotification`).
- Existing gap: if every channel fails, `notified_at` stays null and nothing retries. Out of scope here; listed in section 7.

## 6. Test plan (Pest, `Http::fake()`)

- Steam seq 200 fixture (real 9089830206 payload) → mapper produces every key `buildRelevantMatchData` produces; anonymous `4294967295` doesn't match a member.
- Steam seq returns another match first → rejected, falls through to OpenDota.
- Steam 500 / `ConnectionException` → OpenDota is called; both fail → attempt row with `next_attempt_at`; second run inside the window sends **no** HTTP for that match.
- OpenDota 404 ladder → `gave_up` after the last step, alert sent once.
- OpenDota 429 daily → breaker open; the next tick sends zero requests to `api.opendota.com` (`Http::assertNotSent`); losses get `skipped`.
- Header `X-Rate-Limit-Remaining-Day: 0` on a 200 → breaker opens without a 429.
- Logger throws `UnexpectedValueException` → command exits 0 and later matches still get processed.
- Same `steam_id` on two member rows, same match → one row, `ProcessMatchNotification` dispatched once; a re-run doesn't dispatch again; a simulated concurrent insert is swallowed.
- Restart after a crash mid-batch → only unprocessed ids are fetched (resume via `dota_matches` + attempts, no cursor).
- Fantasy ranking with empty `benchmarks` → behavior per Q2.

Manual end-to-end (once, real APIs, `APP_ENV=local`, so `dota.message_enabled=false`): run `matches:compare-sources` on 10 stored matches, then `matches:check 9089830206` with the Steam source, then `matches:backfill --dry-run`. In prod, time match end → WhatsApp/Telegram message for one real match and confirm one row and one message per destination.

## 7. Open questions / not verified

- Steam `GetMatchHistory` visibility lag after match end: not measured. This sets A′/D latency.
- OpenDota ingest lag in general: one sample (4–5 h). It might be worse today than usual.
- Whether Valve hides some matches (high MMR) from the seq endpoint: unverified. The OpenDota scanner comment hints at it. The OpenDota fallback covers it.
- OpenDota day-counter reset time and whether 404s are billed with a key (brief says no).
- Production facts (members, counts, crontab, quota headers): from the brief.
- Out of scope but noticed: `QUEUE_CONNECTION=sync` ignores `->delay()` in `RequestMatchParse` / `RetryMatchParse`, so parse retries run back-to-back *(framework behavior, not tested)*. 2,032 `failed` parse rows are mostly "insufficient members" (`RequestMatchParsesCommand.php:79-89`), not errors. `notified_at` has no retry.

## 8. Decisions

| # | Decision | Status |
|---|---|---|
| Q1 | Match data comes from OpenDota only (option B); Steam is used for discovery only | **decided 2026-11-15** |
| Q2 | Economy Percentile handling | moot: OpenDota provides `benchmarks` |
| Q3 | Backfill sends messages with a "late" label for matches that ended ≤ 24 h ago; older ones are inserted silently | decided |
| Q4 | Backfilled matches are scored only for challenge days not yet reviewed; reviewed days stay closed | decided |
| Q5 | Member rows 1 and 16 are one player on two destinations; both rows stay, Steam is polled once per `steam_id` | decided |
| Q6 | 404 ladder 1, 2, 3, 5, 10, 15, 30 min, then hourly up to 24 h, then `gave_up`, no alert (≤ ~30 calls/match, ≤ ~660/day) | decided |
| Q7 | Free tier, no API key; revisit only if `gave_up` alerts become frequent | decided |
| Q8 | Match details have priority; new `/api/request` parse calls stop when `remaining_day < 500`; stopped parses are deferred, not failed | decided |
| Q9 | After 30 min of 404, call `/api/request/{id}` once per match (cost 10), **only if a one-off test shows it makes OpenDota store the match** | decided, needs verification |
| Q6b | First OpenDota request waits until ~3 min after match end (`start_time + duration`; when only `start_time` is known from Steam history, the first attempt happens on discovery and the ladder handles the rest). Expected volume ≤ 100 matches/day → ~100–200 detail calls/day | decided |
| Q10 | No outage alerts. Failures stay silent (log only); `gave_up` just stops retrying. Migration step 7 and every "alert" in sections 4–6 are dropped | decided |

Under B, migration steps 1, 2, 3 and 5 apply. Step 4 (Steam seq source) and the benchmark top-up in step 6 drop out. Step 3 uses the Q6 ladder and adds the Q9 nudge behind a flag (`DOTA_OPENDOTA_NUDGE`, default off until verified).
