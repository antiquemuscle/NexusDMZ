<?php

namespace App\Services\Field;

use App\Models\AuditEntry;
use App\Models\FieldClaim;
use App\Models\FieldClass;
use App\Models\FieldClientKey;
use App\Models\FieldLocation;
use App\Models\FieldOffer;
use App\Models\FieldOfferStudent;
use App\Models\FieldOutbox;
use App\Models\FieldResult;
use App\Models\Hub;
use App\Models\Instructor;
use App\Models\PracticalEnrollment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dispatch (KIOSK-001 v1.1 section 6.2; intent/36 decision 28). Students
 * waiting for a class are grouped first by course and preferred date, then
 * placed at the best-fit location (first choice 3 points, any other choice
 * 1), each tagged with how well it fits them. Each group is a proposed
 * class offered to the instructors at that location; the first to claim it
 * gets the class with its roster, and NexusLMS is told the class is set.
 */
class Dispatch
{
    public function __construct(private Lookup $lookup, private Claims $claims) {}

    /**
     * Students who can be grouped: open, a preferred date from today on, at
     * least one lesson free to claim, and not already in a proposed class or
     * holding a live claim.
     *
     * @return Collection<int, PracticalEnrollment>
     */
    public function waiting(): Collection
    {
        $inOffer = FieldOfferStudent::whereHas('offer', fn ($q) => $q->where('status', 'proposed'))->pluck('practical_enrollment_id');
        $claimed = FieldClaim::live()->pluck('practical_enrollment_id');

        $today = now(config('dmz.local_timezone'))->toDateString();

        return PracticalEnrollment::where('status', 'open')
            ->where(fn ($q) => $q->whereRaw("preferences->>'preferred_date' >= ?", [$today])->orWhereRaw("preferences->>'alternate_date' >= ?", [$today]))
            ->whereNotIn('id', $inOffer->merge($claimed)->unique()->all())
            ->orderBy('id')->get()
            ->filter(fn (PracticalEnrollment $p) => collect($p->lessons)->contains(fn ($l) => Lookup::claimable($this->lookup->lessonState($p, $l['lesson_id'])['status'])))
            ->values();
    }

    /**
     * Rebuild the proposed classes: unclaimed proposals are replaced; claimed
     * classes are never touched.
     *
     * @return array{offers: int, students: int, no_location: list<string>}
     */
    public function group(string $by): array
    {
        return DB::transaction(function () use ($by) {
            DB::select('select pg_advisory_xact_lock(?)', [71_360_037]);
            FieldOffer::where('status', 'proposed')->update(['status' => 'cancelled']);
            $offers = $students = 0;
            $noLocation = [];
            // Round 10: a class never mixes companies (a hub is approved by one company's MSA).
            $dates = $this->dates($waiting = $this->waiting());
            $cohorts = $waiting->groupBy(fn (PracticalEnrollment $p) => $this->base($p).'|'.$dates[$p->id]);
            foreach ($cohorts as $cohort) {
                $location = $this->bestFit($cohort);
                if (! $location) {
                    $noLocation = array_merge($noLocation, $cohort->pluck('code')->all());

                    continue;
                }
                $first = $cohort->first();
                foreach ($cohort->chunk(FieldClass::MAX_STUDENTS) as $chunk) {
                    $offer = FieldOffer::create(['school_uid' => $first->school_uid, 'school_name' => $first->school_name,
                        'course_id' => $first->course['id'] ?? 0, 'course_title' => $first->course['title'] ?? '',
                        'session_date' => $dates[$first->id], 'field_location_id' => $location->id]);
                    foreach ($chunk as $p) {
                        $offer->students()->create(['practical_enrollment_id' => $p->id, 'fit' => $this->fit($p, $location, $dates[$p->id])]);
                        $students++;
                    }
                    $offers++;
                }
            }
            AuditEntry::record('dispatch_grouped', null, ['offers' => $offers, 'students' => $students, 'no_location' => count($noLocation)], $by);

            return ['offers' => $offers, 'students' => $students, 'no_location' => $noLocation];
        });
    }

    /** School, course and company: a class never mixes them (round 10). */
    private function base(PracticalEnrollment $p): string
    {
        return implode('|', [$p->school_uid, $p->course['id'] ?? 0, $p->company_code ?: Hub::RETAIL]);
    }

