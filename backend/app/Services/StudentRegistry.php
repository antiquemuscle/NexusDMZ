<?php

namespace App\Services;

use App\Models\Person;
use App\Models\PersonContact;
use App\Models\School;
use App\Models\SchoolStudent;
use App\Services\Enroll\Reports;
use App\Support\Normalize;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Student registration (intent/32 decisions 20-22, 32): NexusLMS sends a
 * login's names, email and phones; the DMZ decides whether this is a new
 * person or one it already knows (from this school or another), and
 * answers with the DMZ student ID.
 *
 * Matching rules (decision 32):
 * - first name, last name, email and phone all the same = the same person;
 * - first name, last name and phone the same, email different = also the
 *   same person (people change email more than phones);
 * - names ignore case and spacing, phones are digits (+1 assumed), any of
 *   a person's phones or emails may match.
 *
 * A known person arriving on a NEW NexusLMS login is a possible duplicate
 * (decision 22): flagged here, clarified in NexusLMS. The DMZ never merges
 * or refuses logins; accounts are NexusLMS's business.
 */
class StudentRegistry
{
    public function __construct(private Feed $feed) {}

    /**
     * @param  array{lms_user_id: int, first_name: string, last_name: string, email?: ?string, phones?: list<string>}  $input
     * @return array{dmz_student_id: string, match: string, possible_duplicate: bool}
     */
    public function register(School $school, array $input): array
    {
        return DB::transaction(function () use ($school, $input) {
            $first = Normalize::name($input['first_name']);
            $last = Normalize::name($input['last_name']);
            $email = Normalize::email($input['email'] ?? null);
            $phones = array_values(array_unique(array_filter(array_map([Normalize::class, 'phone'], $input['phones'] ?? []))));

            $existing = SchoolStudent::where('school_id', $school->id)->where('lms_user_id', $input['lms_user_id'])->first();
            if ($existing) {
                // A login already registered: keep its person, refresh its contacts.
                $person = $existing->person;
                $before = Feed::studentData($person);
                $person->update(['first_name' => trim($input['first_name']), 'last_name' => trim($input['last_name']), 'first_key' => $first, 'last_key' => $last]);
                $this->addContacts($person, $email, $phones);
                if (Feed::studentData($person) !== $before) {
                    $this->feed->student($person, $school->id);
                }

                return ['dmz_student_id' => $person->dmz_id, 'match' => $existing->match, 'possible_duplicate' => $existing->possible_duplicate_at !== null && $existing->duplicate_resolution === null];
            }

            $person = $this->find($first, $last, $email, $phones);
            $match = $person ? 'known' : 'new';
            $person ??= Person::create([
                'dmz_id' => 'dmz_'.strtolower((string) Str::ulid()),
                'first_name' => trim($input['first_name']),
                'last_name' => trim($input['last_name']),
                'first_key' => $first,
                'last_key' => $last,
            ]);
            // Same email as a login we already know: the same person, nothing to review.
            $sameEmail = $match === 'known' && $email !== null && $person->contacts()->where('kind', 'email')->where('value', $email)->exists();
            $this->addContacts($person, $email, $phones);

            // Known, through another login (here or in another school): a possible duplicate.
            $duplicate = $match === 'known';
            SchoolStudent::create([
                'school_id' => $school->id,
                'lms_user_id' => $input['lms_user_id'],
                'person_id' => $person->id,
                'match' => $match,
                'possible_duplicate_at' => $duplicate ? now() : null,
            ]);
            // Always on a new login (even when nothing about the person changed):
            // consoles and satellites learn the student is at this school.
            $this->feed->student($person, $school->id);
            // Round 3 decision 75: a possible duplicate goes to the reporting
            // channel, unless the new login has an email the person already had.
            if ($duplicate && ! $sameEmail) {
                app(Reports::class)->raise('possible_duplicate', $school->id,
                    'A new login matched a student already known by name or phone, with a different email.',
                    ['match' => 'known', 'logins' => $person->schoolStudents()->count()], (int) $input['lms_user_id'], $person->dmz_id);
            }

            return ['dmz_student_id' => $person->dmz_id, 'match' => $match, 'possible_duplicate' => $duplicate];
        });
    }

    /** @param list<string> $phones */
    private function find(string $first, string $last, ?string $email, array $phones): ?Person
    {
        if ($phones === []) {
            return null; // both rules need a phone
        }
        $candidates = Person::where('first_key', $first)->where('last_key', $last)
            ->whereHas('contacts', fn ($q) => $q->where('kind', 'phone')->whereIn('value', $phones))
            ->orderBy('id')->get();
        if ($candidates->isEmpty()) {
            return null;
        }
        // Rule 1 (all four) is preferred; rule 2 (email different) otherwise.
        if ($email) {
            $all = $candidates->first(fn (Person $p) => $p->contacts()->where('kind', 'email')->where('value', $email)->exists());
            if ($all) {
                return $all;
            }
        }

        return $candidates->first();
    }

    /** @param list<string> $phones */
    private function addContacts(Person $person, ?string $email, array $phones): void
    {
        $rows = array_merge($email ? [['email', $email]] : [], array_map(fn ($p) => ['phone', $p], $phones));
        foreach ($rows as [$kind, $value]) {
            PersonContact::firstOrCreate(['person_id' => $person->id, 'kind' => $kind, 'value' => $value]);
        }
    }
}
