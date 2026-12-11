# Automatic pitch assignment — business rules (v2)

Source: the manager's statements. Items marked **CONFIRM** are my derivation or
an unresolved ambiguity. This file is the specification the code must match.
Where it differs from `docs/roadmap_auto_piazzola.md`, this file wins.

## 1. Pitch inventory

Source of truth today: `PITCH_CONFIG` in `main/js/mappa.js`. The engine needs a
PHP copy (`app/includes/pitch_inventory.php`); the two must be kept in sync.

| Class (m) | Pitches | Count |
|---|---|---|
| 5.5 | 7, 11, 24, 33, 37, 42, 47 | 7 |
| 6 | 18, 20 | 2 |
| 6.5 | 4, 6, 8, 22, 32 | 5 |
| 6.8 | 21, 34 | 2 |
| 7 | 10, 13, 23, 26, 35, 36, 39, 45, 46, 48, 49 | 11 |
| 7.5 | 5, 9, 12, 19, 25, 31, 38, 40, 41, 43, 44 | 11 |
| 9 | 1, 2, 3, 14, 15, 16, 17, 27, 28, 29, 30 | 11 |

Pitch 10 is a 7 m pitch (manager, 26/11/2026; it used to be listed as 6.5 m here, the map already had 7 m).

Pitches **45-49** are used for other purposes. Nothing in the code excludes them: the manager keeps them
out of the assignment with five permanent freezes ("Fino a riattivazione") made in the map sidebar, like
any other freeze. A pitch closed for good this way is not capacity: it is left out of every availability
count (the length pools). If staff put a reservation there by hand it still counts as occupied.

Physical columns (see the map in `mappa.php`). Top = street side.

| Column | Pitches (top to bottom) |
|---|---|
| A | 1, 2, 3, 4 |
| B | 13, 12, 11, 10, 9, 8, 7, 6, 5 |
| C | 14, 15, 16, 17 |
| D | 26, 25, 24, 23, 22, 21, 20, 19, 18 |
| E | 27, 28, 29, 30 |
| F | 39, 38, 37, 36, 35, 34, 33, 32, 31 |
| G | 44, 43, 42, 41, 40 |

Street-side pitches (the first of each column): 1, 13, 14, 26, 27, 39, 44.

Neighbours (**CONFIRM**, read from the map). Within a column, consecutive
pitches are neighbours. Across columns, a long pitch is beside the short
pitches it faces; overlaps smaller than half a short pitch are ignored.

| Long pitch | Faces |
|---|---|
| 1 | 13, 12 |
| 2 | 11, 10, 9 |
| 3 | 9, 8, 7 |
| 4 | 6, 5 |
| 14 | 26, 25 |
| 15 | 24, 23, 22 |
| 16 | 22, 21, 20 |
| 17 | 19, 18 |
| 27 | 39, 38 |
| 28 | 37, 36, 35 |
| 29 | 35, 34, 33 |
| 30 | 32, 31 |

Column G has no side neighbours.

## 2. Power

A vehicle is a **power vehicle** when `Corrente` > 4 A. The public form sends 4,
7 or 10; staff can enter 4-16; empty counts as 4.

Power-priority pitches ("stressed pitches", each has a dedicated socket instead
of sharing a panel): 1-4, 9, 13, 14-17, 18, 26, 27-30, 31, 39, 44.

| Class | Power-priority pitches |
|---|---|
| 6 | 18 |
| 6.5 | 4 |
| 7 | 13, 26, 39 |
| 7.5 | 9, 31, 44 |
| 9 | 1, 2, 3, 14-17, 27-30 |
| 5.5, 6.8 | none |

Order for a power vehicle: priority pitches first. If none is free, any other
eligible pitch, avoiding the spacing rule below. If that is impossible too,
ignore spacing and use length only.

