# Testing the pitch engine

Three levels, from cheapest to most realistic. All commands run from the
repository root.

## Level 1 — Rules only (any machine with PHP 8, no database)

```
php tests/pitch_rules_test.php
php tests/pitch_eligibility_test.php
php tests/pitch_allocator_test.php
```

Each prints one PASS/FAIL line per check and ends with "All tests passed."
(exit code 0) or "N test(s) failed." (exit code 1).

Ask the rules about one vehicle:

```
php tests/try_vehicle.php 6.2 10        # declared length, Corrente
php tests/try_vehicle.php 7.0 10 44     # why is pitch 44 yes or no?
```

## Level 1b — Hand-made scenarios without a database (any OS, incl. Windows)

```
php tests/scenario_demo.php            # all four scenarios
php tests/scenario_demo.php basics     # one
```

Same situations as Level 2, built in memory. The output shows, per
reservation, the pitch the engine chose next to the pitch worked out by hand,
with PASS or FAIL. It skips only the reading of rows from MySQL.

PowerShell note: the `VAR=value command` syntax of the examples below is bash
only. In PowerShell set the variable first:
`$env:GESTIONALE_ROOT = "$PWD\dev\.root"; php app/includes/pitch_engine.php`.
The dev scripts (`dev/setup.sh`) are bash: on Windows use WSL.

## Level 2 — Hand-made scenarios (needs the dev database)

Requirements: MariaDB/MySQL and bash (Linux, macOS, or WSL on Windows). See
README, "Development environment". Once per machine: `dev/setup.sh`.

Load a scenario, then run the engine dry run:

```
php dev/scenario.php basics
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php
```

All reservations arrive tomorrow at 14:00. Lengths are declared lengths.
The expected pitches below were worked out by hand from
`docs/auto_piazzola_rules.md`.

### basics

| Code | Declared | Corrente | Nights | Effective | Expected | Why |
|---|---|---|---|---|---|---|
| SC-E | 8.0 | 10 | 4 | 8.0 | 17 | longest stay goes first; only 9 m pitches fit; 17 and 30 are the furthest (rank 0), lowest number wins |
| SC-A | 5.4 | 4 | 3 | 5.5 | 7 | 5.5 m class; 7, 33, 42 tie on distance, lowest number wins |
| SC-C | 6.2 | 10 | 2 | 6.5 | 4 | power vehicle: priority pitch of its own class (pitch 4) |
| SC-D | 7.6 | 4 | 2 | 7.6 | 30 | 17 is taken by SC-E, so the other furthest 9 m pitch |
| SC-B | 5.4 | 4 | 1 | 5.5 | 33 | shortest stay is served last; 7 is taken |

### group

| Code | Declared | Expected | Why |
|---|---|---|---|
| SC-G1 | 8.0 | 17 | first of the group takes the furthest 9 m pitch |
| SC-G2 | 7.6 | 16 | same name, same dates: the 9 m pitch beside 17 |

### blocked

A guest on site holds pitch 17 until the day after tomorrow. A human fixed
pitch 30 for SC-H on tomorrow's dates (SC-H is not moved and is not listed).

| Code | Arrival | Expected | Why |
|---|---|---|---|
| SC-N1 | tomorrow | 3 | 17 and 30 are blocked; next furthest rank is 1, lowest number among 3, 16, 29 |
| SC-N2 | in 4 days | 17 | the guest has left, 17 is free again |

### overload

Twelve 7.6 m vehicles, two nights, the same dates. Only eleven 9 m pitches
exist. Expected: eleven get a pitch in the order 17, 30, 3, 16, 29, 2, 15,
28, 1, 14, 27 (furthest first), and one gets none with the reason
"no eligible pitch free". Processing order inside a tie is alphabetical by
group name ("Overload 10" sorts before "Overload 1"), so "Overload 9" is the
one left out.

Restore the random data afterwards: `dev/setup.sh --reset`.

## Level 3 — Random data and stress

Windows PowerShell: `.sh` files cannot be run (Windows asks which app should open
them). To refill the dev database with fresh fake data without bash, with the
database running and `dev\.root\db.env` present:

```
php dev/seed.php dev\.root\db.env
```

This empties and refills the reservation and guest tables and the engine's
bookkeeping table. It does not create the database or tables; that was done by
`dev/setup.sh` the first time. Where bash exists (Linux, macOS, WSL):

```
dev/setup.sh --reset
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --only-open
```

Check the last line: "Integrity check: OK". Read the "reason" column and ask
whether you would have chosen the same pitch.

## Level 4 — See the result on the map (dev database only)

Linux, macOS, WSL (bash):

```
php app/includes/pitch_engine.php --write     # save the decisions into prenotazioni.Piazzola
dev/run.sh                                    # then open http://localhost:8080/php/login.php
```

Windows PowerShell (`dev/run.sh` is bash and does not run there). Replace
`--write` steps as above, then start the server with either command set:

```
$env:GESTIONALE_ROOT = "$PWD\dev\.root"
$env:GESTIONALE_CONFIG_JSON = "$PWD\dev\.root\reservations\app\config2.json"
php -S localhost:8080 -t main dev/router.php
```

or the script that does the same with safety checks:

```
powershell -ExecutionPolicy Bypass -File .\dev\run.ps1
```

The server keeps running in that window until Ctrl+C: use a second window for
other commands. In the first window, the same `$env:GESTIONALE_ROOT` line is
needed before `php app/includes/pitch_engine.php --write`.

Log in (dev / dev-password), open "Mappa" and pick a date with the date field:
the engine's reservations appear on their pitches. Run `--write` again: it must
change nothing ("12 unchanged"). Remove the engine's pitches with:

```
php app/includes/pitch_engine.php --undo
```

How it protects your data: `--write` and `--undo` refuse any database that is not
on localhost with a name ending `_dev`; the update only matches rows whose pitch
is still what the engine read, so a pitch changed by hand is skipped; everything
is one transaction under a lock; a pitch edited by hand afterwards makes that
reservation fixed (never moved again). Writing to the production database is Step 3
and does not exist yet.