    /**
     * Each waiting student's class date (user, 2026-12-26: the alternate
     * date is there to help fill classes). Everyone starts on their
     * preferred date (the alternate if the preferred has passed). Then a
     * student moves to their other date when more students are on it than
     * the class they'd leave (themselves not counted), and it is not full
     * (40). Repeated until nobody moves: each move makes a bigger class out
     * of a smaller one, so it always ends.
     *
     * @param  Collection<int, PracticalEnrollment>  $waiting
     * @return array<int, string> enrollment id => YYYY-MM-DD
     */
    private function dates(Collection $waiting): array
    {
        $today = now(config('dmz.local_timezone'))->toDateString();
        $options = $at = [];
        foreach ($waiting as $p) {
            $o = array_values(array_unique(array_filter([$p->preferences['preferred_date'] ?? null, $p->preferences['alternate_date'] ?? null],
                fn ($d) => is_string($d) && $d >= $today)));
            $options[$p->id] = $o;
            $at[$p->id] = $o[0];
        }
        $size = fn (string $base, string $date) => count(array_filter($at, fn ($d, $id) => $d === $date && $this->base($waiting->firstWhere('id', $id)) === $base, ARRAY_FILTER_USE_BOTH));
        for ($round = 0; $round < 100; $round++) {
            $moved = false;
            foreach ($waiting as $p) {
                if (count($options[$p->id]) < 2) {
                    continue;
                }
                $other = $options[$p->id][0] === $at[$p->id] ? $options[$p->id][1] : $options[$p->id][0];
                $base = $this->base($p);
                $there = $size($base, $other);
                if ($there > $size($base, $at[$p->id]) - 1 && $there < FieldClass::MAX_STUDENTS) {
                    $at[$p->id] = $other;
                    $moved = true;
                }
            }
            if (! $moved) {
                break;
            }
        }

        return $at;
    }

    /** The location with the most points across the cohort (ties: more first choices, then name). */
    private function bestFit(Collection $cohort): ?FieldLocation
    {
        $points = $firsts = [];
        $known = FieldLocation::where('active', true)->get()->keyBy('id');
        foreach ($cohort as $p) {
            foreach ($this->choices($p, $known) as $rank => $id) {
                $points[$id] = ($points[$id] ?? 0) + ($rank === 0 ? 3 : 1);
                $firsts[$id] = ($firsts[$id] ?? 0) + ($rank === 0 ? 1 : 0);
            }
        }
        if (! $points) {
            return null;
        }
        $best = collect($points)->keys()->sortBy(fn ($id) => [-$points[$id], -($firsts[$id] ?? 0), $known[$id]->name])->first();

        return $known[$best];
    }

