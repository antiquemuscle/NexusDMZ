<?php

namespace App\Services\Relay;

use App\Jobs\ProjectEvents;
use App\Models\Person;
use App\Models\PersonContact;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\School;
use App\Models\SchoolStudent;
use App\Services\Feed;
use App\Services\Purge;
use App\Support\Normalize;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * On a satellite DMZ: applies a batch pushed by the Sun (SunPush). The Sun
 * has already matched people, so its DMZ student IDs are kept as they are.
 * Everything is idempotent: the same batch twice changes nothing. Events go
 * through the same projection as events from a school, so the satellite's
 * tables and console feed look exactly as if the schools had sent to it.
 */
class SatelliteIntake
{
    /** @var array<string, School> */
    private array $schools = [];

    public function __construct(private Feed $feed, private Purge $purge) {}

    /** @return array{applied: int, events: int} */
    public function apply(array $items): array
    {
        $project = [];
        $events = 0;
        DB::transaction(function () use ($items, &$project, &$events) {
            foreach ($items as $item) {
                match ($item['kind']) {
                    'student' => $this->student($item),
                    'purge' => $this->purgeStudent($item['dmz_id']),
                    'question' => $this->question($item),
                    'event' => (function () use ($item, &$project, &$events) {
                        $school = $this->school($item['school']);
                        $events += DB::table('events')->insertOrIgnore([
                            'school_id' => $school->id,
                            'source_event_id' => $item['id'],
                            'type' => $item['type'],
                            'format_version' => $item['format_version'],
                            'dmz_id' => $item['payload']['dmz_student_id'] ?? null,
                            'occurred_at' => Carbon::parse($item['occurred_at'])->utc(),
                            'payload' => json_encode($item['payload']),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $school->forceFill(['last_event_at' => now()])->saveQuietly();
                        $project[$school->id] = true;
                    })(),
                };
            }
        });
        foreach (array_keys($project) as $schoolId) {
            ProjectEvents::dispatch($schoolId);
        }

        return ['applied' => count($items), 'events' => $events];
    }

    private function school(array $s): School
    {
        if (isset($this->schools[$s['uid']])) {
            return $this->schools[$s['uid']];
        }
        $school = School::firstOrCreate(['uid' => $s['uid']], ['name' => $s['name'], 'via_sun' => true]);
        if ($school->name !== $s['name']) {
            $school->update(['name' => $s['name']]);
        }

        return $this->schools[$s['uid']] = $school;
    }

    private function student(array $item): void
    {
        $person = Person::firstOrNew(['dmz_id' => $item['dmz_id']]);
        $before = $person->exists ? Feed::studentData($person) : null;
        $person->fill([
            'first_name' => $item['first_name'],
            'last_name' => $item['last_name'],
            'first_key' => Normalize::name($item['first_name']),
            'last_key' => Normalize::name($item['last_name']),
        ])->save();
        $contacts = array_merge(
            array_map(fn ($e) => ['email', Normalize::email($e)], $item['emails'] ?? []),
            array_map(fn ($p) => ['phone', Normalize::phone($p)], $item['phones'] ?? []),
        );
        foreach ($contacts as [$kind, $value]) {
            if ($value) {
                PersonContact::firstOrCreate(['person_id' => $person->id, 'kind' => $kind, 'value' => $value]);
            }
        }
        $newLogin = false;
        $firstSchool = null;
        foreach ($item['logins'] ?? [] as $login) {
            $school = $this->school($login['school']);
            $firstSchool ??= $school;
            $row = SchoolStudent::updateOrCreate(
                ['school_id' => $school->id, 'lms_user_id' => $login['lms_user_id']],
                ['person_id' => $person->id, 'match' => $login['match'], 'possible_duplicate_at' => $login['possible_duplicate_at'] ?? null],
            );
            $newLogin = $newLogin || $row->wasRecentlyCreated;
        }
        if ($firstSchool && ($newLogin || Feed::studentData($person) !== $before)) {
            $this->feed->student($person, $firstSchool->id);
        }
    }

    private function purgeStudent(string $dmzId): void
    {
        if (Person::where('dmz_id', $dmzId)->exists()) {
            $this->purge->person($dmzId, 'Purged on the Sun DMZ');
        }
    }

    private function question(array $item): void
    {
        $school = $this->school($item['school']);
        $question = Question::firstOrCreate(
            ['school_id' => $school->id, 'serial' => $item['serial']],
            ['current_version' => $item['version']],
        );
        QuestionVersion::firstOrCreate(['question_id' => $question->id, 'version' => $item['version']], ['content' => $item['content']]);
        $question->update([
            'current_version' => max($question->current_version, $item['version']),
            'objective_code' => $item['objective_code'] ?? $question->objective_code,
            'concentration_code' => $item['concentration_code'] ?? $question->concentration_code,
        ]);
    }
}