Note: `mappa.php` itself moves past arrival times of reservations to "now + 5
minutes" every time it loads. Reservations with an arrival in the past therefore
change in the dev database when you view the map.

## Level 5 - Frozen pitches (kept out of the automatic assignment)

Background: README, "Frozen pitches". The manager freezes a pitch for a period from the
sidebar of the map; the engine then gives it to nobody and moves the reservations already
on it to other pitches (the pitch is emptied).

Without a database (store, validation, fail-closed, effect on the allocator):

```
php tests/pitch_freeze_test.php
```

In the browser, on the dev database (bash; for PowerShell see Level 4 for the server command):

```
dev/setup.sh --reset
dev/run.sh                      # open http://localhost:8080/php/login.php  (dev / dev-password)
```

1. Open "Mappa". Click the red tab "Esclusioni" on the right edge: the sidebar opens.
2. Click a pitch that has a guest. The pitch is ticked in the "Piazzole" dropdown and the
   dates fill with the guest's (Dal = arrival, Al = departure, escluso). Open the dropdown to
   tick more pitches if you want the same period for several. Press "Escludi piazzola".
   Expected: green message, the list shows the entry, and the tab counter becomes 1. The map
   itself shows no visual change; hovering the pitch shows a tooltip with the note.
3. Change the map's date/time field to a moment outside the period: the tooltip disappears;
   back inside the period: it returns. At 00:00 of the "Al" date it is already gone (the end is excluded).
4. Tick "Fino a riattivazione" for another pitch: no end date is needed. Reload the page:
   both entries are still there (they are stored in `dev/.root/pitch_freezes.json`).
5. Pitches frozen "Fino a riattivazione" are red in the dropdown (and can still be ticked to add a second rule).
   Pitches 45-49 behave like all the others: they are red only because `dev/setup.sh` created their five permanent
   freezes; remove one with "Riattiva" and its chip turns grey, and the engine may fill that pitch.
6. Press "Riattiva" on an entry and confirm: it disappears from the list and the file, and the
   pitch becomes selectable again.
7. Bulk reactivation: click two or three entries in "Esclusioni attuali": each turns blue (click again to
   deselect; Tab + Space/Enter work too). The button "Riattiva selezionate (N)" becomes active;
   "Seleziona tutte" selects every entry and then reads "Deseleziona tutte". Press the button: ONE
   confirmation window lists the entries (pitch, rule, period, note). Cancel: nothing changes. Confirm:
   all the selected entries disappear together from the list and the file. Expired entries can be
   selected too; the window then says they are deleted, not reactivated. The "Riattiva" button of a row
   still works alone and does not select the row.
8. Click anywhere on the "Dal" or "Al (escluso)" field (not only on the calendar icon): the calendar opens.

"Alloca piazzole" button (needs the dev database: `dev/setup.sh`, then `dev/run.sh`; log in as dev / dev-password):

1. Open "Mappa". Under "Piazzole libere" the orange button reads `Alloca piazzole`. In the "Esclusioni" panel the five
   entries for 45-49 are listed (note "Uso proprio").
2. Click it. The button is disabled for a few seconds, then a green check mark appears next to it and dissolves within
   5 seconds. `SELECT status, dry_run FROM auto_assign_log ORDER BY id DESC LIMIT 1;` shows `ok`, `0`. Reservations
   that had no pitch now have one, none on 45-49. The map repaints by itself, with no page reload: pick a moment
   a day ahead before clicking, and the number in "Piazzole libere" and the guests shown change right after the click.
3. Break `dev/.root/gestionale_data/pitch_freezes.json` by hand (`{ broken`) and click: a red cross appears and the reason
   shows in red under the button; the audit row says `error`. Restore the file.
4. Set `AUTOASSIGN_ENABLED=0` in `dev/.root/automation.env` and click: red cross, "Motori disattivati". Set it back to 1.
5. Set `AUTOASSIGN_DRY_RUN=1` and click: green check mark plus the note "Giro di prova"; nothing is saved. Set it back to 0.

Run after saving a guest (`registra.php`, `edit.php`; needs the dev database, `AUTOASSIGN_ENABLED=1`, `AUTOASSIGN_DRY_RUN=0`):

1. Note `SELECT MAX(id) FROM auto_assign_log;`. Register a guest from "Registra" and submit. The page goes to the guest list
   after a few seconds and `auto_assign_log` has a new row with status `ok`. Open "Mappa": the guest is on the pitch you chose
   and the reservations around it have been re-allocated, without pressing "Alloca piazzole".
2. Open that guest with the edit button, change the departure date and save: another new row in `auto_assign_log`.
3. Set `AUTOASSIGN_ENABLED=0` and save an edit: the guest is saved, no new row. Set it back to 1.
4. Set `AUTOASSIGN_DRY_RUN=1` and save an edit: the guest is saved, a new row with `dry_run` = 1, no pitch changes. Set it back to 0.
5. Break `dev/.root/gestionale_data/pitch_freezes.json` (`{ broken`) and save an edit: the guest is STILL saved and the page still
   goes to the guest list; the audit row says `error` and the reason is in the server log. Restore the file.
6. Hold the engine lock from a second mysql session (`SELECT GET_LOCK('auto_assign', 0);`, keep the session open) and save an edit:
   the guest is saved at once, no new row, the server log says `engines run ended as 'busy'`. Release it with `SELECT RELEASE_LOCK('auto_assign');`.

Effect on the engine (dry run, nothing is written). Run it before and after freezing a free
pitch for the dates of a reservation that was given that pitch:

```
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --changes-only
```

Expected: the line "Frozen pitch N from ..." appears under "Fixed stays", the fixed count rises
by one, and that pitch is no longer chosen for stays in the frozen period.

Reservation already on a frozen pitch (the pitch is emptied: the reservation is moved, whatever the kind of freeze):