Spacing rule: on pitches that share a panel, two power vehicles must not be
close to each other. Priority pitches have a dedicated socket, so they are
exempt (neither restricted nor counted). Applies only to stays that overlap in
time. Known data point: a power vehicle on pitch 19 excludes 20, 21 and 22
(18 is a priority pitch, so it is exempt). **CONFIRM** the panel groups for
every column (open question A).

## 3. R1 — The declared length is final

Manager's decision of 26/11/2026: the length the client declares is used **as it is**. The engine adds nothing to
it, neither for allocation nor for availability. A 7.0 m vehicle is a 7.0 m vehicle and fits a 7.0 m pitch; a 5.2 m
vehicle fits a 5.5 m pitch; 6.6 m needs a pitch of at least 6.6 m (the 6.5 m pitches are too short, the 6.8 m ones fit).
The old rounding table (5.0-5.4 -> 5.5, 5.5-5.9 -> 6.0, ..., 6.5 -> 6.8) is gone, and with it the special class of
6.5 m. The safety margin the rounding gave (bike racks nobody mentions) now comes from the availability rule R6: the
last pitch of the next size up is always kept back.

`effectiveLengthTenths()` therefore returns the declared length in integer tenths of a metre (7.0 -> 70). The name stays
for the callers; the `round()` in it only removes floating-point noise (6.4000001 -> 64). Allocation uses integer
tenths (exact), never floats. The public form offers 5.0 to 8.0 m in steps of 0.2 (its loop says `<= 8.2`, but the
running sum reaches 8.200000000000001, so 8.2 never appears; 5.5 and 6.5 never come from the form either; they can
come from staff entry).

## 4. R2 — Eligibility

Length levels (6.5 and 6.8 pitches share a level):

| Level | 0 | 1 | 2 | 3 | 4 | 5 |
|---|---|---|---|---|---|---|
| Pitch class | 5.5 | 6 | 6.5 and 6.8 | 7 | 7.5 | 9 |

A pitch is eligible for a vehicle only if all hold:

1. Its length is at least the vehicle's declared length.
2. No stay on it overlaps in time (half-open intervals).
3. It is not frozen for the period and not protected against this vehicle (below).
4. Its level is at most the vehicle's level + 1 (the normal "next step").

Exceptions to rule 4:
- Power vehicle on a power-priority pitch: up to +2 levels (a 6.5 m vehicle
  may take pitch 9).
- **General pitches 4, 13, 26, 39:** used generally by any vehicle that fits
  them, with no level limit. Pitch 4 (6.5 m) takes declared lengths up to 6.5 m; pitches 13, 26, 39 (7 m) take
  declared lengths up to 7.0 m.

Apart from the general pitches, never more than +2 levels. A 5.5 m vehicle
never goes on a 7.5 m pitch.

