<?php
declare(strict_types=1);

// ============================================================
//  pitch_allocator.php — Decide a pitch for every movable reservation
//  Location : app/includes/pitch_allocator.php
//
//  Pure logic: reservations and fixed stays in, decisions out. No database,
//  no HTTP, no output. The database reader and the command-line runner live
//  in pitch_engine.php.
//
//  Strategy (rules R5):
//    0. Stability. A reservation that already has a pitch keeps it, as long
//       as the pitch is still valid (eligible, and not taken by a guest on
//       site or by another reservation). Only reservations without a valid
//       pitch are placed from scratch. A reservation that keeps its pitch here
//       is only a STARTING POINT: the improvement pass (step 4) may still move
//       it whenever that makes the whole allocation better, street position
//       included.
//    1. Sort the movable reservations: longest stay first, then earliest
//       booking, then by group so that vehicles of one group are placed one
//       after the other.
//    2. For each reservation, rank its eligible pitches with pitchScore()
//       and take the best one that is free in time.
//    3. If no eligible pitch is free, try an "ejection chain": take the
//       best-ranked pitch occupied only by OTHER movable reservations, move
//       those reservations to other pitches (each of them may in turn eject
//       others, up to $maxDepth levels), and give the pitch to this one.
//       If the chain fails, everything is rolled back.
//    STREET ORDER (the manager's rule, above every other criterion). On the nine-metre pitches (1-3, 14-17, 27-30) the
//    LONGER the vehicle, the FURTHER from the street it must be: pitch 1 is the closest of its column and 3 the furthest,
//    14 the closest and 17 the furthest, 27 the closest and 30 the furthest. Counted per column, between vehicles that are
//    on site at the same time (even for one night); vehicles of equal length have no preference, so friends with
//    equal vehicles stay together. A pair where the longer vehicle is nearer than the shorter one is an "inversion".
//    Inversions are the FIRST item of the potential below and the FIRST key when ranking candidate pitches, so a change
//    that removes one wins even if it splits a group or costs a worse street position. Best effort: a change is only made
//    when everybody still has a valid pitch for the whole stay; otherwise the inversion stays (streetInversions() counts them).
//    Guests on site and frozen stays take part when their stay carries 'effective' (the vehicle length).
//    4. Improvement pass. Steps 1-3 place reservations one at a time, so an
//       early choice can leave a group split or a long stay on a worse pitch
//       than a swap would give. This pass tries, for every reservation, moving
//       it to another eligible pitch, or swapping it with the one holding that
//       pitch, and keeps a change only if the whole allocation gets better.
//       "Better" is the manager's priority order applied to the TOTAL of each
//       criterion over all reservations, compared left to right: street-order
//       inversions, total power tier, total levels up, total slack, total group
//       distance, total (nights x street rank). Each accepted change strictly
//       improves that list, so the pass always ends.
//       All six totals count for every reservation, including one that already
//       had a valid pitch: a free pitch further from the street is a gain worth
//       a move, and when a longer stay arrives later the same rule moves the
//       shorter one away from the far pitch.
//
//    5. The overflow exception (manager's decision). A 7.2 or 7.4 m vehicle may use a 9 m pitch, but ONLY when no 7.5 m
//       pitch is free that can serve it. For a vehicle that needs no power (4 A or less) that means any 7.5 m pitch. For a POWER
//       vehicle (more than 4 A) it means a 7.5 m pitch with power (9 or 31): the other 7.5 m pitches cannot host it, and every
//       9 m pitch can. Steps 0-4 therefore see, for these vehicles, only the 7.5 m pitches that can serve them. A reservation
//       that gets nothing there is offered, after everybody else is placed, the 9 m pitches that are still free (best-ranked
//       first); a power vehicle that finds none of those either falls back to a free 7.5 m pitch without power, as any power vehicle
//       may on a pitch without power. No ejection is used and no improvement pass follows, so a 9 m vehicle (7.6 m and above) is never displaced
//       and no vehicle is drawn onto a 9 m pitch while a 7.5 m pitch that serves it is free. The pitch it held on the previous run is kept
//       while it is still free. Because the pass runs every time from scratch, a 7.5 m pitch that frees up brings the vehicle back to it.
//
//  Honest limit: this is a heuristic. Steps 3-4 repair the typical cases but do
//  not prove that the allocation is the best possible. The dry-run output lets
//  you judge it on real data.
// ============================================================