```
mariadb gestionale_dev -e "UPDATE prenotazioni SET Piazzola = 17 WHERE id_prenotazione = 9"
php app/includes/pitch_engine.php --changes-only      # id 9 (an 8 m vehicle) fits 17: it is not listed as moved
# freeze pitch 17 in the sidebar for id 9's dates (today and tomorrow is enough), then:
php app/includes/pitch_engine.php --changes-only      # id 9 is listed as MOVED off 17 (to 30 or 3)
php app/includes/pitch_engine.php --show-fixed        # id 9 is NOT listed as fixed
```

Repeat with the same pitch frozen "Fino a riattivazione": every reservation on it is moved, whatever its dates. Then press
"Riattiva" and run again: nothing is forced back to 17; a reservation moves onto it only if that improves the allocation.

Fail closed (the engine must refuse to run on a broken file):

```
echo '{ oops' > dev/.root/pitch_freezes.json
php app/includes/pitch_engine.php --write; echo "exit code: $?"     # exit code 2, nothing written
```

Fix the file or delete it (a missing file means "no freezes"). While the file is broken the
map page shows a red warning and the "Escludi piazzola" button is disabled.

### Level 5b - Weekly freezes ("every Sunday 08:30-14:15")

Background: README, "Frozen pitches", "Weekly repeat". Without a database:

```
php tests/freeze_windows_test.php
```

It checks, for reception 08:30-19:15 and Saturday 31/10, Sunday 01/11: with every pitch closed on Sunday the
Saturday is a full date and Sunday opens at 14:15; closing the eleven 9 m pitches blocks 7.6, 7.8, 8.0 m on
Saturday; a guest sleeping Saturday night on a closed pitch is moved; a guest arriving at 14:15 is not.

With the dev database, the same case through the real engine:

```
php dev/scenario.php sunday
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php
```

The scenario writes a weekly freeze (pitches 17 and 30, Sunday 08:30-14:15) into
`dev/.root/gestionale_data/pitch_freezes.json` and adds three 8.0 m reservations (declared 8.0 m, so only 9 m pitches fit):

| Code | Stay | Pitch now | Expected | Why |
|---|---|---|---|---|
| SC-SU3 | Sunday 14:30 for 2 nights | - | 17 | arrives after the window; 17 is the furthest 9 m pitch |
| SC-SU2 | Sunday 13:00 for 2 nights | - | 3 | inside the window of 17 and 30, and 17 is taken anyway; next rank is 3 |
| SC-SU1 | Saturday 15:00 to Sunday 10:00 | 17 | 3 (MOVED) | the stay overlaps Sunday 08:30-14:15 on 17: a weekly freeze does not hold a guest in place |

Delete `dev/.root/gestionale_data/pitch_freezes.json` afterwards, and `dev/setup.sh --reset` restores the random data.
The map sidebar can be tried by hand: tick "Ripeti ogni settimana", choose the days and the hours, save, then
move the map's date picker to a Sunday at 10:00 and hover pitch 17.

### Level 5c - Street order (the longer the vehicle, the further from the street)

Background: README, "Street order", and `docs/auto_piazzola_rules.md`, R4b. Without a database:

```
php tests/street_order_test.php
```

With the dev database, the manager's friends example through the real engine:

```
php dev/scenario.php street
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php
```

Guests on site close columns A (1-3) and E (27-30) of the 9 m pitches, so only column C (14, 15, 16, 17; 17 is the furthest
from the street) is open. Two friends (same name and dates, 7.6 m) are placed by hand on 17 and 16; a 9.0 m camper arrives
for the same 5 and 3 nights.

| Code | Vehicle | Pitch now | Expected | Why |
|---|---|---|---|---|
| SC-ST3 | 9.0 m camper | - | 17 | the longest vehicle must be the furthest in its column |
| SC-ST1 | 7.6 m (friend) | 17 | 15 (MOVED) | gives up 17 to the camper and stays next to the other friend |
| SC-ST2 | 7.6 m (friend) | 16 | 16 | already next to 15; equal lengths have no preference |

The line "Street order: N pair(s) ..." appears under "Assigned:" only when an inversion could not be removed (no valid swap).
`dev/setup.sh --reset` restores the random data.

## Level 6 - Live: add reservations in the app and watch where they go

In production the engine will be started by the reservations email script (README, Step 4,
not built yet). For testing, a watcher re-runs the engine every few seconds (dev database only).
Three terminals: server, watcher, and one free for commands.

Terminal 1 (server):

```
powershell -ExecutionPolicy Bypass -File .\dev\run.ps1
```

Terminal 2 (watcher; bash/WSL: `dev/watch_engine.sh 5`):

```
powershell -ExecutionPolicy Bypass -File .\dev\watch_engine.ps1
```

Terminal 3, once, to start from a known situation (5 reservations arriving tomorrow 14:00):

```
$env:GESTIONALE_ROOT = "$PWD\dev\.root"
php dev\scenario.php basics dev\.root\db.env
```

Then, in the browser:

1. Mappa: set the date/time field to tomorrow 15:00. Open "Esclusioni", tick pitch 3, tick
   "Fino a riattivazione", press "Escludi piazzola".
2. "Nuova prenotazione": name Rossi 1, Lunghezza 8.0, any plate, arrival tomorrow 14:00,
   departure the day after at 10:00. Leave "Piazzola" empty so the engine's own choice is visible.
   Save.
3. Wait one watcher tick (the terminal prints a `NEW` line), reload Mappa. Rossi 1 sits on 16,
   not on 3 (17 and 30 are taken by Echo and Delta; 3 is frozen).
4. Add Rossi 2 and Rossi 3 the same way: they go to 29 and 2.
5. Reactivate pitch 3 in the sidebar, add Rossi 4: it takes 3.

Without the freeze, step 2 would have given Rossi 1 pitch 3 (lowest number among the equally
good 3, 16, 29). Press Ctrl+C in the watcher terminal when done.

## Level 7 - Blocking dates and lengths (`config2.json`)

Background: README, "Blocking dates and lengths". At the end of every run the engine computes
which dates and lengths the public form must stop offering and, with `--write`, saves them into
the `auto` section of `config2.json` (dev copy: `dev/.root/reservations/app/config2.json`).

