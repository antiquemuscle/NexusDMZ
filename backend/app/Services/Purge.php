<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\CompanyLink;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\Person;
use App\Models\ProfileValue;
use App\Models\Report;
use App\Models\Seat;
use App\Services\Relay\CertificateFiles;
use App\Services\Relay\PracticalRecords;
use Illuminate\Support\Facades\DB;

/**
 * The administrator's purge (intent/32 decision 27): a person stays in the
 * DMZ until removed on purpose, for example a privacy request. Removes the
 * person, their contacts, logins, memberships, enrollments, answers,
 * permissions and every event about them, and (round 3) their profile
 * values and the reports about them. NexusLMS is untouched; a later
 * rebuild would send them again only if NexusLMS still holds them
 * (decision 31). The audit entry keeps the DMZ ID and the reason, nothing
 * personal.
 */
class Purge
{
    public function __construct(private Feed $feed) {}

    /** @return array<string, int> */
    public function person(string $dmzId, string $reason): array
    {
        $person = Person::where('dmz_id', $dmzId)->firstOrFail();

        return DB::transaction(function () use ($person, $reason) {
            $counts = [
                'events' => Event::where('dmz_id', $person->dmz_id)->delete(),
                'answers' => DB::table('answers')->where('person_id', $person->id)->count(),
                'enrollments' => DB::table('enrollments')->where('person_id', $person->id)->count(),
                'logins' => DB::table('school_students')->where('person_id', $person->id)->count(),
                'profile_values' => ProfileValue::where('dmz_id', $person->dmz_id)
                    ->orWhereIn(DB::raw('(school_id, lms_user_id)'), DB::table('school_students')->where('person_id', $person->id)->select('school_id', 'lms_user_id'))->delete(),
                'reports' => Report::where('dmz_id', $person->dmz_id)->delete(), // their steps go with them
                // Round 5: invitations naming them (by DMZ ID, or by one of their emails).
                'invitations' => Invitation::where('dmz_id', $person->dmz_id)
                    ->orWhereIn('email', DB::table('person_contacts')->where('person_id', $person->id)->where('kind', 'email')->select('value'))->delete(),
            ];
            $this->feed->purged($person->dmz_id); // consoles are told to drop the student
            // Round 6: the person's company links go; their seats stay (a group's), without them.
            $counts['company_links'] = CompanyLink::where('dmz_id', $person->dmz_id)->delete();
            Seat::where('dmz_id', $person->dmz_id)->update(['dmz_id' => null]);
            // 2026-12-13: practical results (satellites) and what instructor DMZs handed up (the Sun), with their files.
            $counts['practical_results'] = PracticalRecords::purge($person->id);
            // NexusLMS intent/37: their certificates' redacted copies (the rows go with the person).
            $counts['certificate_files'] = CertificateFiles::purge($person->id);
            $person->delete(); // cascades: contacts, logins, memberships, enrollments (+ history), answers, permissions
            AuditEntry::record('person_purged', "person {$person->dmz_id}", ['reason' => $reason] + $counts);

            return $counts;
        });
    }
}