require_once __DIR__ . '/pitch_rules.php';
require_once __DIR__ . '/pitch_scoring.php';

final class PitchAllocator
{
    /** A chain may displace at most this many reservations from one pitch. */
    private const MAX_EJECT = 2;

    /** Fixed stays indexed by pitch: [pitch => [['arrival','departure','power'], ...]]. */
    private array $fixedByPitch = [];

    /**
     * Fixed stays on the nine-metre pitches whose vehicle length is known ('effective' in tenths of a metre), for
     * the street-order rule. Stays without a length (frozen windows, storage) take no part.
     */
    private array $fixedLong = [];   // column letter => [stay, ...]

    /** Panel groups for the spacing rule (empty = rule inactive). */
    private array $panelGroups;

    /** Movable reservations by id, with derived fields added by allocate(). */
    private array $res = [];

    /** Ids of the movable reservations of each group. */
    private array $groupMembers = [];

    /** Mutable state: which pitch each movable reservation holds. */
    private array $assigned = [];   // id => pitch
    private array $byPitch  = [];   // pitch => [id, id, ...]

    /**
     * @param array[]       $fixedStays  Stays that never move: each
     *        ['pitch' => int, 'arrival' => string, 'departure' => ?string, 'power' => bool].
     * @param int           $maxDepth    Depth of ejection chains (0 = off).
     * @param bool          $stable      Keep valid current pitches (true) or recompute everything
     *                                   from scratch, ignoring them (false, many more moves).
     * @param int           $improveRounds Maximum rounds of the improvement pass (0 = off).
     * @param int[][]|null  $panelGroups Panel groups; null = pitchPanelGroups().
     */
    public function __construct(
        array $fixedStays,
        private int $maxDepth = 3,
        ?array $panelGroups = null,
        private int $improveRounds = 20,
        private bool $stable = true
    ) {
        $inventory = pitchInventory();
        foreach ($fixedStays as $stay) {
            $this->fixedByPitch[$stay['pitch']][] = $stay;
            if (is_int($stay['effective'] ?? null) && ($inventory[$stay['pitch']]['protected'] ?? false)) {
                $this->fixedLong[$inventory[$stay['pitch']]['column']][] = $stay;
            }
        }
        $this->panelGroups = $panelGroups ?? pitchPanelGroups();
    }