Without a database:

```
php tests/pitch_availability_test.php      # the rule, by hand-worked examples
php tests/config_store_test.php            # manual vs auto sections, safe writes, merged view
```

With the dev database. Twelve 7.6 m vehicles for the eleven 9 m pitches, two nights, tomorrow:

```
php dev/scenario.php overload
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php          # dry run: prints the blocks, writes nothing
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write  # saves them into "auto"
```

Expected in the "Availability" part of the output (two periods, six entries):
```
  tomorrow -> the day after (19:16-23:59)   7.6 7.8 8.0 m     the nights slept: the 9 m bucket has no free own pitch
  departure day (09:15-10:00)               7.6 7.8 8.0 m     the twelve guests leave at 10:00: only the 9 m class waits
```
The first line is a NIGHT entry (since 29/11/2026 the default, `AVAILABILITY_NIGHT_ONLY = true`): a window that starts one minute after
reception closes, so a guest who only leaves on a blocked day is accepted. The second is a timed block: the other classes are open from
reception opening, so there is no date-wide arrival range ("Arrival hours limited: 0 day(s)"). Open the file: the `auto` object holds
those six `lengthRestrictions` (all with times); every hand-made key is unchanged. Run `--write` again: "No change ... Only the run time
(updatedAt) was refreshed" (the blocks are identical, only `auto.updatedAt` moves to the new run time, which is what bUI.php shows as
"Ultimo aggiornamento"). (With `AVAILABILITY_NIGHT_ONLY = false` the first entries would carry no times and block the whole day.)

The threshold, in two steps (nine 5.4 m vehicles for tomorrow night block nothing; the tenth does):

```
php dev/scenario.php almost55
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write     # "Length blocks: 0"
php dev/scenario.php almost55-add
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write     # tomorrow (night entry): 5.0 5.2 5.4 m
```

Six vehicles take the 5.5 m pitches (7, 11, 24, 33, 37, 42) and the rest spill onto 18, 20, 4, 13,
26, 39. Together these twelve pitches are the pool of the small vehicles (5.0 to 5.8 m, the manager's rule: they
may spill one class up, not more). After the ninth, 3 of the twelve are free (more than the reserve of 2); after the
tenth, 2, and 5.0 to 5.4 m are blocked (verified on the dev database 29/11/2026: tomorrow night, 19:16-23:59, plus a timed
block 09:15-10:00 on the day the guests leave; the older wording "5.0 to 5.8 m" predates the single ladder rule of 26/11/2026).

Reopening: load a lighter situation and run again; the blocks disappear and the hand-made ones stay.

```
php dev/scenario.php basics
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write
```

In the browser (`dev/run.sh`, log in, open Blocco Date): the section "Blocchi automatici" lists
the engine's blocks read-only; add or remove a hand-made block and confirm: the automatic ones
are still in the file. `http://localhost:8080/reservations/main/config2.php` shows the merged
view the public form receives.

### Live: add bookings "as the form would" and watch the blocks change

The public form refuses a blocked stay in the visitor's browser, so a refused booking never
becomes a row. `dev/add_reservations.php --like-form` does the same check (hand-made and
automatic blocks of `config2.json`, reception hours, arrival time ranges, 9-night maximum) and
inserts only what the form would accept. Plain `add_reservations.php` and the staff form
"Nuova prenotazione" never check blocks.

Three terminals: server (`dev\run.ps1`), watcher (`dev\watch_engine.ps1`, now also prints the
"Length blocks" lines), and one for commands. In the command terminal, arrivals tomorrow 14:00:

```
php dev\add_reservations.php dev\.root\db.env --day=1 --like-form 5.4:4:1 5.6:4:1 7.6:4:2
```

Spec = `length:amps:nights[:name]`. `--time=HH:MM` changes the arrival time. Vehicles with the same
name are one booking: one refused vehicle refuses all of them. Refused lines start with
"REFUSED by the form" and give the reason. Accepted rows get a pitch from the watcher within a few
seconds; watch the "Length blocks" lines appear as a class fills up.

### Arrival hours: the hand-over day

The manager's example: on 30/10 the campsite is full and the engine blocks the date; on 31/10 guests
leave during the day, the last needed one at 16:15, reception is 09:15-19:15. Expected: 31/10 accepts
arrivals only from 16:15 to 19:15, for every length. If a later run sees the space from 14:30, the limit
moves to 14:30. Background: README, "Blocking dates and lengths", item "Arrival hours"; rule:
`docs/auto_piazzola_rules.md`, R6b. The result is the form's own `arrivalTimeRestrictions`, not a length rule.

Without a database (the same situation, hand-worked expected values):

```
php tests/pitch_availability_test.php
php tests/config_store_test.php            # validation and merging with the manager's own ranges
```

With the dev database. Reception hours must be 09:15-19:15 in the dev `config2.json` (the sample now has them;
an older dev copy has 08:00-20:00: change it in Blocco Date, or copy `dev/config2.sample.json` over
`dev/.root/reservations/app/config2.json`). "Today" plays 30/10 and "tomorrow" 31/10:

```
php dev/scenario.php handover
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write
```

The scenario puts a guest on each of the pitches 1-44 (table `registrati`). Fourteen of them leave tomorrow:
pitch 1@11:00, 2@12:00, 3@14:00, 14@16:15 (9 m); 5@10:00, 9@11:30, 12@16:15 (7.5 m); 13@14:30, 23@16:15;
4@12:00, 6@13:00, 8@16:15; 7@11:00, 11@16:15 (5.5 m). The other thirty leave on day 3 at 07:30, before any
reception opens. Nobody is booked. Expected in the output:

```
Dates with no pitch left for any length: 1 (<today>)
Length blocks: 0 period(s), 0 entries.
Arrival hours limited (reception 09:15-19:15): 1 day(s), the same for every length.
  <tomorrow>   arrivals 16:15-19:15
```