    /**
     * The student's choices as active location ids, in their order. Round 10
     * (decisions 132-133): a choice is a hub id, taken only from the hubs of
     * the student's company code or RETAIL (the default list). A choice made
     * before hubs (names only) still matches a local location by name.
     *
     * @param  Collection<int, FieldLocation>  $known  active locations by id
     * @return list<int>
     */
    private function choices(PracticalEnrollment $p, Collection $known): array
    {
        $uids = array_values(array_filter((array) ($p->preferences['hubs'] ?? []), 'is_string'));
        $ids = [];
        if ($uids !== []) {
            $code = $p->company_code ?: Hub::RETAIL;
            $byUid = $known->filter(fn (FieldLocation $l) => $l->uid !== null && in_array($l->company_code, [$code, Hub::RETAIL], true))->keyBy('uid');
            foreach ($uids as $uid) {
                if ($loc = $byUid->get($uid)) {
                    $ids[] = $loc->id;
                }
            }
        } else {
            $byName = $known->whereNull('uid')->keyBy(fn (FieldLocation $l) => mb_strtolower($l->name));
            foreach (array_values((array) ($p->preferences['locations'] ?? [])) as $name) {
                if (is_string($name) && ($loc = $byName->get(mb_strtolower(trim($name))))) {
                    $ids[] = $loc->id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * How well the class fits the student. On their preferred date:
     * EXACT_DATE_LOC1 (first hub), EXACT_DATE_BACKUP_LOC (another hub they
     * chose), BEST_FIT_DATE_CONSOLIDATED (a hub they didn't choose; name kept
     * for the kiosk). On their alternate date: ALT_DATE_LOC1,
     * ALT_DATE_BACKUP_LOC, ALT_DATE_OTHER_LOC.
     */
    private function fit(PracticalEnrollment $p, FieldLocation $location, string $date): string
    {
        $rank = array_search($location->id, $this->choices($p, FieldLocation::where('active', true)->get()->keyBy('id')), true);
        if ($date !== ($p->preferences['preferred_date'] ?? null)) {
            return $rank === 0 ? 'ALT_DATE_LOC1' : ($rank === false ? 'ALT_DATE_OTHER_LOC' : 'ALT_DATE_BACKUP_LOC');
        }

        return $rank === 0 ? 'EXACT_DATE_LOC1' : ($rank === false ? 'BEST_FIT_DATE_CONSOLIDATED' : 'EXACT_DATE_BACKUP_LOC');
    }

    /** Proposed classes at the instructor's locations, from today on. @return Collection<int, FieldOffer> */
    public function offersFor(Instructor $i): Collection
    {
        return FieldOffer::with(['location', 'students.enrollment'])->where('status', 'proposed')
            ->where('session_date', '>=', now(config('dmz.local_timezone'))->toDateString())
            ->whereIn('field_location_id', $i->locations()->pluck('field_locations.id'))
            ->orderBy('session_date')->get();
    }

    /** What an instructor sees of an offer before claiming: first name and last initial only. */
    public function preview(FieldOffer $o): array
    {
        return [
            'offer_id' => $o->uid, 'session_date' => $o->session_date->toDateString(), 'location' => $o->location->name,
            'hub_id' => $o->location->uid, 'company_code' => $o->location->company_code,
            'school' => ['id' => $o->school_uid, 'name' => $o->school_name], 'course' => ['id' => $o->course_id, 'title' => $o->course_title],
            'students' => $o->students->map(fn (FieldOfferStudent $s) => [
                'name' => trim(($s->enrollment->student['first_name'] ?? '').' '.mb_substr($s->enrollment->student['last_name'] ?? '', 0, 1).'.'),
                'fit' => $s->fit, 'lessons' => count($s->enrollment->lessons),
                // Before a claim: when they're free and their gear, not their notes (user 2026-12-29).
                'availability' => $s->enrollment->preferences['availability'] ?? null,
                'gear' => (object) ($s->enrollment->preferences['gear'] ?? []),
            ])->values()->all(),
            'school_supplies' => self::supplies($o),
        ];
    }

    /** How many of the offer's students need gear from the school, to pack before the class. */
    public static function supplies(FieldOffer $o): array
    {
        $want = ['firearm_provider' => 'SCHOOL_LOANER', 'ammo_provider' => 'SCHOOL_PROVIDED', 'eye_provider' => 'SCHOOL', 'ear_provider' => 'SCHOOL'];
        $out = ['loaner_firearms' => 0, 'ammo' => 0, 'eye_protection' => 0, 'ear_protection' => 0];
        $names = array_combine(array_keys($want), array_keys($out));
        foreach ($o->students as $s) {
            foreach ($want as $k => $v) {
                if (($s->enrollment->preferences['gear'][$k] ?? null) === $v) {
                    $out[$names[$k]]++;
                }
            }
        }

        return $out;
    }

    /**
     * The first eligible instructor to claim gets the class: a session for
     * its date with every free lesson of every student claimed, and a "class
     * set" notice for NexusLMS per student.
     *
     * @return array{0: int, 1: array}
     */
    public function claim(Instructor $i, string $offerId, ?FieldClientKey $key, string $via = 'field app'): array
    {
        return DB::transaction(function () use ($i, $offerId, $key, $via) {
            $offer = FieldOffer::with(['location', 'students.enrollment'])->where('uid', $offerId)->lockForUpdate()->first();
            if (! $offer || ! $i->locations()->where('field_locations.id', $offer->field_location_id)->exists()) {
                return [404, ['error' => 'offer_not_found']];
            }
            if ($offer->status !== 'proposed') {
                return [409, ['error' => 'offer_taken']];
            }
            $class = $this->claims->openClass($i, "{$offer->location->name} · {$offer->course_title}", $offer->session_date->toDateString());
            $students = [];
            $any = false;
            foreach ($offer->students as $pos => $s) {
                $out = $this->claims->claim($i, $s->enrollment, 'all_available', $class);
                if ($out['claimed']) {
                    $any = true;
                    FieldOutbox::create(['kind' => 'class_set', 'practical_enrollment_id' => $s->practical_enrollment_id, 'payload' => [
                        'school_uid' => $s->enrollment->school_uid, 'lms_enrollment_id' => $s->enrollment->lms_enrollment_id,
                        'session_date' => $offer->session_date->toDateString(), 'location' => $offer->location->name, 'hub_id' => $offer->location->uid,
                    ]]);
                }
                $students[] = ['position' => $pos, 'status' => ! $out['claimed'] ? 'refused' : ($out['refused'] ? 'partly_claimed' : 'claimed')]
                    + ($out['refused'] ? ['refused' => $out['refused']] : [])
                    + ($out['claimed'] ? ['package' => $this->claims->package($s->enrollment, $out['claimed'], $i, $key)] : []);
            }
            if (! $any) {
                $offer->update(['status' => 'cancelled']);
                $class->update(['released_at' => now()]);

                return [409, ['error' => 'offer_empty']];
            }
            $offer->update(['status' => 'claimed', 'instructor_id' => $i->id, 'field_class_id' => $class->id, 'claimed_at' => now()]);
            AuditEntry::record('offer_claimed', "offer {$offer->uid}", ['session' => $class->uid, 'location' => $offer->location->name, 'date' => $offer->session_date->toDateString(), 'students' => count($students), 'via' => $via], $i->email);

            return [201, ['offer_id' => $offer->uid, 'session_id' => $class->uid, 'label' => $class->label, 'session_date' => $class->session_date->toDateString(),
                'location' => $offer->location->name, 'expires_at' => $class->expires_at->toIso8601ZuluString(),
                'store_offline' => (bool) $key?->offlinePackages() && ! $i->isExternal(), 'students' => $students]];
        });
    }

    /** A claimed class given up: its offer is cancelled and NexusLMS is told, so the students choose again. */
    public function classReleased(FieldClass $class): void
    {
        $offer = FieldOffer::with(['students.enrollment'])->where('field_class_id', $class->id)->where('status', 'claimed')->first();
        if (! $offer) {
            return;
        }
        $offer->update(['status' => 'cancelled']);
        // class_cancelled says it all: no class_done for these students afterwards.
        FieldOfferStudent::where('field_offer_id', $offer->id)->whereNull('done_at')->update(['done_at' => now()]);
        foreach ($offer->students as $s) {
            FieldOutbox::create(['kind' => 'class_cancelled', 'practical_enrollment_id' => $s->practical_enrollment_id, 'payload' => [
                'school_uid' => $s->enrollment->school_uid, 'lms_enrollment_id' => $s->enrollment->lms_enrollment_id, 'session_date' => $offer->session_date->toDateString(),
            ]]);
        }
    }

    /**
     * A student's part of a dispatched class is over (Hal's review, user
     * 2026-12-26): every lesson claimed for them in it has a final answer
     * from NexusLMS, was released (no-show, rescheduled) or expired.
     * NexusLMS is told once (class_done), so "When and where" opens again
     * for a retest or a new date; a dismissal still waits for the school.
     * Sent only for classes claimed from dispatch, the ones that lock it.
     */
    public function studentDone(FieldClaim $claim, string $reason): void
    {
        if (! $claim->field_class_id) {
            return;
        }
        $offer = FieldOffer::where('field_class_id', $claim->field_class_id)->where('status', 'claimed')->first();
        $seat = $offer ? FieldOfferStudent::where('field_offer_id', $offer->id)->where('practical_enrollment_id', $claim->practical_enrollment_id)->whereNull('done_at')->first() : null;
        if (! $seat) {
            return;
        }
        $claims = FieldClaim::where('field_class_id', $claim->field_class_id)->where('practical_enrollment_id', $claim->practical_enrollment_id)->get();
        $results = FieldResult::whereIn('field_claim_id', $claims->pluck('id'))->where('kind', 'attempt')->get()->keyBy('field_claim_id');
        foreach ($claims as $c) {
            $r = $results[$c->id] ?? null;
            $over = $r ? in_array($r->status, ['recorded', 'refused'], true) : ($c->status !== 'active' || $c->expires_at->isPast());
            if (! $over) {
                return;
            }
        }
        $seat->update(['done_at' => now()]);
        $p = PracticalEnrollment::find($claim->practical_enrollment_id);
        FieldOutbox::create(['kind' => 'class_done', 'practical_enrollment_id' => $p->id, 'payload' => [
            'school_uid' => $p->school_uid, 'lms_enrollment_id' => $p->lms_enrollment_id, 'session_date' => $offer->session_date->toDateString(),
            'reason' => $results->isNotEmpty() ? 'finished' : $reason,
        ]]);
        AuditEntry::record('class_done', "practical {$p->code}", ['session_date' => $offer->session_date->toDateString(), 'reason' => $results->isNotEmpty() ? 'finished' : $reason], 'dispatch');
    }
}
