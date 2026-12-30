# Transactions and concurrency

What happens when two requests, commands or workers change the maintenance state at the same time (REQ-RUNTIME-003).
Checked against the code of 1.19.0.

- [Summary](#summary)
- [Write paths](#write-paths)
- [Storage writes](#storage-writes)
- [Cached reads](#cached-reads)
- [Conflict codes](#conflict-codes)
- [Host options](#host-options)
- [Tests and CI](#tests-and-ci)
- [Residual risks](#residual-risks)

## Summary

- The state is one record (a file, or one database row). Each change loads it, modifies it and replaces it. There is no
  version check and no lock around the three steps: **the last write wins**.
- A state write is complete or absent: readers never see half a state. With the filesystem backend and
  `storage.history.max_age_days`, the history file is rewritten in place: a process killed during the rewrite can lose
  entries.
- The state and its history entry are two separate writes, not one transaction.
- The bundle does not answer 409. A write that loses a race is replaced, not refused.

## Write paths

All of them go through `MaintenanceManager`, except the copy command. "State, then history" means: `save()`, then
`append()`, then the event.

| Path | Transaction | Concurrency control | Conflict answer |
| --- | --- | --- | --- |
| Panel **Enable**, `nowo:maintenance-mode:enable`, `enable()` | State, then history: one storage write each | None: last write wins | None |
| `nowo:maintenance-mode:enable --until` | Two changes: `enable()`, then `schedule()` | None: last write wins; another change may land between the two | None |
| Panel **Disable**, `nowo:maintenance-mode:disable`, `disable()` | State, then history | None: last write wins | None |
| Panel message | State, then history | The state is read again just before the write; nothing is written when maintenance is off by then. This narrows the race, it is not a lock | A warning flash when maintenance is off |
| Panel **Schedule**, `schedule()` | State, then history | None: last write wins. The state is read again to decide who started the running window | None |
| Panel clear schedule, `clearSchedule()` | State, then history | As `schedule()` | None |
| `update()` | State, then history | None: last write wins | None |
| `nowo:maintenance-mode:tick`, `applySchedule()` | State, then history | The state is read again and compared before the save; a changed state is left alone. This narrows the race, it is not a lock | The tick writes nothing; the next one evaluates again |
| `nowo:maintenance-mode:storage:copy-to-database`, state | One transaction | Insert only: the primary key refuses a second row | Nothing copied; an existing state is never overwritten |
| `nowo:maintenance-mode:storage:copy-to-database`, history | One transaction for the guard row and all the entries | The guard row (`id = history_copied`) has a unique key, and the history table must be empty | Nothing copied |
| `nowo:maintenance-mode:storage:copy-to-database --create-tables` | No transaction of its own | Looks for the missing tables, then creates them; no lock | The database error of the second `CREATE TABLE` |

The panel login writes only to the session and to the `cache.app` pool (attempt counters), not to these storages. See
[SECURITY.md](SECURITY.md).

## Storage writes

| Write | `filesystem` backend | `doctrine` backend |
| --- | --- | --- |
| State `save()` | Temporary file, then `rename()` | One upsert of the row `default` in one transaction (`ON CONFLICT` on PostgreSQL and SQLite, `ON DUPLICATE KEY UPDATE` on MySQL and MariaDB) |
| History `append()` | Append under an exclusive file lock | One `INSERT` in one transaction |
| History retention (`storage.history.max_age_days`) | Rewrite of the file under an exclusive file lock | A separate step after the entry is committed: deletes by primary key, at most 500 entries. A failure is logged and the next entry tries again |

With the `doctrine` backend:

- A deadlock on the state save is replayed once, unless the caller already had a transaction open.
- Any other transient failure (a lock wait timeout, a second deadlock) leaves the storage as
  `Nowo\TransactionContract\TransientStorageFailure`. The bundle does not catch it in the panel or in the commands.
- Concurrent history entries are separate rows, so all of them are kept.

Events are dispatched after both writes returned. If the caller has its own transaction open on the same connection, the
listeners run before that commit.

## Cached reads

Only the request listener reads through the cache (`storage.state_cache`). Every write path reads the storage itself, so
a cached state is never written back to the storage. A worker that did not make the change serves the old state for at
most `ttl` seconds (5 at most, 0 turns the cache off). A read that started just before a change can put the old state back
in the cache, also for at most `ttl` seconds.

## Conflict codes

| Code | When | Answer of this bundle |
| --- | --- | --- |
| `CONFLICT_001` | The change was not saved because of a concurrent one | Not produced |
| `CONFLICT_002` | Part of the work was saved before the conflict | Not produced |

A `TransientStorageFailure` reaches the host application. When the host registers the Symfony bundle of
`nowo-tech/transaction-doctrine` and sets `conflict_response.map_transient_failures: true` (off by default), that bundle
answers it with its conflict response.

## Host options

| Option | Effect on concurrency |
| --- | --- |
| `storage.backend: doctrine` | One state for several hosts or pods, see [USAGE.md](USAGE.md#several-hosts-or-pods) |
| `storage.state_cache.ttl` / `pool` | How long another worker may serve the previous state |
| `storage.state_storage` | Your own storage, for example with a row lock or a version column, see [USAGE.md](USAGE.md#custom-storage-transactions-and-concurrency) |
| `storage.on_error` | What the request listener does when the state cannot be read; it does not apply to writes |

Run `nowo:maintenance-mode:tick` on one node, and `--create-tables` from one process.

## Tests and CI

- `DoctrineMaintenanceStateStorageTest`: a first save that meets the uncommitted row of another connection, the single
  replay after a deadlock, no replay inside the caller's transaction, `saveIfAbsent()` never overwrites.
- `DoctrineMaintenanceHistoryStorageTest`: two concurrent entries with retention both commit, a failed retention step
  never fails the entry, the history is imported once.
- `MaintenancePanelControllerMessageRaceTest`: a disable, a schedule edit or an enable between the two reads of the panel
  message action.
- The CI job "Databases" runs on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16. The tests with two writers are skipped on
  SQLite, which has one writer.

No test covers two concurrent changes of the state through the manager, because the result is last write wins.

## Residual risks

Accepted and documented, also in [USAGE.md](USAGE.md#known-limitations):

- **A concurrent change can be lost.** Two operators who act at the same moment both see success, and the state is the one
  written last. Both actions stay in the history. The panel shows the effective state.
- **The state can be saved without its history entry** when the history write fails after the state write. The exception
  is visible, the change stays, and no event is dispatched.
- **Two concurrent ticks can record the same transition twice.**
- **Two concurrent `--create-tables` runs** can make one fail because the table already exists. Run the command again.