Why 16:15 for every length: each class needs 30 % of its pitches empty, i.e. 4 of 12 (5.0-5.8, one shared pool), 5 of 14 (6.0-6.4), 5 of 16 (6.6-6.8), 7 of 22 (7.0-7.4), 4 of 11 (7.6-8.0). By 14:30 none of
them has it; the last pitch each class needs is one of those leaving at 16:15. In the file:
`"arrivalTimeRestrictions": {"<tomorrow>": [{"start": "16:15", "end": "19:15"}]}` inside `auto`, and
`http://localhost:8080/reservations/main/config2.php` shows it in the merged view.

Try the public form's rules (`--like-form` reads the merged view the engine just produced). Only the
last two lines are accepted and add a row; reload the scenario afterwards:

```
php dev/add_reservations.php dev/.root/db.env --day=0 --time=12:00 --like-form 5.4:4:1   # refused: the date is blocked
php dev/add_reservations.php dev/.root/db.env --day=1 --time=09:15 --like-form 5.4:4:1   # refused: outside the allowed ranges
php dev/add_reservations.php dev/.root/db.env --day=1 --time=16:14 --like-form 5.4:4:1   # refused
php dev/add_reservations.php dev/.root/db.env --day=1 --time=16:15 --like-form 5.4:4:1   # accepted
php dev/add_reservations.php dev/.root/db.env --day=1 --time=19:15 --like-form 5.4:4:1   # accepted
```

Then run the engine again (dry run): the two bookings now sit on pitches 7 and 11, so tomorrow the whole 5.0 to 5.8 m
group is blocked for the whole day by the night rule (only 4 and 13 remain in the pool of twelve). The bookings also change
the day after: arrivals 16:15-19:15 on 01/11. Bookings feed back into the hours on every run.

The range follows the data. Five guests announce an earlier departure and the engine is run again:

```
php dev/scenario.php handover            # clean start
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write     # arrivals 16:15-19:15
php dev/scenario.php handover-earlier    # pitches 14, 12, 23, 8, 11 now leave at 14:30
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write     # arrivals 14:30-19:15; config2.json is rewritten
```

Load `handover` again and run `--write` once more to see it return to 16:15. In the browser, Blocco Date,
"Blocchi automatici" lists it as "<date> | arrivi solo 16:15-19:15 (tutte le lunghezze)".

### Your own blocks and deleting automatic ones

Rules: README, "Blocking dates and lengths"; `docs/auto_piazzola_rules.md`, R6c. Without a database:

```
php tests/pitch_availability_test.php      # section "Manager's blocks and deletions"
php tests/engine_availability_test.php     # the real engine on a temporary config2.json: the manager's part stays byte for byte
php tests/config_store_test.php            # autoDismissed: validation, splitting runs, immediate removal on save
```

In the browser, after `php dev/scenario.php handover` and the engine with `--write` (see above):

1. Blocco Date, "Modifica range orari arrivi ATTIVI": add tomorrow 12:00 to 19:15 and press "Conferma modifiche".
   Run the engine (`--write`): "Arrival hours limited" still shows tomorrow 16:15-19:15 (the engine is stricter than 12:00),
   and your 12:00 entry is untouched in the file. Replace it with 17:00 to 19:15 and run again: the engine's
   16:15 is not stricter, so it writes no range for that day (the automatic line disappears) and the form receives 17:00.
2. Replace it with tomorrow 14:15 to 19:15, then `php dev/scenario.php handover-earlier` and run the engine: the space
   now comes from 14:30, which is later than your 14:15, so the engine writes 14:30-19:15 and the form receives it.
   Load `handover` again and run the engine: 16:15. Your 14:15 entry is never edited; the time moves forward only.
3. Add today as a disabled arrival date (Date arrivo disabilitate), run the engine: the line "<today> | esaurito" is gone
   from the automatic list (yours covers it); your date is still listed above.
4. Press the red cross on an automatic line, then "Conferma modifiche": the line is gone. Open `config2.json`: it
   is no longer in `auto` and is listed in `autoDismissed`. Run the engine again: it is not written back.

#### The manager's scenario: "from 14:00", then the guests prolong (the engine moves the manager's range forward)

Today every pitch is taken. Tomorrow the guests of 14 pitches leave at 14:00 and 15 more at 16:00. You allow
arrivals from 14:00; then the 14 who were leaving at 14:00 prolong by one night, so space comes only from 16:00.
The engine must delete your 14:00 range and put 16:00-19:15 into the automatic list.

```
php dev/scenario.php extend
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write
```

Without a range of yours the engine writes "arrivals 14:00-19:15" itself (automatic list).

1. Blocco Date, "Modifica range orari arrivi ATTIVI": add tomorrow 14:00 to 19:15, "Conferma modifiche". Run the engine again
   (`--write`). Expected: "Arrival hours limited ... 0 day(s)"; "Blocchi automatici" lists only today as "esaurito"; your 14:00
   line is still in your list. The form receives 14:00-19:15 (`http://localhost:8080/reservations/main/config2.php`).
2. The guests prolong:

```
php dev/scenario.php extend-add
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write
```

   Expected output: `31/..  arrivals 16:00-19:15` and `MOVED FORWARD: your range 14:00-19:15 was removed, now automatic: 16:00-19:15`.
   Reload Blocco Date: YOUR list no longer has the 14:00 line; "Blocchi automatici" has
   "arrivi solo 16:00-19:15 (tutte le lunghezze) - tuo orario precedente: 14:00-19:15". The form receives 16:00-19:15.
3. The guests change their mind: `php dev/scenario.php extend`, engine `--write`. The automatic entry returns to 14:00-19:15
   and stays: it never goes earlier than your original. Press its cross and confirm to remove it for good.
4. Backward does not happen to your own range: enter tomorrow 16:00 to 19:15 yourself with the `extend` data (space from 14:00):
   the engine writes nothing and your 16:00 stays untouched.

### Level 7c - The rules of 29/11/2026, end to end on a database