Protected pitches: **1, 2, 3, 14-17, 27-30, 44** are used only by vehicles
whose declared length is 7.5 m or more. Mandatory. Consequence of R1: pitch 44 can only be used by a vehicle of exactly
7.5 m (staff entry; the form offers no 7.5 m). **One exception (manager's decision, R2e):** a 7.2 or 7.4 m vehicle may
use the 9 m pitches, but only when no 7.5 m pitch is free for its stay.

### R2e — The overflow exception (7.2 and 7.4 m on the 9 m pitches)

- Who: declared length 7.2 or 7.4 m, no other (`OVERFLOW_EXCEPTION_LENGTHS`). Which pitches: the eleven 9 m pitches (1, 2, 3,
  14-17, 27-30). Pitch 44 (7.5 m, protected) is not opened.
- When: only when no unprotected 7.5 m pitch (5, 9, 12, 19, 25, 31, 38, 40, 41, 43) that can SERVE the vehicle is free for the stay.
  For a vehicle that needs no power (4 A or less) that is any of them. For a POWER vehicle (more than 4 A) the 7.5 m pitches without power
  (all but 9 and 31) do not count: they cannot host it, while every 9 m pitch can. A 10 A 7.4 m vehicle therefore takes, in this order: a 7.5 m pitch
  with power; else a free 9 m pitch; else (neither free) a 7.5 m pitch without power as a last resort, as any power vehicle may.
- Eligibility (`pitch_eligibility.php`): `pitchIsEligible(..., $withException = true)` answers the static question; without the flag
  (the default) the strict rule of R2 holds, so the allocator's normal passes never see the 9 m pitches for these vehicles.
- Allocation (`pitch_allocator.php`, step 5): after everybody else is placed and improved, a 7.2/7.4 m reservation that found
  NO pitch is offered the 9 m pitches that are completely free for its stay, best-ranked first (no ejection, no new improvement
  pass). So a 9 m vehicle (7.6 m and above) is never displaced, a power vehicle is not drawn to a 9 m power pitch while a 7.5 m pitch
  is free, and a pitch it held on the last run is kept while it stays free. Every run starts again from the strict rule: when a 7.5 m
  pitch frees up the vehicle goes back to it.
- Availability (R6): the 9 m pitches are the OVERFLOW of the 7.2-7.4 m bucket, with a reserve of TWO pitches
  (`AVAILABILITY_RESERVE_EXCEPTION`; every other bucket keeps one): 7.2-7.4 m is blocked when all 7.5 m pitches are taken AND at most
  two 9 m pitches are free (the last two 9 m pitches are kept for 7.6 m and above). Power is not counted in the availability rule.
  The 7.6-8.0 m bucket is unchanged (its own pitches are the 9 m ones), but it now sees the 9 m pitches taken by 7.2/7.4 m vehicles.
- Not part of the exception: 7.0 m (it overflows onto the 7.5 m pitches only), 7.6 m and above, and every other length.

`Has Car` (extra space for a car or trailer) is ignored: cars go on other
pitches.

## 5. R3 — Same name

Reservations of the same group must be as close as possible, ideally on
neighbouring pitches (section 1). Group = same `Name` (exact match), same
arrival and same departure. The form creates one `prenotazioni` row per
vehicle with the same name and dates.

## 6. R4 — Distance from the street and stay length

Fill from the pitches furthest from the street. Within each column the bottom
pitch is the furthest. There is no preference between columns: length
availability decides.

Longer stays get the furthest pitches: 4 nights before 3, 3 before 2, and so on
(maximum stay is 9 nights). Stay length = nights between the arrival date and
the departure date.

### R4b — Street order by vehicle length (manager's rule, above every other criterion)

On the nine-metre pitches (1, 2, 3 | 14, 15, 16, 17 | 27, 28, 29, 30) **the longer the vehicle, the further
from the street it must be.** Row 0 of a column is the street side: 1, 14 and 27 are the closest, 3, 17 and 30
the furthest. It beats power, levels, slack and same-name closeness.
- Counted **per column**, between vehicles on site **at the same time** (one night of overlap is enough). There is no
  preference between columns (a 9.0 m vehicle takes 17, the next longest 30).
- **Equal lengths** have no preference, so friends with equal vehicles stay together.
- A pair where the longer vehicle is nearer than the shorter one is an *inversion*. The engine counts them, ranks candidate
  pitches by them first, and its improvement pass accepts any move or swap that removes one, even if it splits a group.
- Example: friends (two 7.6 m) on 16 and 17; a 9.0 m camper (length entered by hand) arrives for the same days. It takes 17;
  the friend who was there moves to 15, next to the other.
- **Best effort:** nobody loses a pitch for the sake of the order. If the shorter reservation has no valid pitch to swap to
  (other stays, guests on site, frozen windows), the inversion stays and the run reports it ("Street order: N pair(s)").
- Guests on site and held reservations take part (their length is read from their row; storage has none). They cannot move,
  so an inversion with them is unavoidable only when no other column offers a pitch.
- Vehicles of 7.5 m effective stay on 7.5 m pitches when those are free (levels up still decide that); the rule orders only
  those that are on the 9 m pitches.

## 7. R5 — Optimal allocation

The engine recomputes the whole allocation on every run, always from the
current data. Criteria, in lexicographic order:

1. Assign as many reservations as possible.
2. Power satisfied: a power vehicle takes a priority pitch if an eligible one
   is free; otherwise any other eligible pitch, avoiding the spacing rule.
3. Same-name closeness (manager's update: above length fit; one person with several vehicles must be beside them,
   even if that means a 9 m pitch next to a 7.5 m one instead of two 7.5 m pitches far apart).
4. Fewest levels up from the vehicle's own class.
5. Furthest from the street, weighted by stay length.

Power outranks fewest levels up (manager's answer): a 7 m vehicle at 10 A with
13, 26, 39 taken goes to pitch 9 (priority, 7.5 m) rather than to a plain 7 m
pitch.

Fixed, never moved: every guest in `registrati`, `stanziali`, `rimessaggi`
(they are physically on site; moving them would not represent reality).
Movable: every active `prenotazioni` row, whoever set its pitch. Only the
`prenotazioni` table can be moved to reach the best allocation (manager's
correction). Exception, LOCKED reservations: when staff tick "Non spostare da questa piazzola"
(prenota.php / edit_prenotati.php, column `Pitch Locked` = 'Y') the reservation is
fixed like a guest on site, even if its pitch breaks the length priorities; the
report lists it as "locked by staff" and still warns about length. A lock needs a
pitch (without one it is ignored, with a warning). A locked reservation that
overlaps a freeze or another fixed stay on its pitch is NOT moved: the clash is
reported and staff decide. A reservation whose arrival time has passed counts as starting
now (as in `mappa.php`). `auto_assignments` is only a log of what the engine
wrote; the switch `--keep-manual` keeps pitches the engine did not write fixed.

STABILITY (manager): a reservation keeps its pitch while it is valid, and the pitch it holds is
the starting point of every run. It moves when the pitch becomes invalid (guest on site,
ineligible) or when a move improves the allocation on ANY criterion (street-order inversions,
power, group distance, levels up, slack, street position of long stays). A free pitch further
from the street therefore pulls a reservation toward it, and a longer stay that arrives later
takes the far pitch back from a shorter one. A new reservation with no pitch is placed with
all criteria; if no eligible pitch is free, the engine may move others to make room.

No freeze period: guests are never told a pitch number, so moving a
reservation is always allowed (when it improves the allocation). The engine may swap a short stay away from a
far pitch when a longer stay arrives, and move a 6 m vehicle off a 6.8 pitch
when a vehicle that needs it arrives.

Implementation notes (assumptions made by the code, change them here first):
- Processing order: longest stay first, then earliest booking date
  (`Timestamp`, a DATE), then group, then id. Group members are therefore
  placed one after the other.
- Score of a candidate pitch, compared left to right: power tier,
  distance to group mates already placed, levels up,
  slack (pitch length minus effective length, "shortest accommodating pitch"),
  street rank, pitch number.
- Street rank = steps from the far end of the pitch's own column (0 = bottom).
  Columns are not compared with each other beyond that; ties go to the lowest
  pitch number.
- Group distance = steps on the neighbour map; column G is not connected to
  the others, so it counts as "far".
- Non-power vehicles have no preference for or against power-priority pitches.
- After the first placement, an improvement pass tries moves and swaps between
  reservations and keeps a change only if the whole allocation improves, comparing
  the totals of the criteria left to right (power tier, group distance, levels up,
  slack, nights x street rank). This repairs splits such as one party placed on
  pitches 1 and 27 when 1 and 2 could be swapped in.
- The pass also has a group move: it puts one member on a free pitch and re-seats the
  other members beside it, keeping the result only if the totals improve. Single moves
  cannot repair a pair that is far apart when the good place for both is elsewhere
  (moving one member alone only increases the distance to the other).
- If no eligible pitch is free, the allocator tries ejection chains (move up
  to 2 other reservations, up to 3 levels deep). This is a heuristic: it is
  tested to place every set of stays that fits (random instances), but it is
  not proven to maximise the number of assigned reservations.

## 8. R6 — Availability and `config2.json`

When a length class is exhausted the public form must stop offering it.

Rule (v4, manager's decision of 26/11/2026, implemented in `pitch_availability.php`): per night and per
length bucket, with
- bucket = the form lengths that fit exactly the same pitches (declared length, R1);
- own pitches = eligible pitches of the SMALLEST pitch size long enough for the length (6.5 m and 6.8 m count as one
  size; 6.6-6.8 m need a 6.8 m pitch, so for them own = 21, 34);
- overflow pitches = the other eligible pitches: the next size up, plus the general pitches 4, 13, 26, 39 where they fit
  (4 up to 6.5 m, 13/26/39 up to 7.0 m),

the bucket is blocked for that night when
1. NO own pitch is free AND at most ONE overflow pitch is free (`AVAILABILITY_RESERVE` = 1), or
2. (manager's rule of 29/11/2026) NO overflow pitch is free AND just ONE own pitch is left: the last own pitch is kept back once the
   class above has nothing to give (one 7.5 m pitch free and every 9 m pitch taken or frozen -> 7.2-7.4 m blocked; one 7.5 m pitch AND one
   9 m pitch free -> open; two own pitches left and nothing above -> open).

So a 5.0 m vehicle may spill onto the 6 m and general pitches only while more than one
remains; the last one is kept for the vehicles that need it. The same rule applies at every rung of the ladder. A bucket
with nothing above it has no overflow, so condition 2 always holds for it: it is blocked when ONE own pitch is left, and when none is
(7.6-8.0 m: the eleven 9 m pitches; the last 9 m pitch is never offered). 7.2-7.4 m has the 9 m pitches as overflow through the exception R2e (own: the ten unprotected 7.5 m pitches; its reserve
is TWO, not one). Power flexibility is not
counted. Pitches closed for good by a permanent freeze (45-49) are ignored; protected pitches count only for vehicles
allowed on them. A night is occupied by a stay that arrives on or before it and leaves after it. Counting is an
approximation of "an extra vehicle could still be placed"; an exact test (add a hypothetical vehicle and recompute) is a
possible later refinement.

Manager's examples: 5 m is blocked when all 5.5 m pitches are full AND only one 6 m pitch is left (the general pitches
4, 13, 26, 39 count with the 6 m ones: free general pitches keep 5 m open). 7 m is NOT blocked when all 7 m pitches are
busy; it is blocked when its 7 m pitches are busy and only one 7.5 m pitch is free.

Replaced on 26/11/2026: the rounding of lengths (R1), the reserve of TWO pitches, and the shared pools of R6d (5.0-5.8 m
and 7.6-8.0 m). Every length now follows the same ladder.

A date on which EVERY bucket is blocked is written to `arrivalDisabledDates` (greyed out in the
form) instead of as length entries.

### R6b — Arrival hours (from which hour of a day may anybody arrive?)

The night rule (R6) counts whole nights. It cannot see that on a day when guests leave, the pitches are not empty
at reception opening: each one becomes free only when its guest departs. Example: on 30/10 the campsite is full and the
whole date is blocked; on 31/10 the night rule sees free pitches (the guests leave that day), yet at 09:15 nobody has
left. Accepting an arrival at 09:15 would promise a pitch that does not exist yet.

Manager's decision of 26/11/2026: the arrival hours use the SAME test as the night rule, moment by moment, and nothing
else. (Before, a length also had to wait until 30 % of its pool was empty at once; that share is gone: a 7.0 m vehicle
was held back until 18:00 while three 7 m pitches stood empty.)

Implemented in `pitch_availability.php` (`availabilityArrivalWindows`, `availabilityCompile`), per day D
and per bucket that the night rule leaves open:

1. Keep the own and overflow pitches of the bucket that are free on night D (nobody stays or is booked that night).
   Each is empty from the departure time of its last guest on D, or from the start of the day if nobody leaves on D.
   A pitch that empties after reception closes serves nobody that day.
2. At each moment the bucket is judged by the night rule's own test (both conditions above) on the pitches empty at that moment.
   Example: 7.0 m, all 7 m pitches busy, one 7.5 m pitch free: held back; the moment a 7 m pitch empties, or a
   second 7.5 m pitch does, it opens. Since 29/11/2026, with nothing above empty, ONE empty own pitch is not enough either: the bucket opens when the
   second one empties (9 m class: first pitch at 10:00, second at 11:00 -> opens at 11:00).
3. The bucket opens at the first moment it passes.
4. If no moment passes during reception hours, or the rounded opening is after closing: the bucket is blocked for the
   whole day (ordinary whole-day length entries). If the opening is not later than the reception start, the bucket
   adds no restriction.
5. Each opening is rounded UP to 15 minutes (`AVAILABILITY_ARRIVAL_STEP_MINUTES`: 16:15 stays 16:15, 16:16
   becomes 16:30). The day's arrival range starts at the EARLIEST opening, but only when every bucket that is not
   blocked all day waits (then nobody can arrive earlier); it ends at the reception closing time. A bucket that
   opens later than that gets a timed length rule (below), so a class that opens early is not held back by one that
   opens late.

Written to `auto.arrivalTimeRestrictions` as `{"31/10/2026": [{"start":"16:15","end":"19:15"}]}`: the
form's own per-date list of allowed arrival times (inclusive), the same for every length. The form checks
only the arrival date and time, so stays that pass through or depart on that date are not affected. The
engine rewrites the whole `auto` section on every run, so the range follows cancellations, new bookings
and changed departure times. The file `config_store.php` merges it with the manager's own ranges for the
same date by intersection (see README); disjoint ranges disable the date.

The manager's own settings (R6c, below) are read before anything is written.

Consequences to know:
- It applies to EVERY day on which the night rule's test fails when reception opens (no own pitch empty and at most one overflow pitch,
  or just one own pitch empty and nothing above), not only after a full day: on a busy day with departures at 10:00 the range is "from 10:00".
- The range serves all lengths, so it only holds back what every length shares. Classes that open later wait through
  timed length rules `{startDate, endDate, length, startTime, endTime}` (README, "Per-length arrival hours"): one per
  length of the class, from reception opening to the class's opening, for that date. Example: all 9 m pitches taken
  today and free from 11:30 tomorrow -> 7.6 7.8 8.0 m blocked all day today and 08:30-11:30 tomorrow; 5.4 m is not touched.
  The form refuses a stay of that length that is on site at any moment of the window (so a departure inside it too);
  an arrival range looks at the arrival only.
- Departure times come from the data (`Departure DateTime`); the form sets the departure time equal to the
  arrival time of the booking.

### R6c — The manager's blocks win; the engine adds what is missing and moves the manager's only forward

- The engine writes the `auto` object. It READS the hand-made part to avoid duplicates and to respect the manager's wishes:
  - a date in the manager's `arrivalDisabledDates`: no automatic date entry, no automatic length entries, no arrival hours
    for that night;
  - a length rule of the manager's without times that covers a night, for ALL lengths of a class: no automatic entry for
    that class on that night (a rule for only some lengths of the class does not count; timed length rules of the manager's are ignored; the engine's own timed rules are written whatever the manager has);
  - the manager's `arrivalTimeRestrictions` for a date: compared with the engine's range (from the moment the first open length
    passes the test of R6b, until reception closes).
- Not stricter than the manager's (the space comes at or before the manager's start): nothing is written and nothing of the manager's changes.
- THE EXCEPTION. Stricter than the manager's (guests extended their stay, the space comes later than the manager allowed): the engine
  removes the manager's range for that date and writes the stricter range (the manager's cut at the engine's opening time) into `auto`,
  recording the manager's original in `auto.arrivalFloors`. Both happen in one locked write (`configSaveAuto($path, $auto, $takeOverDates)`),
  which refuses anything that is not a date carrying a range and its record in `auto`. This is the only manual data the
  engine can delete. If nothing of the manager's range survives (the space comes after it ends) nothing is deleted.
- Never backward: while `arrivalFloors` holds a date, the automatic entry never starts earlier than the original. When the
  space returns it goes back to the manager's original range and stays (it is now an automatic entry: the manager can delete it with the cross,
  which also clears the record). A new range of their own for the date replaces the record.
