# 01 — Event match handling (Midway of Madness)

Dota 2's Cosmic Chaos event (Dark Carnival Act II, Dec 2026) added a 4-player PvE
co-op mode, **Midway of Madness**. Those matches reach us like any other match, but
their stats are meaningless for our PvP aggregates (every player has 0 kills, score
like 0–17, only 4 players all on Radiant). This plan keeps non-general matches out
of all stat aggregates and gives event matches their own notification message.

Sample match: https://api.opendota.com/api/matches/9116112145
(`game_mode` 19, `lobby_type` 12, per-player `custom_game: {team, winner}`).

## Decisions (settled in grilling session)

1. **Classifier — whitelist.** A match is *general* only when
   - `game_mode` ∈ {1 All Pick, 2 Captains Mode, 3 Random Draft, 4 Single Draft,
     5 All Random, 16 Captains Draft, 18 Ability Draft, 22 Ranked All Pick, 23 Turbo}, **and**
   - `lobby_type` ∈ {0 public, 7 ranked} — checked only when `lobby_type` is present
     (matches stored before this change have no `lobby_type`; no backfill).
   Everything else is *non-general*. Turbo and Ability Draft stay general.
2. **One home for game modes.** A `GameMode` enum (`app/Enums/GameMode.php`) owns the
   id → name map and the general whitelist. The three duplicated
   `getGameModeName()` maps (`ProcessMatchNotification`, `NormalizerAgent`,
   `OpenAiService`) are replaced by it. `DotaMatch` gets `isGeneralMatch()` and
   `isMidwayOfMadness()` (`game_mode === 19`).
3. **Ingest stores more.** `match_data` gains `lobby_type`; each player gains
   `custom_game` (raw object or null). Both `MatchIngestService::buildRelevantMatchData()`
   and the overwrite in `CheckParseStatus` must keep them.
4. **Outcome for event matches.** `DotaMatch::matchOutcome()` prefers the member's
   `custom_game.winner` when present; falls back to `radiant_win` otherwise.
5. **Non-general matches are excluded from:**
   - every stat in `matches:weekly-summary`;
   - daily challenges (`ChallengeProgressService::processMatch()` returns early);
   - parse + AI analysis (`parse_status` stays `null` at ingest; `CheckParseStatus` /
     `AnalyzeMatchWithAI` also bail out defensively).
6. **Non-general matches still:** get notified (`notified_at` set as usual) and count
   toward daily playtime reminders (`DailyReminderCommand`, `getTodayMatchCountForMembers`).
