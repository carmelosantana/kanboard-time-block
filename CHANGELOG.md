# Changelog

## 1.1.1 — 2026-12-11

- The task panel opens and closes like its neighbours.
- Clear is a plain button.

## 1.1.0 — 2026-11-30

- Use Harbor 2.3.0 color tokens for the task panel and board badge, with the
  existing colors as fallbacks. Keep the sitewide badge stylesheet within 1.5 KB.

## 1.0.1 — 2026-11-22

- Board badge loads every time block on the board in one query instead of two
  metadata reads per task (600 queries for a 300-task board → 1). Kanboard #7284.

## 1.0.0 — 2026-07-10

- Initial release.
- One planned start+end time block per task, stored as task metadata
  (`timeblock_start` / `timeblock_end`) — distinct from `date_due` and
  `date_started`.
- Task-page panel to set / edit / clear the block (write-ACL + CSRF gated).
- Board-card badge showing the block start.
- Contributes `timeblock-<id>` events to CalendarPlugin's week/day views via
  the shared `calendarEventSources` hook (recommends CalendarPlugin >= 1.2.0).
