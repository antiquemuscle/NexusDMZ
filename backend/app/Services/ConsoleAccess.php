<?php

namespace App\Services;

use App\Models\AccessRule;
use App\Models\Console;
use App\Models\ConsoleScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * What one console request may see (intent/32 decisions 12, 16, 17, 19, 33).
 *
 * - The console's scopes (set by the DMZ administrator) are the outer
 *   limit. A scope is a school (or every school) and a company (or every
 *   company plus every independent student).
 * - A company also covers independent students who gave that company
 *   permission (decision 17), or whom LEXaiNOVA linked to it (decision
 *   106), and only while it stands.
 * - When the request names a console user ("as"), that user's access rule
 *   narrows it further: a list of companies, and whether they may see
 *   question content (decision 33).
 *
 * The methods add these limits to a query, given the SQL for the record's
 * school id, company id and person id.
 */
class ConsoleAccess
{
    /** @var Collection<int, ConsoleScope> */
    public Collection $scopes;

    public function __construct(public Console $console, public ?AccessRule $rule = null)
    {
        $this->scopes = $console->scopes()->get();
    }

    /**
     * Limit a query of a student's records (enrollments, answers, feed rows).
     * $shared is the enrollment's consent flag (NexusLMS intent/34 stage 5)
     * where the record has one.
     */
    public function records(Builder $q, string $school, string $company, string $person, ?string $shared = null, ?string $code = null): Builder
    {
        if ($this->scopes->isEmpty()) {
            return $q->whereRaw('false');
        }
        $q->where(function (Builder $any) use ($school, $company, $person, $shared, $code) {
            foreach ($this->scopes as $scope) {
                $any->orWhere(function (Builder $r) use ($scope, $school, $company, $person, $shared, $code) {
                    if ($scope->school_id) {
                        $r->where($school, $scope->school_id);
                    }
                    if ($scope->company_id) {
                        $this->companies($r, [$scope->company_id], $company, $person, $shared, $code);
                    }
                });
            }
        });
        if ($this->rule && $this->rule->companies !== null) {
            $q->where(fn (Builder $r) => $this->companies($r, $this->rule->companies, $company, $person, $shared, $code));
        }

        return $q;
    }

    /**
     * Limit a query of people to those with at least one visible enrollment
     * or group membership. A scope with no company (a whole school, or
     * every school) also shows the school's students who have neither yet.
     */
    public function people(Builder $q, string $personId = 'people.id'): Builder
    {
        $wholeSchools = ($this->rule && $this->rule->companies !== null) ? collect() : $this->scopes->whereNull('company_id');

        return $q->where(function (Builder $w) use ($personId, $wholeSchools) {
            if ($wholeSchools->isNotEmpty()) {
                $w->orWhereExists(fn (Builder $l) => $l->selectRaw('1')->from('school_students')->whereColumn('school_students.person_id', $personId)
                    ->when(! $wholeSchools->contains(fn ($s) => $s->school_id === null), fn ($l) => $l->whereIn('school_students.school_id', $wholeSchools->pluck('school_id')->all())));
            }
            $w->orWhereExists(fn (Builder $e) => $this->records(
                $e->selectRaw('1')->from('enrollments')->whereColumn('enrollments.person_id', $personId),
                'enrollments.school_id', 'enrollments.company_id', 'enrollments.person_id', 'enrollments.shared', 'enrollments.company_code',
            ))->orWhereExists(fn (Builder $m) => $this->records(
                $m->selectRaw('1')->from('group_memberships')->join('groups', 'groups.id', '=', 'group_memberships.group_id')
                    ->whereColumn('group_memberships.person_id', $personId),
                'group_memberships.school_id', 'groups.company_id', 'group_memberships.person_id',
            ));
        });
    }

    /** Schools whose question content this request may read (decision 19); null = every school. @return list<int>|null */
    public function questionSchools(): ?array
    {
        if ($this->rule && ! $this->rule->allows('console.questions')) {
            return [];
        }
        $scopes = $this->scopes->where('see_questions', true);
        if ($scopes->contains(fn ($s) => $s->school_id === null)) {
            return null;
        }

        return $scopes->pluck('school_id')->unique()->values()->all();
    }