7. **Weekly footnote.** When the week (for that destination's members) has
   Midway matches, Team Stats gets one extra line:
   `🎪 +N laga Midway of Madness (xW/yL), tidak dihitung`.
   (Only `game_mode` 19 is counted in the footnote; other non-general modes are silently excluded.)
8. **Notification routing** in `ProcessMatchNotification`:
   - general → unchanged;
   - `game_mode` 19 → Midway message (below);
   - other non-general → the normal template **without** fantasy MVP, highlights and chart.

## Midway of Madness message

Hard-coded template, no AI. Same markup conventions as the existing
`formatMessage()` (`**bold**`, `__italic__`; Telegram escaping happens where it does today).

```
🎪 **MIDWAY OF MADNESS**
__(40 menit · 3 member + 1 random)__

✅ Lolos. Cogliacci rugi bandar hari ini.

🎟️ **Badut Jowo**
- **Andi** (Axe) — ☠️ 6 · ⚔️ 8k · 💉 5.4k
- **Budi** (Dazzle) — ☠️ 0 · ⚔️ 12.2k · 💉 1.3k
- **Cici** (Sniper) — ☠️ 4 · ⚔️ 11k · 💉 2.7k

📜 **Catatan Belakang Panggung**
🪦 **Langganan Respawn** — Axe (6×)
🩹 **BPJS Karnaval** — Axe (5.4k heal)
🔨 **Algojo Wahana** — Dazzle (12.2k dmg)
```

### Rules

- **Subtitle:** `{duration} menit · {m} member` and, when `players` has more entries than
  members, ` + {k} random` (k = players − member players).
- **Result line:** always prefixed `✅ ` (win) or `❌ ` (loss). Win/loss = members'
  `custom_game.winner`, falling back to `DotaMatch::outcome`.
- **Override precedence** (first match wins, replaces the normal pool):
  1. win **and** total member deaths = 0 → `no_deaths` pool
  2. loss **and** duration < 10 min → `short_loss` pool
  3. duration > 45 min (any result) → `long` pool
  4. otherwise → `win` / `lose` pool
- **Cast heading:** random from `Para Pemeran` / `Para Badut` / `Badut Jowo`.
- **Cast lines:** members only, ordered by `player_slot`.
  `- **{member name}** ({hero}) — ☠️ {deaths} · ⚔️ {hero_damage} · 💉 {hero_healing}`
  Numbers use the same k-notation as `WeeklySummaryCommand::formatNumber()` (8k, 12.2k).
- **Backstage notes:** members only; each award names the **hero**, not the player.
  An award is hidden when no member has a value > 0. The whole section (heading included)
  is hidden when all three awards are hidden. Ties → first in cast order.
  - 🪦 most deaths → `{hero} ({n}×)`
  - 🩹 most healing → `{hero} ({x} heal)`
  - 🔨 most hero damage → `{hero} ({x} dmg)`
- **No footer**, no chart image, no fantasy MVP, no highlights.
- **Randomness is injectable** (e.g. a picker callable / seeded `Random\Randomizer`) so
  tests can pin a choice.

### Line pools

`{m}` = duration in minutes.

**win**
- Lolos. Cogliacci rugi bandar hari ini.
- Menang. Monsternya disuruh lembur besok.
- Selamat sampai pintu keluar. Souvenir boleh dibawa pulang.
- Menang tipis. Yang penting nggak jadi atraksi baru.
- Menang. Ringmaster lagi ngitung ulang budget.
- Beres. Bogg Shuggoth batal makan malam.

**lose**
- Kalah. Silakan antre beli karcis lagi.
- Rontok. Pertunjukan lanjut tanpa kalian.
- Tumbang semua. Cogliacci nambah stok mayat.
- Mati berjamaah. Ringmaster tepuk tangan pelan.
- Kalah. Karcis nggak bisa di-refund.
- Nggak kuat. Pulang aja, besok kerja.

**no_deaths** (win, 0 member deaths)
- Nol kematian. Cogliacci salah setel tingkat kesulitan.
- Nggak ada yang tumbang. Tim medis karnaval nganggur.
- Zero death. Monster karnavalnya masih magang.

**short_loss** (loss, < 10 min)
- Cuma {m} menit. Karcisnya belum sempat disobek.
- {m} menit doang. Lebih lama loading-nya.
- Baru {m} menit udah diusir.

**long** (> 45 min)
- {m} menit di dalam. Satpam karnaval udah ganti shift.
- {m} menit. Kalian nyasar atau betah?
- {m} menit. Cogliacci aja udah ngantuk.

**cast heading**: Para Pemeran · Para Badut · Badut Jowo

**award titles**
- 🪦 deaths: Tumbal Karnaval · Langganan Respawn · Karcis Terusan Mati
- 🩹 healing: Petugas P3K · Tukang Tambal Nyawa · BPJS Karnaval
- 🔨 damage: Tukang Gebuk · Algojo Wahana · Perusak Properti

## Work breakdown

Test-first throughout (write the failing test, then the code). Run `php artisan test`
for touched areas and `vendor/bin/pint --dirty` before finishing.

### Phase 1 — Foundation (one agent, must land first)

- `app/Enums/GameMode.php`: names for ids 0–23 (use `ProcessMatchNotification`'s list as
  the source of truth: 22 = "All Pick Ranked"/"Ranked All Pick", 23 = "Turbo", 19 = "Event"),
  `GameMode::nameFor(?int)`, `GameMode::isGeneral(?int $gameMode, ?int $lobbyType)`.
- Replace the three `getGameModeName()` copies with the enum.
- `DotaMatch::isGeneralMatch()`, `DotaMatch::isMidwayOfMadness()`.
- Ingest: `lobby_type` in `match_data`, `custom_game` per player — in
  `MatchIngestService::buildRelevantMatchData()` and `CheckParseStatus`.
- `DotaMatch::matchOutcome()` prefers `custom_game.winner`.
- `MatchIngestService::store()`: `parse_status` is `null` for non-general matches.
- `DotaMatchFactory`: a state for a Midway match (shape of the sample match).
- Tests: enum whitelist/lobby rules, outcome from `custom_game`, ingest keeps new fields,
  no parse for event matches.

### Phase 2a — Exclusions (parallel with 2b)

Files: `WeeklySummaryCommand`, `ChallengeProgressService`, `CheckParseStatus`,
`AnalyzeMatchWithAI`, their tests.
- Weekly summary: filter out non-general matches before all stats; add the Midway footnote
  under Team Stats (per destination member set). If a destination has only non-general
  matches that week, treat it like "no matches" and skip sending.
- Challenges: early return for non-general matches.
- Parse/AI: defensive early return for non-general matches.

### Phase 2b — Notifications (parallel with 2a)

Files: `ProcessMatchNotification`, new `app/Services/Notifications/MidwayOfMadnessMessage.php`
(or similar), their tests.
- Routing per decision 8.
- Midway message per the spec above.
- Other non-general modes: existing template minus MVP / highlights / chart.

### Phase 3 — Verify (main session)

Full `php artisan test`, Pint, diff review against this plan.
