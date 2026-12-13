<?php

namespace App\Http\Controllers\Instructor;

use App\Models\FieldClaim;
use App\Models\FieldClass;
use App\Models\FieldOffer;
use App\Models\FieldResult;
use App\Models\Instructor;
use App\Services\Field\Claims;
use App\Services\Field\Dispatch;
use App\Services\Field\Lookup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The instructor's dashboard on the instructor DMZ (stage 5; KIOSK-001
 * v1.1 section 6.3, the courses module): classes offered at their
 * locations, their upcoming classes, claims waiting for results, results
 * waiting to be recorded, past classes, and a printable audit pack per
 * class. Each instructor sees only their own.
 */
class DashboardController
{
    private function me(): Instructor
    {
        return Auth::guard('instructor')->user();
    }

    public function home(Dispatch $dispatch)
    {
        $i = $this->me();
        $today = now(config('dmz.local_timezone'))->toDateString();
        $classes = FieldClass::where('instructor_id', $i->id)->whereNull('released_at')->withCount(['claims as students_count' => fn ($q) => $q->select(\DB::raw('count(distinct practical_enrollment_id)'))])
            ->orderBy('session_date')->get();

        return view('field.home', [
            'i' => $i,
            'offers' => $dispatch->offersFor($i)->map(fn ($o) => $dispatch->preview($o) + ['students_total' => $o->students->count()]),
            'upcoming' => $classes->filter(fn ($c) => $c->session_date->toDateString() >= $today)->values(),
            'past' => $classes->filter(fn ($c) => $c->session_date->toDateString() < $today)->sortByDesc('session_date')->take(25)->values(),
            'open' => FieldClaim::with('enrollment', 'fieldClass')->where('instructor_id', $i->id)->live()->orderBy('expires_at')->get(),
            'waiting' => FieldResult::with('claim.enrollment')->where('instructor_id', $i->id)->whereIn('status', ['received', 'filed', 'at_sun', 'awaiting_approval'])->latest('id')->get(),
            'locations' => $i->locations()->orderBy('name')->pluck('name'),
        ]);
    }

    public function claimOffer(Dispatch $dispatch, string $offerId)
    {
        [$status, $body] = $dispatch->claim($this->me(), $offerId, null, 'instructor pages');
        if ($status !== 201) {
            return back()->withErrors(['offer' => $body['error'] === 'offer_taken' ? 'Another instructor claimed that class first.' : 'That class is no longer offered to you.']);
        }

        return redirect("/instructor/classes/{$body['session_id']}")->with('status', 'The class is yours. Download it to your kiosk before the day.');
    }

    private function myClass(string $uid): FieldClass
    {
        return FieldClass::where('uid', $uid)->where('instructor_id', $this->me()->id)->firstOrFail();
    }

    /** One class: its roster and each lesson's state. */
    public function showClass(Lookup $lookup, string $uid)
    {
        $class = $this->myClass($uid);

        return view('field.class', ['class' => $class, 'offer' => FieldOffer::with('location')->where('field_class_id', $class->id)->first(), 'roster' => $this->roster($class, $lookup)]);
    }

    public function releaseClass(Request $request, Claims $claims, string $uid)
    {
        $class = $this->myClass($uid);
        abort_if($class->released_at !== null, 410);
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Tick the box to confirm you are giving this class up.']);
        $n = $claims->releaseClass($class, $this->me()->email);

        return redirect('/instructor')->with('status', "Class given up; {$n} ".($n === 1 ? 'lesson' : 'lessons').' released.');
    }

    public function releaseClaim(Claims $claims, string $uid)
    {
        $c = FieldClaim::with('enrollment')->where('uid', $uid)->where('instructor_id', $this->me()->id)->firstOrFail();

        return $claims->release($c, $this->me()->email)
            ? back()->with('status', 'Lesson released.')
            : back()->withErrors(['claim' => 'Results have arrived for that lesson, so it can’t be released.']);
    }

    /** A printable record of the class for audits (ISO 29993): no SSN, licence number, date of birth, ADA or contact details. */
    public function auditPack(Lookup $lookup, string $uid)
    {
        $class = $this->myClass($uid);

        return view('field.audit-pack', ['class' => $class, 'i' => $this->me(), 'offer' => FieldOffer::with('location')->where('field_class_id', $class->id)->first(),
            'roster' => $this->roster($class, $lookup)]);
    }

    /** Students in the class, each lesson claimed in it with its state and latest result. */
    private function roster(FieldClass $class, Lookup $lookup): array
    {
        $claims = $class->claims()->with(['enrollment', 'results.files'])->orderBy('id')->get();

        return $claims->groupBy('practical_enrollment_id')->map(function ($cs) {
            $p = $cs->first()->enrollment;

            return ['p' => $p, 'lessons' => $cs->map(function (FieldClaim $c) {
                $latest = $c->results->sortByDesc('id')->first();

                return ['claim' => $c, 'lesson' => $c->lesson() ?? ['title' => "Lesson {$c->lesson_id}", 'items' => []], 'result' => $latest,
                    'state' => $c->status === 'released' ? 'released' : ($latest ? ($latest->status === 'recorded' ? ($latest->outcome ?? 'recorded') : 'results sent') : ($c->isLive() ? 'to assess' : 'expired'))];
            })->values()];
        })->values()->all();
    }
}