    /**
     * Allocate the movable reservations.
     *
     * Each reservation: ['id' => int|string, 'group' => string,
     *   'arrival' => string, 'departure' => string, 'booked' => string,
     *   'effective' => ?int (tenths; null = no usable length), 'power' => bool,
     *   'current' => ?int (pitch it holds now, optional)].
     *
     * @return array<int|string, array{pitch: ?int, reason: string}> keyed by id
     */
    public function allocate(array $movable): array
    {
        $this->res          = [];
        $this->groupMembers = [];
        $this->assigned     = [];
        $this->byPitch      = [];

        foreach ($movable as $r) {
            $r['nights']   = stayNights($r['arrival'], $r['departure']);
            $r['eligible'] = $r['effective'] === null ? [] : eligiblePitches($r['effective'], $r['power']);
            // The 9 m pitches that only the exception (step 5) opens to this vehicle: not part of 'eligible' on purpose.
            $r['exception'] = $r['effective'] === null ? [] : array_values(array_diff(eligiblePitches($r['effective'], $r['power'], true), $r['eligible']));
            // A power vehicle of 7.2/7.4 m cannot be served by a 7.5 m pitch without power while a 9 m pitch (all have power) is
            // an option: those pitches move from 'eligible' to the last resort 'fallback' (step 5).
            $r['fallback'] = [];
            if ($r['exception'] !== [] && $r['power']) {
                $inventory = pitchInventory();
                $r['fallback'] = array_values(array_filter($r['eligible'], fn (int $p): bool => !$inventory[$p]['power']));
                $r['eligible'] = array_values(array_diff($r['eligible'], $r['fallback']));
            }
            $this->res[$r['id']] = $r;
            $this->groupMembers[$r['group']][] = $r['id'];
        }

        // 1. Processing order: longest stay, earliest booking, group, id.
        $order = array_keys($this->res);
        usort($order, function ($x, $y): int {
            $a = $this->res[$x];
            $b = $this->res[$y];
            return [$b['nights'], $a['booked'], $a['group'], $a['id']]
               <=> [$a['nights'], $b['booked'], $b['group'], $b['id']];
        });

        // 0. Stability: keep every current pitch that is still valid.
        if ($this->stable) {
            foreach ($order as $id) {
                $current = $this->res[$id]['current'] ?? null;
                if ($current !== null
                    && in_array($current, $this->res[$id]['eligible'], true)
                    && $this->conflicts($id, $current, []) === []) {
                    $this->assign($id, $current);
                }
            }
        }

        // 2-3. Place the others.
        $decisions = [];
        foreach ($order as $id) {
            if ($this->res[$id]['effective'] === null) {
                $decisions[$id] = ['pitch' => null, 'reason' => 'no usable length'];
                continue;
            }
            if (!isset($this->assigned[$id])) {
                $this->place($id, $this->maxDepth, []);
            }
        }

        $this->improve($order);

        // 5. The overflow exception, last: only reservations that found no pitch, only free 9 m pitches.
        $this->placeOverflowException($order);

        foreach ($order as $id) {
            if (isset($decisions[$id])) {
                continue;
            }
            $decisions[$id] = isset($this->assigned[$id])
                ? ['pitch' => $this->assigned[$id], 'reason' => $this->describe($id)]
                : ['pitch' => null, 'reason' => 'no eligible pitch free'];
        }

        return $decisions;
    }