What it checks: the last own pitch is kept back while nothing above it is free; a blocked day refuses only the stays that sleep the night
(night entries); the departure limit (the latest time a stay may leave, one hour before the next guest arrives); the arrival hours of a
hand-over day; a night line deleted in Blocco Date stays deleted. Rules: README, "Blocking dates and lengths".

**A fake database.** Nothing here touches production: `dev/setup.sh` builds a local MariaDB database `gestionale_dev` (schema from
`schema.sql`, random fake data) and the folder `dev/.root/` (ignored by git). On a machine without MariaDB (a container, for
instance): `apt-get install -y mariadb-server`, then `dev/setup.sh`; it starts the server itself when there is no init system.
Restore the random data at any time with `dev/setup.sh --reset`.

**One command:**

```
php dev/test_rules.php
```

It loads each scenario below into the dev database, runs the real engine (`engineRun`), writes `config2.json` of the dev root, compares
the blocks with the answers worked out by hand, then tries bookings through `dev/add_reservations.php --like-form`, which applies the
public form's checks (blocks, arrival hours, **departure limits**) to that file. It ends with "All tests passed." and changes only the dev
database and the `auto` part of the dev `config2.json`. (Checked by breaking the rules on purpose: with the margin at 0, with the last-own-pitch
condition removed, and with whole-day blocks, the checks fail.)

**The scenarios** (dates relative to today; "tomorrow" = day 1; reception 09:15-19:15 from the dev `config2.json`). Load one and look at the
engine's dry run: `php dev/scenario.php limits` then `GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php`.

| Scenario | Situation | The engine prints (answer worked out by hand) |
|---|---|---|
| `limits` | the eleven 9 m pitches are free tomorrow night; each gets a guest on day 2 at 15:30, leaving day 4 at 19:30 (after reception closes). The 6 m class (own pitches 18, 20 and the ten pitches it overflows onto) gets the same arrival; 18 and 20 leave on day 4 at 18:00, the others on day 5 at 11:00 | night entries (19:16-23:59): 5.6 5.8 6.0 m day 2 -> day 3; **7.6 7.8 8.0 m day 2 -> day 4 (no 9 m pitch empties while reception is open on day 4: blocked all day)**; timed block on day 4: **5.6 5.8 6.0 m 09:15-18:00 (arrival from 18:00)**; **Departure limits: 6 entries, day 2 leave by 14:30** |
| `double` | the 1st = tomorrow. A guest on site on each 9 m pitch until day 3 at 11:00; the 6 m class (own pitches 18, 20 and the ten it overflows onto) gets a guest on every pitch on day 2 at 15:30, leaving day 3 at 11:00 | 7.6 7.8 8.0 m: night entry today -> day 2 (nobody can arrive on the 1st or the 2nd); 5.6 5.8 6.0 m: night entry on day 2 only; both: timed block 09:15-11:00 on day 3; **Departure limits: 3 entries, 5.6 5.8 6.0 m leave by 14:30 on day 2** |
| `lastpitch` | every pitch taken; tomorrow 11:00 one 7.5 m pitch (25) and two 5.5 m pitches (7, 11) empty | night entry tomorrow -> day 2 for 5.6 5.8 6.0 ... 8.0 m, **7.2 and 7.4 m included**; 5.0-5.4 m open, arrivals from 11:00; today a full date |
| `fullday` | every pitch booked (locked) from day 2 at 13:30 for two nights | days 2 and 3 are full dates; **Departure limits: 16 entries, day 2 leave by 12:30** (every length); arrivals on day 4 from 13:30 |
| `handover` / `handover-earlier` | every pitch taken today; tomorrow nine guests leave at 16:15, then 14:30 | tomorrow arrivals 16:15-19:15 for every length, then 14:30-19:15; no length entries |

