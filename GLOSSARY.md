# Dota Match Result

Tracks Dota 2 matches played by a group of friends and posts results, rankings and challenges to their WhatsApp and Telegram groups.

## Language

**Player**:
A real Dota 2 account, identified by its Steam id.
_Avoid_: User, account

**Member**:
A Player registered to one Destination. One Player can be several Members, one per Destination.
_Avoid_: Player (when you mean the registration), subscriber

**Destination**:
The chat platform a Member's notifications go to (WhatsApp or Telegram).
_Avoid_: Channel, platform

**Discovery**:
Finding the ids of new matches that tracked Players played. It tells you nothing about the result.
_Avoid_: Polling, match check

**Match details**:
The full result of a match (winner, scores, per-player stats, benchmarks). It always comes from OpenDota.
_Avoid_: Match data (that's the stored subset), match info

**Ingest lag**:
The time between a match ending and OpenDota being able to return its Match details.
_Avoid_: Delay, parse time

**Parse**:
OpenDota's replay analysis of a match, requested for qualifying losses and used by the AI analysis. It's separate from Match details.
_Avoid_: Fetch, ingest

**Backfill**:
Re-inserting matches that were missed during an outage, after the fact.
_Avoid_: Resync, catch-up

**Late notification**:
A match result message sent for a backfilled match, labelled as late.
_Avoid_: Delayed message