    /**
     * Put reservation $id on a pitch, ejecting others if needed.
     *
     * @param array $locked Ids already being placed higher up the chain; they
     *                      must not be ejected again (prevents endless loops).
     */
    private function place(int|string $id, int $depth, array $locked): bool
    {
        $locked[$id] = true;
        $ranked = $this->rankedCandidates($id);

        // Pass 1: a pitch that is simply free.
        foreach ($ranked as $pitch) {
            if ($this->conflicts($id, $pitch, $locked) === []) {
                $this->assign($id, $pitch);
                return true;
            }
        }

        if ($depth <= 0) {
            return false;
        }

        // Pass 2: ejection chain.
        foreach ($ranked as $pitch) {
            $victims = $this->conflicts($id, $pitch, $locked);
            if ($victims === null || count($victims) > self::MAX_EJECT) {
                continue;
            }

            $snapshot = [$this->assigned, $this->byPitch];   // copies: arrays are values in PHP
            foreach ($victims as $victim) {
                $this->unassign($victim);
            }
            $this->assign($id, $pitch);

            $ok = true;
            foreach ($victims as $victim) {
                if (!$this->place($victim, $depth - 1, $locked)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
            [$this->assigned, $this->byPitch] = $snapshot;   // roll back
        }

        return false;
    }

    /**
     * Step 5: the 9 m pitches for 7.2 / 7.4 m vehicles that no 7.5 m pitch can serve (see the file header).
     *
     * Runs after the improvement pass and is not followed by another one: a later improvement could move a vehicle
     * onto a 9 m pitch while a 7.5 m pitch is free (a power vehicle gains a tier there), which is exactly what the
     * exception forbids. Each candidate must be completely free for the stay (no ejection), so a 9 m vehicle already
     * placed is never displaced. For each unplaced vehicle the tiers are tried in order: the 9 m pitches (exception), then,
     * for a power vehicle only, the 7.5 m pitches without power. The pitch held on the previous run is tried first inside
     * its tier, so the vehicle does not hop.
     *
     * @param array $order Reservation ids in processing order (longest stay first).
     */
    private function placeOverflowException(array $order): void
    {
        foreach ($order as $id) {
            if (isset($this->assigned[$id]) || ($this->res[$id]['exception'] === [] && $this->res[$id]['fallback'] === [])) {
                continue;
            }
            $current = $this->res[$id]['current'] ?? null;
            foreach ([$this->res[$id]['exception'], $this->res[$id]['fallback']] as $tier) {
                if ($tier === []) {
                    continue;
                }
                $ranked = $this->rankedCandidates($id, $tier);
                if ($this->stable && $current !== null && in_array($current, $ranked, true)) {
                    array_unshift($ranked, $current);
                }
                foreach ($ranked as $pitch) {
                    if ($this->conflicts($id, $pitch, []) === []) {
                        $this->assign($id, $pitch);
                        break 2;
                    }
                }
            }
        }
    }

    /**
     * Improvement pass (step 4 of the strategy in the file header).
     *
     * For each reservation EVERY move to another eligible pitch (or swap with the single reservation holding it)
     * is tried, and the best one that improves the whole allocation is kept, not merely the first that helps: with
     * several ways to remove a street-order inversion the one that leaves everybody best placed wins.
     *
     * @param array $order Reservation ids in processing order.
     */
    private function improve(array $order): void
    {
        for ($round = 0; $round < $this->improveRounds; $round++) {
            $best     = $this->potential();
            $improved = false;

            foreach ($order as $id) {
                if (!isset($this->assigned[$id])) {
                    continue;
                }
                $old    = $this->assigned[$id];
                $chosen = null;

                foreach ($this->res[$id]['eligible'] as $pitch) {
                    if ($pitch === $old) {
                        continue;
                    }
                    $holders = $this->conflicts($id, $pitch, []);
                    if ($holders === null || count($holders) > 1) {
                        continue;   // blocked by a guest on site, or too many to swap with
                    }

                    $snapshot = [$this->assigned, $this->byPitch];
                    if ($this->applyMove($id, $old, $pitch, $holders)) {
                        // A move between two pitches outside the 9 m set cannot change the street-order count.
                        $inventory = pitchInventory();
                        $candidate = $this->potential(($inventory[$old]['protected'] || $inventory[$pitch]['protected']) ? null : $best[0]);
                        // Every move, settled reservation or not, is judged on all six totals: a better
                        // street position alone (the sixth total) is enough to move a reservation.
                        $better = $candidate < $best;   // array comparison: left to right, all six totals
                        if ($better && ($chosen === null || $candidate < $chosen['potential'])) {
                            $chosen = ['pitch' => $pitch, 'holders' => $holders, 'potential' => $candidate];
                        }
                    }
                    [$this->assigned, $this->byPitch] = $snapshot;       // roll back; the best move is applied below
                }

                if ($chosen !== null) {
                    $this->applyMove($id, $old, $chosen['pitch'], $chosen['holders']);
                    $best     = $chosen['potential'];
                    $improved = true;
                } else {
                    // No single move helps. A group may still need to move AS A WHOLE (see regroup()).
                    $regrouped = $this->regroup($id, $best);
                    if ($regrouped !== null) {
                        $best     = $regrouped;
                        $improved = true;
                    }
                }
            }

            if (!$improved) {
                return;
            }
        }
    }

    /**
     * Group move: put $id on a free pitch and re-seat every group mate beside it.
     *
     * Why this exists: the single moves of improve() shift ONE reservation at a time. A pair that sits far apart
     * (say 5 and 3) cannot be repaired that way when the good place for both is elsewhere (say 40 and 41): moving
     * only one of them makes the distance to the other worse, so the move is rejected. Here the pitch of $id is the
     * "anchor"; the mates are lifted off and each takes its best-ranked FREE pitch given the anchor (rankedCandidates
     * puts group distance right after the power tier). The result is kept only if the whole allocation improves.
     *
     * @param array $best Potential of the current allocation.
     * @return array|null The new (better) potential after applying the best group move, or null when none helps
     *                    (the allocation is then left exactly as it was).
     */
    private function regroup(int|string $id, array $best): ?array
    {
        $mates = array_values(array_filter(
            $this->groupMembers[$this->res[$id]['group']],
            fn ($m) => $m !== $id && isset($this->assigned[$m])
        ));
        if ($mates === []) {
            return null;
        }

        $before = [$this->assigned, $this->byPitch];
        $chosen = null;

        foreach ($this->res[$id]['eligible'] as $anchor) {
            if ($anchor === $this->assigned[$id] || $this->conflicts($id, $anchor, []) !== []) {
                continue;   // same pitch, or not free: single moves and swaps already cover those
            }

            $this->unassign($id);
            foreach ($mates as $mate) {
                $this->unassign($mate);
            }
            $this->assign($id, $anchor);

            $ok = true;
            foreach ($mates as $mate) {
                $seat = null;
                foreach ($this->rankedCandidates($mate) as $pitch) {
                    if ($this->conflicts($mate, $pitch, []) === []) {
                        $seat = $pitch;
                        break;
                    }
                }
                if ($seat === null) {
                    $ok = false;   // a mate has no free pitch: this anchor is not usable
                    break;
                }
                $this->assign($mate, $seat);
            }

            if ($ok) {
                $candidate = $this->potential();
                if ($candidate < $best && ($chosen === null || $candidate < $chosen['potential'])) {
                    $chosen = ['state' => [$this->assigned, $this->byPitch], 'potential' => $candidate];
                }
            }
            [$this->assigned, $this->byPitch] = $before;   // roll back; the best group move is applied below
        }

        if ($chosen === null) {
            return null;
        }
        [$this->assigned, $this->byPitch] = $chosen['state'];

        return $chosen['potential'];
    }

    /**
     * Move reservation $id from $old to $pitch; when another reservation holds $pitch it takes $old (a swap).
     *
     * @param array $holders Result of conflicts() for $id on $pitch: no holder, or exactly one.
     * @return bool false when the holder cannot take $old (the caller rolls back).
     */
    private function applyMove(int|string $id, int $old, int $pitch, array $holders): bool
    {
        $this->unassign($id);
        if ($holders === []) {
            $this->assign($id, $pitch);                              // move to a free pitch

            return true;
        }
        $other = $holders[0];                                        // swap with its holder
        $this->unassign($other);
        $this->assign($id, $pitch);
        if (in_array($old, $this->res[$other]['eligible'], true) && $this->conflicts($other, $old, []) === []) {
            $this->assign($other, $old);

            return true;
        }

        return false;
    }

    /**
     * Quality of the whole allocation as a list of six totals, smaller is better,
     * compared left to right: street-order inversions, power tier, group distance, levels up, slack,
     * and nights x street rank (so long stays are pulled toward the far pitches).
     *
     * @param int|null $inversions The inversion count when the caller already knows it (a move that touches no
     *                             nine-metre pitch cannot change it); null = count them.
     */
    private function potential(?int $inversions = null): array
    {
        $total = [$inversions ?? $this->streetInversions(), 0, 0, 0, 0, 0];
        foreach ($this->assigned as $id => $pitch) {
            $r = $this->res[$id];

            $groupPitches = [];
            foreach ($this->groupMembers[$r['group']] as $mate) {
                if ($mate !== $id && isset($this->assigned[$mate])) {
                    $groupPitches[] = $this->assigned[$mate];
                }
            }
            $busyPower = ($r['power'] && $this->panelGroups !== []) ? $this->busyPowerPitches($id) : [];

            $score = pitchScore($r['effective'], $r['power'], $pitch, $groupPitches,
                panelConflict($pitch, $busyPower, $this->panelGroups));

            $total[1] += $score[0];   // power tier
            $total[2] += $score[1];   // group distance
            $total[3] += $score[2];   // levels up
            $total[4] += $score[3];   // slack
            $total[5] += $r['nights'] * $score[4];   // nights x street rank
        }

        return $total;
    }

    /**
     * Street order: does a LONGER vehicle sit nearer the street than a shorter one? Only pairs on the nine-metre
     * pitches in the same column count. Row 0 is the street side of a column, so a bigger row is further away.
     * Equal lengths never conflict.
     */
    private function inverted(int $effectiveA, int $pitchA, int $effectiveB, int $pitchB): bool
    {
        $inventory = pitchInventory();
        $a = $inventory[$pitchA];
        $b = $inventory[$pitchB];
        if (!$a['protected'] || !$b['protected'] || $a['column'] !== $b['column'] || $effectiveA === $effectiveB) {
            return false;
        }

        return $effectiveA > $effectiveB ? $a['row'] < $b['row'] : $a['row'] > $b['row'];
    }

    /**
     * How many street-order inversions the current allocation has (movable reservations among themselves and
     * against the guests on site / frozen stays whose length is known). Public so the engine can report the
     * ones it could not remove.
     */
    public function streetInversions(): int
    {
        $count = 0;
        foreach (self::protectedColumns() as $column => $pitches) {
            $stays = [];   // every stay on this column's nine-metre pitches: [pitch, effective, arrival, departure, movable?]
            foreach ($pitches as $pitch) {
                foreach ($this->byPitch[$pitch] ?? [] as $id) {
                    $r = $this->res[$id];
                    $stays[] = [$pitch, $r['effective'], $r['arrival'], $r['departure'], true];
                }
            }
            if ($stays === []) {
                continue;
            }
            foreach ($this->fixedLong[$column] ?? [] as $f) {
                $stays[] = [$f['pitch'], $f['effective'], $f['arrival'], $f['departure'], false];
            }

            for ($i = 0, $n = count($stays); $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if (!$stays[$i][4] && !$stays[$j][4]) {
                        continue;   // two fixed stays: the staff's data, not the engine's output
                    }
                    if ($this->inverted($stays[$i][1], $stays[$i][0], $stays[$j][1], $stays[$j][0])
                        && stayIntervalsOverlap($stays[$i][2], $stays[$i][3], $stays[$j][2], $stays[$j][3])) {
                        $count++;
                    }
                }
            }
        }

        return $count;
    }

    /** The nine-metre pitches of each column, [column letter => [pitch, ...]]. Built once. */
    private static function protectedColumns(): array
    {
        static $columns = null;
        if ($columns === null) {
            $columns = [];
            foreach (pitchInventory() as $number => $pitch) {
                if ($pitch['protected']) {
                    $columns[$pitch['column']][] = $number;
                }
            }
        }

        return $columns;
    }

    /** Inversions reservation $id would have if it sat on $pitch now (for ranking candidates). */
    private function inversionsAt(int|string $id, int $pitch): int
    {
        $inventory = pitchInventory();
        if (!$inventory[$pitch]['protected']) {
            return 0;
        }
        $column = $inventory[$pitch]['column'];
        $r      = $this->res[$id];
        $count  = 0;
        foreach (self::protectedColumns()[$column] as $otherPitch) {
            foreach ($this->byPitch[$otherPitch] ?? [] as $otherId) {
                if ($otherId === $id) {
                    continue;
                }
                $o = $this->res[$otherId];
                if ($this->inverted($r['effective'], $pitch, $o['effective'], $otherPitch)
                    && stayIntervalsOverlap($r['arrival'], $r['departure'], $o['arrival'], $o['departure'])) {
                    $count++;
                }
            }
        }
        foreach ($this->fixedLong[$column] ?? [] as $f) {
            if ($this->inverted($r['effective'], $pitch, $f['effective'], $f['pitch'])
                && stayIntervalsOverlap($r['arrival'], $r['departure'], $f['arrival'], $f['departure'])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Stays that would collide with reservation $id on $pitch.
     *
     * @return int[]|string[]|null  Ids of movable reservations that could be
     *         ejected (empty list = pitch free); null = blocked for good by a
     *         fixed stay or by a reservation locked in the current chain.
     */
    private function conflicts(int|string $id, int $pitch, array $locked): ?array
    {
        $r = $this->res[$id];

        foreach ($this->fixedByPitch[$pitch] ?? [] as $stay) {
            if (stayIntervalsOverlap($r['arrival'], $r['departure'], $stay['arrival'], $stay['departure'])) {
                return null;
            }
        }

        $victims = [];
        foreach ($this->byPitch[$pitch] ?? [] as $otherId) {
            if ($otherId === $id) {
                continue;
            }
            $o = $this->res[$otherId];
            if (stayIntervalsOverlap($r['arrival'], $r['departure'], $o['arrival'], $o['departure'])) {
                if (isset($locked[$otherId])) {
                    return null;
                }
                $victims[] = $otherId;
            }
        }

        return $victims;
    }

    /** Eligible pitches of $id, best first (or the given $pitches, best first: used by the exception pass). */
    private function rankedCandidates(int|string $id, ?array $pitches = null): array
    {
        $r = $this->res[$id];

        // Pitches of group mates already placed (for the group-distance criterion).
        $groupPitches = [];
        foreach ($this->groupMembers[$r['group']] as $mate) {
            if ($mate !== $id && isset($this->assigned[$mate])) {
                $groupPitches[] = $this->assigned[$mate];
            }
        }

        $busyPower = ($r['power'] && $this->panelGroups !== []) ? $this->busyPowerPitches($id) : [];

        $scored = [];
        foreach ($pitches ?? $r['eligible'] as $pitch) {
            // Street order comes first: fewest inversions, then the manager's usual criteria.
            $scored[$pitch] = array_merge([$this->inversionsAt($id, $pitch)], pitchScore(
                $r['effective'],
                $r['power'],
                $pitch,
                $groupPitches,
                panelConflict($pitch, $busyPower, $this->panelGroups)
            ));
        }
        uasort($scored, 'compareScores');

        return array_keys($scored);
    }

    /** Pitches (inside panel groups) holding a power stay that overlaps $id. */
    private function busyPowerPitches(int|string $id): array
    {
        $r    = $this->res[$id];
        $busy = [];
        foreach (array_merge(...$this->panelGroups) as $pitch) {
            foreach ($this->fixedByPitch[$pitch] ?? [] as $stay) {
                if ($stay['power']
                    && stayIntervalsOverlap($r['arrival'], $r['departure'], $stay['arrival'], $stay['departure'])) {
                    $busy[] = $pitch;
                }
            }
            foreach ($this->byPitch[$pitch] ?? [] as $otherId) {
                $o = $this->res[$otherId];
                if ($otherId !== $id && $o['power']
                    && stayIntervalsOverlap($r['arrival'], $r['departure'], $o['arrival'], $o['departure'])) {
                    $busy[] = $pitch;
                }
            }
        }

        return $busy;
    }

    private function assign(int|string $id, int $pitch): void
    {
        $this->assigned[$id]   = $pitch;
        $this->byPitch[$pitch][] = $id;
    }

    private function unassign(int|string $id): void
    {
        $pitch = $this->assigned[$id];
        unset($this->assigned[$id]);
        $this->byPitch[$pitch] = array_values(array_diff($this->byPitch[$pitch], [$id]));
    }

    /** One-line explanation of a final decision, for the dry-run report. */
    private function describe(int|string $id): string
    {
        $r     = $this->res[$id];
        $pitch = $this->assigned[$id];
        $p     = pitchInventory()[$pitch];
        $up    = $p['level'] - (vehicleLevel($r['effective']) ?? 0);

        $parts = [sprintf('%.1f m pitch, %d level(s) up', $p['length'] / 10, $up)];
        if (in_array($pitch, $r['exception'], true)) {
            $parts[] = $r['power'] ? 'overflow exception: no 7.5 m pitch with power free' : 'overflow exception: no 7.5 m pitch free';
        } elseif (in_array($pitch, $r['fallback'], true)) {
            $parts[] = 'last resort: no 7.5 m pitch with power and no 9 m pitch free';
        }
        if ($r['power']) {
            $parts[] = $p['power'] ? 'power pitch' : 'non-power pitch';
        }
        $mates = array_filter($this->groupMembers[$r['group']], fn ($m) => $m !== $id && isset($this->assigned[$m]));
        if ($mates !== []) {
            $nearest = min(array_map(fn ($m) => pitchDistance($pitch, $this->assigned[$m]), $mates));
            $parts[] = $nearest >= 99 ? 'group mate not adjacent (different area)' : "group mate {$nearest} step(s) away";
        }

        return implode(', ', $parts);
    }
}