    public function seesQuestions(): bool
    {
        return $this->questionSchools() !== [];
    }

    /**
     * Whether this request covers a school and company (null = an
     * independent student): some scope has the school (or every school)
     * and the company (or every company), and the user's rule, if any,
     * lists the company. Used for invitations (round 5).
     */
    public function allows(int $schoolId, ?string $companyId): bool
    {
        $scoped = $this->scopes->contains(fn ($s) => ($s->school_id === null || (int) $s->school_id === $schoolId)
            && ($s->company_id === null || $s->company_id === $companyId));
        if (! $scoped) {
            return false;
        }
        if ($this->rule && $this->rule->companies !== null) {
            return $companyId !== null && in_array($companyId, $this->rule->companies, true);
        }

        return true;
    }

    /** Companies this request may know about; null = all of them. @return list<string>|null */
    public function companyIds(): ?array
    {
        $fromScopes = $this->scopes->contains(fn ($s) => $s->company_id === null)
            ? null
            : $this->scopes->pluck('company_id')->unique()->values()->all();
        if (! $this->rule || $this->rule->companies === null) {
            return $fromScopes;
        }

        return $fromScopes === null ? array_values($this->rule->companies) : array_values(array_intersect($fromScopes, $this->rule->companies));
    }

    /**
     * Records of these companies, or independent records (no company) of a
     * student who gave one of them permission and hasn't withdrawn it.
     *
     * @param  list<string>  $companies
     */
    private function companies(Builder $r, array $companies, string $company, string $person, ?string $shared = null, ?string $code = null): void
    {
        // Round 8 (intent/32 decision 119): the codes mapped to these companies at the Sun.
        $codes = fn (Builder $s) => $s->select('code')->from('company_codes')->whereIn('company_id', $companies);
        $r->where(function (Builder $c) use ($companies, $company, $person, $shared, $code, $codes) {
            $c->whereIn($company, $companies)
                // An enrollment whose EAN carries a code mapped to the company is the company's own.
                ->when($code !== null, fn (Builder $c) => $c->orWhereIn($code, $codes))
                // NexusLMS intent/34 stage 5: a course the student shared shows to their employers,
                // the companies of their EAN enrollments and of their groups.
                ->when($shared !== null, fn (Builder $c) => $c->orWhere(fn (Builder $s) => $s->whereRaw("{$shared} is true")
                    ->where(fn (Builder $employer) => $employer
                        ->whereExists(fn (Builder $e) => $e->selectRaw('1')->from('enrollments as employed')
                            ->whereRaw("employed.person_id = {$person}")
                            ->where(fn (Builder $w) => $w->whereIn('employed.company_id', $companies)->orWhereIn('employed.company_code', $codes)))
                        ->orWhereExists(fn (Builder $g) => $g->selectRaw('1')->from('group_memberships as gm')->join('groups as eg', 'eg.id', '=', 'gm.group_id')
                            ->whereRaw("gm.person_id = {$person}")->whereNull('gm.left_at')->whereIn('eg.company_id', $companies)))))
                // Earlier rules, for courses whose school does not ask for consent (flag null).
                ->orWhere(fn (Builder $i) => $i->whereNull($company)->when($shared !== null, fn (Builder $i) => $i->whereRaw("{$shared} is null"))->where(fn (Builder $why) => $why
                    ->whereExists(fn (Builder $p) => $p->selectRaw('1')->from('permissions')
                        ->whereRaw("permissions.person_id = {$person}")
                        ->whereIn('permissions.company_id', $companies)
                        ->whereNull('permissions.withdrawn_at'))
                    // Round 6 (decision 106): a student LEXaiNOVA linked to the company.
                    ->orWhereExists(fn (Builder $l) => $l->selectRaw('1')->from('company_links')->join('people as linked', 'linked.dmz_id', '=', 'company_links.dmz_id')
                        ->whereRaw("linked.id = {$person}")->where('company_links.kind', 'student')->where('company_links.status', 'active')
                        ->whereIn('company_links.company_id', $companies))));
        });
    }
}