- Deleting an automatic block: Blocco Date shows a remove button on each automatic line. Confirming a deletion removes
  it from `auto` at once and records it in the hand-made key `autoDismissed`, which the engine obeys (it does not write
  a dismissed date, date's arrival hours, or a dismissed period+length again).

How the public form reads the file (from the form's own JavaScript):
- `lengthRestrictions` entries are `{startDate, endDate, length}` plus an
  optional `startTime`/`endTime`.
- `length` is an **exact match** against the vehicle length the visitor picked
  (`Math.abs(a - b) < 0.001`), not "and above".
- So blocking a class means one entry per length option in its bucket:

| Form option (m) | Own pitches | Overflow (plus general pitches 4, 13, 26, 39 where they fit) |
|---|---|---|
| 5.0, 5.2, 5.4 | 5.5 m (6) | 6 m |
| 5.6, 5.8, 6.0 | 6 m (2) | 6.5 and 6.8 m |
| 6.2, 6.4 | 6.5 and 6.8 m (7) | 7 m |
| 6.6, 6.8 | 6.8 m (2) | 7 m |
| 7.0 | 7 m (7: 10, 13, 23, 26, 35, 36, 39) | 7.5 m (10: 44 is protected) |
| 7.2, 7.4 | 7.5 m (10) | 9 m (11), the exception R2e: only 7.2 and 7.4 m, with a reserve of TWO |
| 7.6, 7.8, 8.0 | 9 m (11) | none |

- Since 29/11/2026 (manager's decision) the engine writes night entries by default (`AVAILABILITY_NIGHT_ONLY = true`): a time window starting one
  minute after `globalAvailability.end` (ending 23:59), so only stays that sleep that night are blocked and a guest who only departs that day is
  accepted, up to the departure limit (README, "Departure limits": one hour before the next arrival on the pitch). With
  `AVAILABILITY_NIGHT_ONLY = false` a restriction has no times and blocks every stay that touches the date, including a stay that only departs
  that day (the earlier choice: a full day is full).
- Where it is written: the `auto` object of `config2.json`, never the hand-made top-level keys of
  `bUI.php` (see README, "Blocking dates and lengths"). The engine replaces `auto` as a whole on
  every run, so no table `auto_blocked_dates` is needed.
- Reopening: a cancellation or a move that frees capacity is detected on the
  next run, because the engine recomputes everything and rewrites `auto`.

### R6d — Superseded

The shared pools of the two ends of the ladder (5.0-5.8 m, 7.6-8.0 m) and the reserve of two pitches were replaced on
26/11/2026 by the single ladder rule of R6 (reserve of one pitch, declared lengths). See R6.

## 9. R7 — Trigger and alerts

- The engine runs every time the email-sending script of the reservations
  project runs (file to be shared once the engine exists). It will be called
  often and possibly twice at once: run lock, idempotent, never able to break
  the email sending.
- Later: an email to the manager when a length category, or the whole campsite,
  becomes full. Alert only on the transition to full, not on every run;
  `auto_blocked_dates` provides that memory.

## Open questions

A. **Panel groups for spacing.** List, per column, the groups of pitches that
   share a panel (for example D: 19, 20, 21, 22 | 23, 24, 25). The data point
   "19 excludes 20, 21, 22" does not fit a plain +-2 rule.
B. ~~Blocking with the general pitches.~~ Closed by the manager's example: 4, 13, 26, 39 count as capacity.

Closed by the manager: power versus length (power wins), general pitches,
pitch 4 (6.5 m, general, no longer protected), neighbour map, `Has Car`
(ignored), unpaid rows (only `Active = 'Y'` is read).