In the form (the like-form tool): with `limits`, a 7.8 m guest arriving tomorrow at 11:00 or 14:30 and leaving on day 2 is accepted; at 14:45
or 17:00 refused ("must leave on ... by 14:30": the form holds only the departure DATE, a stay is counted in 24-hour periods, so it compares the arrival's time of day); sleeping the nights of day 2 or
3 is refused; a 7.2 m guest at 17:00 is accepted. Try one:
`php dev/add_reservations.php dev/.root/db.env --day=1 --time=14:45 --like-form 7.8:4:1`. Why the departure limit says "one hour before": README,
"Departure limits".

### Level 7d - See it in the browser (Gestionale and the public booking form)

The scenarios above can be looked at in both apps on localhost. Needs the dev database (`dev/setup.sh`, once) and, for the form, the
`reservations` repository next to this one (or pass its path). Example: the manager's 4th -> 5th case (`limits`; "tomorrow" is the 4th).

**1. Load the situation and let the engine write its blocks** (a live run: it saves pitches and the `auto` blocks of the dev `config2.json`):

```
php dev/scenario.php limits
GESTIONALE_ROOT=$PWD/dev/.root php app/includes/pitch_engine.php --write
```

PowerShell: `php dev\scenario.php limits`, then `$env:GESTIONALE_ROOT="$PWD\dev\.root"; php app\includes\pitch_engine.php --write`.
Run the engine again whenever you change the data (or leave `dev/watch_engine.sh` / `dev\watch_engine.ps1` running).

**2. Two servers, two terminals:**

```
dev/run.sh            # Gestionale: http://localhost:8080/php/login.php   (login: dev / dev-password)
dev/run_form.sh       # booking form: http://localhost:8081/new_one3.html
```

PowerShell: `.\dev\run.ps1` and `.\dev\run_form.ps1` (add `-Reservations C:\path\to\reservations` if the folder is not next to this one).

**3. What to look at**

| Where | What you should see |
|---|---|
| Gestionale, Mappa: date picker on the day after tomorrow, 16:00 | the eleven 9 m pitches booked (pink "Booked SC-LM..."), the panel "Piazzole disponibili": 9 m = 0 (red), 7,5 m = 11 |
| Gestionale, Mappa: the same day at 14:00, or tomorrow at 11:00 | the 9 m pitches still free |
| Gestionale, Prenotazioni, Blocco Date, "Blocchi automatici" | `day 2 -> day 3 (nessun orario) | 5.6, 5.8, 6.0 m`, `day 2 -> day 4 (nessun orario) | 7.6, 7.8, 8.0 m` (night entries: no arrival is possible, leaving is) and `day 4 (18:00-19:15) | 5.6, 5.8, 6.0 m`. Blocco Date shows the hours in which a guest CAN book (from the end of the block to closing), not the block itself (09:15-18:00, as the engine's dry run prints it) |
| `http://localhost:8080/reservations/main/config2.php` | the merged file the form receives, with `departureLimits`: day 2, 5.6 / 5.8 / 6.0 / 7.6 / 7.8 / 8.0 m, `latest` 14:30 (Blocco Date does not list the limits) |
| Booking form | step 2: Camper/Van, 1 vehicle, length 7.8 m, any plate and electricity; step 3: the dates |

In the form, step 3 (arrival, then departure; the departure holds a date only):

| Arrival | Departure | Expected |
|---|---|---|
| tomorrow 11:00 | day 2 | accepted |
| tomorrow 14:30 | day 2 | accepted (exactly at the limit) |
| tomorrow 14:45 or 17:00 | day 2 | popup "On <day 2> a pitch for 7.8 m can be guaranteed only until 14:30" |
| tomorrow 11:00 | day 4 | popup "no availability ... Blocked dates: day 2, day 3" |
| day 2, any hour | | popup right after choosing the arrival (the hour list is not emptied) |
| 7.2 m, tomorrow 17:00 | day 2 | accepted (another class) |
| 6.0 m, tomorrow 14:45 | day 2 | popup "On <day 2> a pitch for 6.0 m can be guaranteed only until 14:30" (the 6 m class has the same limit) |
| 7.8 m, day 4, any hour | day 5 | popup right after choosing the arrival: "no availability left for a pitch with the following length: 7.8 m" (the hour list is not emptied; the night entry refuses the stay that sleeps the night of day 4) |
| 6.0 m (or 5.6 / 5.8 m), day 4 | day 5 | the arrival hour list offers only 18 and 19: no hour before 18:00 can be picked; 18:00 is accepted |
| 6.2 m or 5.4 m, day 4, any hour from 09 | day 5 | accepted (other classes: all hours offered) |
| 6.0 m, tomorrow 10:00, then EDIT the arrival to 16:00 keeping the departure | day 2 | accepted first; on the edit the popup of the 14:30 limit opens at once and the departure field is cleared (a first version only refused at the submit button) |

**Two vehicles in one booking** (step 2: "Number of Vehicles" = 2, one length each; step 4 as above). Checked in the real form on this scenario:

| Lengths | Arrival | Departure | Result |
|---|---|---|---|
| 7.8 + 7.8 m | tomorrow 11:00 | day 2 | accepted (nine 9 m pitches are free tomorrow night) |
| 7.8 + 6.0 m | tomorrow 14:45 | day 2 | departure popup: "a pitch for 6.0 m, 7.8 m can be guaranteed only until 14:30" (every vehicle with a limit is named) |
| 5.4 + 5.4 m | tomorrow 14:45 | day 2 | accepted (the 5.5 m class has no limit) |
| 6.0 + 6.0 m | day 4 18:00 | day 5 | popup right after the arrival: "Not enough pitches for all 2 vehicles (6.0 m, 6.0 m). Only 1 of them fit" (two own pitches are empty, but the last own pitch is kept back) |
| 6.0 + 5.4 m | day 4 18:00 | day 5 | accepted (5.4 m uses a 5.5 m pitch) |
| 6.0 + 6.2 m | day 4 18:00 | day 5 | accepted (6.2 m has its own pitches) |
| 6.0 + 7.8 m | day 4 18:00 | day 5 | popup: no availability for 7.8 m (one vehicle of the group is enough to refuse it) |

The 6 m rule is per bucket: the engine cannot tell 6.0 m from 5.6 and 5.8 m (all three fit the same pitches), so the three lengths behave alike.

Found this way: a first version of the departure check compared the departure field itself (a date, midnight) and never refused; only the
real form in a browser showed it. The tests now pass an arrival and a date-only departure, like the page (`node tests/departure/run.js`
in the reservations repository).

### Level 7e - Two vehicles in one booking, watched live (scenario `double`)

The situation: a 6 m vehicle (5.6, 5.8, 6.0 m) may sleep on the 1st and leave on the 2nd only by 14:30 (every pitch of its class is needed on the 2nd at
15:30), so it must arrive on the 1st up to 14:30; a 7.6-8.0 m vehicle has no availability on the 1st or on the 2nd. "The 1st" is tomorrow.

**Load the situation once** (any PowerShell window in the Gestionale folder), then start three windows, each in the Gestionale folder:

```
php dev\scenario.php double
```

```
.\dev\run.ps1            # window 1: Gestionale on :8080 (Mappa, Blocco Date)
.\dev\run_form.ps1       # window 2: the booking form on :8081
.\dev\watch_engine.ps1   # window 3: the engine every 5 seconds, writes the blocks (sets GESTIONALE_ROOT itself)
```

A fourth window runs the `add_reservations.php` lines of part B. Use `powershell -ExecutionPolicy Bypass -File .\dev\<script>.ps1` when scripts are blocked.

**A. In the form** (http://localhost:8081/new_one3.html, step 2: "Number of Vehicles" = 2, one length each; step 4: arrival, then departure). The popups
are the form's own; the form does not write to the dev database (its submit script is the production one), so this part only shows the refusals. Checked in
the real form:

| Lengths | Arrival | Departure | Result |
|---|---|---|---|
| 6.0 + 6.0 m | the 1st 11:00 (or 14:30) | the 2nd | accepted |
| 6.0 + 6.0 m | the 1st 14:45 | the 2nd | departure popup: "a pitch for 6.0 m can be guaranteed only until 14:30" |
| 6.0 + 5.4 m | the 1st 14:45 | the 2nd | the same popup, naming 6.0 m only (5.4 m has no limit; the booking is refused as a whole) |
| 6.0 + 6.0 m | the 1st 11:00 | the 3rd | popup: no availability for "6, 6", blocked date the 2nd (the stay sleeps the 2nd) |
| 6.0 + 6.0 m | the 2nd 11:00 | the 3rd | popup right after the arrival: no availability for 6.0 m |
| 6.0 + 7.8 m, or 7.8 + 7.8 m | the 1st 11:00 | the 2nd | popup right after the arrival: no availability for 7.8 m |
| 6.0 x 4 | the 1st 11:00 | the 2nd | accepted |

**B. In the database, with the engine watching.** `dev/add_reservations.php --like-form` applies the same checks to `config2.json` and, when the booking passes,
inserts it. Vehicles with the SAME NAME are one booking (a group), refused or accepted together:

```
php dev\add_reservations.php dev\.root\db.env --day=1 --time=11:00 --like-form 6.0:4:1:Rossi 6.0:4:1:Rossi
php dev\add_reservations.php dev\.root\db.env --day=1 --time=14:45 --like-form 6.0:4:1:Bianchi 6.0:4:1:Bianchi
php dev\add_reservations.php dev\.root\db.env --day=1 --time=11:00 --like-form 6.0:4:1:Verdi 7.8:4:1:Verdi
```

The first is accepted (the rows appear; the window 3 watcher places both vehicles on pitches and prints what it changed, e.g. "NEW ... group mate 1 step(s) away"), the second and third print
"REFUSED by the form ..." and insert nothing. Watch Mappa (day 1 and 2) and Blocco Date while you add. `php dev/test_rules.php` runs the same cases
(scenario `double`, 14 checks).

## Does it move earlier assignments? (stability and improvement)

The engine starts from the pitches reservations already hold. A reservation keeps its pitch
while the pitch is still valid (nobody on site or no other reservation in the way) unless a
move makes the whole allocation better. It moves when:

1. its pitch is no longer valid (for example a guest in `registrati` now occupies it), or
2. a move improves any criterion of R5: street-order inversions, power placement, fewer length
   levels up, less wasted length, a party brought closer together, or a longer stay further
   from the street. A free pitch further from the street pulls a stay toward it; a longer stay
   arriving later takes the far pitch back from a shorter one.

Reservations without a pitch (new ones) are placed with all criteria. To make room for them
in a crowded class, the engine may still move others, but only when no free eligible pitch
exists. `--from-scratch` ignores current pitches and recomputes everything freely, for
comparison (it moves many more reservations).

Two scenario pairs, each in two steps:

```
php dev/scenario.php rearrange                     # SC-R1 (1 night) takes pitch 7
php app/includes/pitch_engine.php --write
php dev/scenario.php rearrange-add                 # a longer stay (SC-R2) arrives, same dates
php app/includes/pitch_engine.php                  # SC-R1 stays on 7, SC-R2 takes 33

php dev/scenario.php freed                         # guests on site hold both 6 m pitches
php app/includes/pitch_engine.php --write          # the 6 m vehicle (SC-F1) uses pitch 4
php dev/scenario.php freed-release                 # the guests leave
php app/includes/pitch_engine.php                  # SC-F1 moves to 18: a better fit
```

Without a database: `php tests/scenario_demo.php rearrange` and `php tests/scenario_demo.php freed`.

Which rows can move: ONLY reservations (`prenotazioni`), whoever set their pitch (staff, a seed,
an older system, or the engine itself). Guests in `registrati`, `stanziali` and `rimessaggi` are on
site and never move: the engine only ever writes `prenotazioni.Piazzola`. A reservation staff
locked ("Non spostare da questa piazzola", `Pitch Locked` = 'Y') never moves either: try `php dev/scenario.php locked`.
A reservation whose arrival time has passed counts as starting now.

### Adding new reservations to watch the rearrangement

```
php app/includes/pitch_engine.php --write            # baseline: everything placed
php dev/add_reservations.php dev\.root\db.env 5.4:4:2 6.2:10:3 7.6:4:2:Rossi 8.0:10:2:Rossi 5.8:4:1
php app/includes/pitch_engine.php --changes-only     # what the engine would change
php app/includes/pitch_engine.php --write            # apply it
```

Each spec is `length:amps:nights[:name]`. Arrival is today at the next full hour; vehicles
with the same name form one booking (same dates, treated as a group). The new
reservations have no pitch, like a booking made on the public form. With `--write` (dev database only) every reservation that moves from one pitch to another also gets the
licence plate `Moved from <old pitch>` (for example `Moved from 7`), so moves are visible on the map and you can see where each came from. TEST AID ONLY: it overwrites the real
plate and does not exist in the production write mode. Re-seed to restore plates.

In the output,
`NEW` = a reservation that had no pitch and gets one; `MOVED` = an earlier reservation
whose pitch changes because of the new data. Use `--explain=ID` on any row to see why.

Check that guests are untouched: `php dev/seed.php dev\.root\db.env 3 60`, note
the pitches in `registrati`, run `php app/includes/pitch_engine.php --write`, compare.

A staff-edited pitch on a reservation is recomputed on the next run. To protect
pitches the engine did not write, run with `--keep-manual` (reservations with such a
pitch stay fixed; `--show-fixed` lists them).

The seed leaves every reservation without a pitch by default. To imitate staff having
placed some by hand (the engine will move them anyway): `php dev/seed.php dev\.root\db.env 3 60`.

## Asking "why this pitch?"

```
php app/includes/pitch_engine.php --explain=34
```

`34` is the id in the first column of the dry-run table. The report lists every
pitch the reservation was eligible for, best score first, and who holds each in
the final allocation. A better-scoring pitch marked "held by ..." is the reason
it was skipped. Score = [power tier, group distance, levels up, slack, street
rank, pitch number], compared left to right; smaller wins.

## What to look for

- A pitch you would never have chosen: find which rule produced it (the reason
  column) and tell me whether the rule or the code is wrong.
- A reservation left without a pitch although you can see a free eligible pitch
  for its dates.
- "Integrity check FAILED": always a bug; send the output.
