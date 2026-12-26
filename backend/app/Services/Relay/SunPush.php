<?php

namespace App\Services\Relay;

use App\Models\Catalog;
use App\Models\CompanyLink;
use App\Models\Event;
use App\Models\FeedItem;
use App\Models\Hub;
use App\Models\InboundRequest;
use App\Models\Invitation;
use App\Models\Level;
use App\Models\Person;
use App\Models\PracticalEnrollment;
use App\Models\PracticalUp;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Report;
use App\Models\Satellite;
use App\Models\School;
use App\Models\SchoolStudent;
use App\Services\BacklogAlerts;
use App\Services\CompanyLinks;
use App\Services\Enroll\Catalogs;
use App\Services\Enroll\Invitations;
use App\Services\Enroll\Reports;
use App\Services\Enroll\SunInbox;
use App\Services\Feed;
use App\Services\Hubs;
use App\Support\Signature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * On a Sun DMZ: pushes what the schools sent on to each satellite
 * (intent/32 decisions 39-51, first slice). Two ordered streams, each with
 * its own position per satellite:
 *
 * - the feed (positions are committed in order, so nothing is skipped):
 *   a student's names and logins, each school event as the school sent it,
 *   and purges;
 * - question versions (banks), by id.
 *
 * Satellites get the Sun's DMZ student IDs and never match people
 * themselves. A batch the satellite refuses stops that satellite (the
 * position stays) and the reason is kept on it; the next run tries again.
 */
class SunPush
{
    public const PATH = '/v1/sun/batch';

    public const BATCH = 200;

    public function __construct(private SunInbox $inbox, private Reports $reports, private Catalogs $catalogs, private Invitations $invitations, private CompanyLinks $links, private Hubs $hubs) {}

    /** @return array{sent: int, error: ?string} */
    public function push(Satellite $satellite, int $maxBatches = 25): array
    {
        $lock = Cache::lock("dmz:sun-push:{$satellite->id}", 300);
        if (! $lock->get()) {
            return ['sent' => 0, 'error' => null];
        }
        try {
            if ($satellite->kind === 'instructor') {
                return $this->pushPractical($satellite, $maxBatches);
            }
            $sent = 0;
            $this->schoolCache = []; // names may have changed since the last run
            $this->companyCache = [];
            $this->codeCache = [];
            $schools = $satellite->schoolIds();
            for ($i = 0; $i < $maxBatches; $i++) {
                [$items, $last] = $this->feedItems($satellite, $schools);
                if ($last === null) {
                    break;
                }
                if ($items !== [] && ($error = $this->send($satellite, $items))) {
                    return $this->failed($satellite, $sent, $error);
                }
                $satellite->update(['feed_cursor' => $last]);
                $sent += count($items);
            }
            for ($i = 0; $i < $maxBatches; $i++) {
                [$items, $last] = $this->questionItems($satellite, $schools);
                if ($last === null) {
                    break;
                }
                if ($items !== [] && ($error = $this->send($satellite, $items))) {
                    return $this->failed($satellite, $sent, $error);
                }
                $satellite->update(['question_cursor' => $last]);
                $sent += count($items);
            }
            // Practical results for consoles (user, 2026-12-13): each with its files and timeline.
            for ($i = 0; $i < $maxBatches; $i++) {
                [$items, $last] = PracticalRecords::items($satellite, fn (?string $dmzId) => $this->companyAllows($satellite, $dmzId));
                if ($last === null) {
                    break;
                }
                if ($items !== [] && ($error = $this->send($satellite, $items))) {
                    return $this->failed($satellite, $sent, $error);
                }
                $satellite->update(['practical_result_cursor' => $last]);
                $sent += count($items);
            }
            // Certificates' redacted copies (NexusLMS intent/37 R7), after their notices in the feed above.
            for ($i = 0; $i < $maxBatches; $i++) {
                [$items, $last] = CertificateFiles::items($satellite, fn (?string $dmzId) => $this->companyAllows($satellite, $dmzId));
                if ($last === null) {
                    break;
                }
                if ($items !== [] && ($error = $this->send($satellite, $items))) {
                    return $this->failed($satellite, $sent, $error);
                }
                $satellite->update(['certificate_file_cursor' => $last]);
                $sent += count($items);
            }
            // Round 3: catalogs, enrollment updates and reports, then a last
            // batch that is always sent so the satellite can hand up what
            // waits for the Sun (decision 52: it never calls the Sun).
            for ($i = 0; $i < $maxBatches; $i++) {
                [$items, $cursor, $catalogHashes, $more] = $this->controlItems($satellite, $schools);
                if ($error = $this->send($satellite, $items)) {
                    return $this->failed($satellite, $sent, $error);
                }
                $satellite->update(['change_cursor' => $cursor, 'catalog_hashes' => $catalogHashes]);
                $sent += count($items);
                if (! $more) {
                    break;
                }
            }
            $satellite->update(['last_push_at' => now(), 'last_ok_at' => now(), 'last_error' => null]);

            return ['sent' => $sent, 'error' => null];
        } finally {
            $lock->release();
        }
    }

    /** How many feed rows and question versions (instructor DMZ: practical enrollments) are still to go. @return array{feed: int, questions: int, practical?: int} */
    public function backlog(Satellite $satellite): array
    {
        if ($satellite->kind === 'instructor') {
            return ['feed' => 0, 'questions' => 0, 'practical' => PracticalEnrollment::where('seq', '>', $satellite->practical_cursor)
                ->when($satellite->school_uids !== null, fn ($q) => $q->whereIn('school_uid', $satellite->school_uids))->count()];
        }

        return [
            'feed' => FeedItem::where('id', '>', $satellite->feed_cursor)->count(),
            'questions' => QuestionVersion::where('id', '>', $satellite->question_cursor)->count(),
        ];
    }

    /** @param list<int>|null $schools @return array{0: list<array>, 1: ?int} the items, and the last feed position read (null: none) */
    private function feedItems(Satellite $satellite, ?array $schools): array
    {
        $rows = FeedItem::where('id', '>', $satellite->feed_cursor)->orderBy('id')->limit(self::BATCH)->get();
        if ($rows->isEmpty()) {
            return [[], null];
        }
        $items = [];
        foreach ($rows as $row) {
            // A group's own rows (no student) follow the group's company (round 5).
            $allowed = match (true) {
                $row->type === 'student.purged' => true,
                $row->dmz_id === null => $satellite->company_ids === null || in_array($row->company_id, $satellite->company_ids, true),
                default => $this->companyAllows($satellite, $row->dmz_id),
            };
            if (! $allowed || ($row->dmz_id === null && $row->school_id && $schools !== null && ! in_array($row->school_id, $schools, true))) {
                continue;
            }
            $item = match (true) {
                $row->type === 'student.purged' => ['kind' => 'purge', 'dmz_id' => $row->dmz_id],
                $row->type === 'group.linked' => ['kind' => 'group_link', 'school' => $this->school($row->school_id)] + $row->data,
                $row->type === 'student.updated' => $this->student($row->dmz_id, $schools),
                default => $this->event($row, $schools),
            };
            if ($item) {
                $items[] = ['position' => $row->id] + $item;
            }
        }

        return [$items, $rows->last()->id];
    }

    /** A student as the Sun holds them now, with their logins at the satellite's schools. */
    private function student(?string $dmzId, ?array $schools): ?array
    {
        $person = $dmzId ? Person::where('dmz_id', $dmzId)->first() : null;
        if (! $person) {
            return null; // purged since; the purge row follows
        }
        $logins = SchoolStudent::where('person_id', $person->id)
            ->when($schools !== null, fn ($q) => $q->whereIn('school_id', $schools))->orderBy('id')->get();
        if ($logins->isEmpty()) {
            return null;
        }

        return ['kind' => 'student', 'dmz_id' => $person->dmz_id] + Feed::studentData($person) + [
            'logins' => $logins->map(fn (SchoolStudent $l) => [
                'school' => $this->school($l->school_id),
                'lms_user_id' => (int) $l->lms_user_id,
                'match' => $l->match,
                'possible_duplicate_at' => $l->possible_duplicate_at?->toIso8601ZuluString(),
                // Round 11: switched off or on at that school, as NexusLMS last reported.
                'active' => (bool) $l->active,
                'status_at' => $l->status_at?->toIso8601ZuluString(),
                // The profile check from NexusLMS (2026-12-26): flags only.
                'profile_qc_status' => $l->profile_qc_status,
                'profile_qc_flags' => $l->profile_qc_flags,
                'profile_qc_warnings' => $l->profile_qc_warnings,
                'profile_qc_at' => $l->profile_qc_at?->toIso8601ZuluString(),
            ])->all(),
        ];
    }

    /** A school event, exactly as the school sent it. */
    private function event(FeedItem $row, ?array $schools): ?array
    {
        if (! $row->event_id || ($schools !== null && ! in_array($row->school_id, $schools, true))) {
            return null;
        }
        $event = Event::find($row->event_id);
        if (! $event) {
            return null;
        }

        return [
            'kind' => 'event',
            'school' => $this->school($event->school_id),
            'id' => $event->source_event_id,
            'type' => $event->type,
            'format_version' => $event->format_version,
            'occurred_at' => Carbon::parse($event->occurred_at)->toIso8601ZuluString(),
            'payload' => $event->payload,
        ];
    }

    /** @param list<int>|null $schools @return array{0: list<array>, 1: ?int} */
    private function questionItems(Satellite $satellite, ?array $schools): array
    {
        $rows = QuestionVersion::where('id', '>', $satellite->question_cursor)->orderBy('id')->limit(self::BATCH)->get();
        if ($rows->isEmpty()) {
            return [[], null];
        }
        $questions = Question::whereIn('id', $rows->pluck('question_id')->unique())->get()->keyBy('id');
        $items = [];
        foreach ($rows as $v) {
            $q = $questions[$v->question_id] ?? null;
            if (! $q || ($schools !== null && ! in_array($q->school_id, $schools, true))) {
                continue;
            }
            $items[] = [
                'position' => $v->id,
                'kind' => 'question',
                'school' => $this->school($q->school_id),
                'serial' => $q->serial,
                'version' => (int) $v->version,
                'objective_code' => $q->objective_code,
                'concentration_code' => $q->concentration_code,
                'content' => $v->content,
            ];
        }

        return [$items, $rows->last()->id];
    }

    /**
     * Catalogs that changed for this satellite, then enrollment updates and
     * reports past its change position, in order.
     *
     * @return array{0: list<array>, 1: int, 2: array, 3: bool} items, new change position, catalog hashes, more to come
     */
    private function controlItems(Satellite $satellite, ?array $schools): array
    {
        $items = [];
        $hashes = (array) ($satellite->catalog_hashes ?? []);
        $catalogs = Catalog::when($schools !== null, fn ($q) => $q->whereIn('school_id', $schools))->get();
        foreach ($catalogs as $c) {
            if (($hashes[$c->school_id] ?? null) !== $c->hash) {
                $items[] = ['kind' => 'catalog', 'school' => $this->school($c->school_id), 'data' => $this->catalogs->forPush($c)];
                $hashes[$c->school_id] = $c->hash;
            }
        }

        $cursor = (int) $satellite->change_cursor;
        $inbound = InboundRequest::where('satellite_id', $satellite->id)->where('seq', '>', $cursor)->orderBy('seq')->limit(self::BATCH)->get();
        // Sent again for two minutes after any change: a change whose
        // position was taken before an earlier one committed is never lost
        // (applying an update or report twice changes nothing).
        $recent = InboundRequest::where('satellite_id', $satellite->id)->where('seq', '<=', $cursor)->where('updated_at', '>', now()->subMinutes(2))->limit(self::BATCH)->get();
        $reports = Report::with(['school', 'events'])->where('seq', '>', $cursor)
            ->when($schools !== null, fn ($q) => $q->whereIn('school_id', $schools))
            ->when($satellite->company_ids !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('company_id')->orWhereIn('company_id', $satellite->company_ids)))
            ->orderBy('seq')->limit(self::BATCH)->get();
        // Round 5: invitations for this satellite's schools and companies.
        $uids = $schools === null ? null : School::whereIn('id', $schools)->pluck('uid')->all();
        $invitations = Invitation::where('seq', '>', $cursor)->orderBy('seq')->limit(self::BATCH)->get();
        // Round 6: company links for this satellite's schools and companies.
        $links = CompanyLink::with('school')->where('seq', '>', $cursor)->orderBy('seq')->limit(self::BATCH)->get();
        // Round 10: range hubs for the codes this satellite is designated to, and RETAIL.
        $hubs = Hub::where('seq', '>', $cursor)->orderBy('seq')->limit(self::BATCH)->get();
        // Only as far as every list is complete, so nothing is skipped.
        $cut = min(
            $inbound->count() === self::BATCH ? $inbound->last()->seq : PHP_INT_MAX,
            $reports->count() === self::BATCH ? $reports->last()->seq : PHP_INT_MAX,
            $invitations->count() === self::BATCH ? $invitations->last()->seq : PHP_INT_MAX,
            $links->count() === self::BATCH ? $links->last()->seq : PHP_INT_MAX,
            $hubs->count() === self::BATCH ? $hubs->last()->seq : PHP_INT_MAX,
        );
        $hubsLast = $hubs->last()?->seq;
        $hubs = $hubs->concat(Hub::where('seq', '<=', $cursor)->where('updated_at', '>', now()->subMinutes(2))->limit(self::BATCH)->get())
            ->filter(fn (Hub $h) => $satellite->company_codes === null || $h->company_code === Hub::RETAIL || in_array($h->company_code, $satellite->company_codes, true));
        $linksLast = $links->last()?->seq;
        $links = $links->concat(CompanyLink::with('school')->where('seq', '<=', $cursor)->where('updated_at', '>', now()->subMinutes(2))->limit(self::BATCH)->get())
            ->filter(fn (CompanyLink $l) => ($schools === null || $l->school_id === null || in_array($l->school_id, $schools, true))
                && ($satellite->company_ids === null || in_array($l->company_id, $satellite->company_ids, true)));
        $invitationsLast = $invitations->last()?->seq;
        // Sent again for two minutes after a change, as with enrollment updates (applying twice changes nothing).
        $invitations = $invitations->concat(Invitation::where('seq', '<=', $cursor)->where('updated_at', '>', now()->subMinutes(2))->limit(self::BATCH)->get())->filter(fn (Invitation $i) => ($uids === null || array_intersect($i->school_uids, $uids) !== [])
            && ($satellite->company_ids === null || in_array($i->company_id, $satellite->company_ids, true)));
        // Levels (user, 2026-12-10): the Sun's seven tiers, every change (a handful of rows).
        $levels = Level::where('seq', '>', $cursor)->where('seq', '<=', $cut === PHP_INT_MAX ? PHP_INT_MAX : $cut)->orderBy('seq')->get();
        $changes = $inbound->map(fn ($r) => [$r->seq, SunInbox::update($r)])
            ->concat($levels->map(fn (Level $l) => [$l->seq, ['kind' => 'level', 'data' => Level::state($l)]]))
            ->concat($reports->map(fn ($r) => [$r->seq, ['kind' => 'report'] + Reports::data($r)]))
            ->concat($invitations->map(fn ($i) => [$i->seq, ['kind' => 'invitation', 'data' => Invitations::state($i)]]))
            ->concat($links->map(fn ($l) => [$l->seq, ['kind' => 'company_link', 'data' => CompanyLinks::state($l)]]))
            ->concat($hubs->map(fn (Hub $h) => [$h->seq, ['kind' => 'hub', 'data' => Hubs::state($h)]]))
            ->filter(fn ($c) => $c[0] <= $cut)->sortBy(fn ($c) => $c[0])->values();
        foreach ($recent as $r) {
            $items[] = SunInbox::update($r);
        }
        foreach ($changes as [$seq, $item]) {
            $items[] = $item;
            $cursor = max($cursor, (int) $seq);
        }
        $more = $cut !== PHP_INT_MAX;
        if (! $more) {
            // Nothing past these in either list: the position moves to the end of the sequence read.
            $cursor = max($cursor, (int) (InboundRequest::where('satellite_id', $satellite->id)->max('seq') ?? 0));
            $cursor = max($cursor, (int) ($reports->last()?->seq ?? 0));
            $cursor = max($cursor, (int) ($invitationsLast ?? 0));
            $cursor = max($cursor, (int) ($linksLast ?? 0));
            $cursor = max($cursor, (int) ($hubsLast ?? 0));
        }

        return [$items, $cursor, $hashes, $more];
    }

    /**
     * Company filtering on the push (round 3 stage 9): a satellite limited
     * to companies only gets students in those companies' groups or with an
     * enrollment for one of them. Without a limit, everyone.
     */
    private function companyAllows(Satellite $satellite, ?string $dmzId): bool
    {
        $allowed = $satellite->company_ids;
        $codes = $satellite->company_codes;
        if ($allowed === null && $codes === null) {
            return true;
        }
        if ($dmzId === null) {
            return false;
        }
        if ($codes !== null) {
            /*
             * Round 10 (decisions 127-128): a satellite designated to codes
             * gets students with an enrollment under one of its codes, and
             * every student with an enrollment under no code (RETAIL, seen
             * there only when they agree).
             */
            $byCode = $this->codeCache[$dmzId] ??= DB::table('people')->where('dmz_id', $dmzId)
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('enrollments')->whereColumn('enrollments.person_id', 'people.id')
                    ->where(fn ($w) => $w->whereIn('enrollments.company_code', $codes)->orWhereNull('enrollments.company_code')))
                ->exists();
            if ($byCode || $allowed === null) {
                return $byCode;
            }
        }

        return $this->companyCache[$dmzId] ??= DB::table('people')->where('dmz_id', $dmzId)
            ->where(fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('group_memberships')->join('groups', 'groups.id', '=', 'group_memberships.group_id')
                ->whereColumn('group_memberships.person_id', 'people.id')->whereNull('group_memberships.left_at')->whereIn('groups.company_id', $allowed))
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('enrollments')->whereColumn('enrollments.person_id', 'people.id')->whereIn('enrollments.company_id', $allowed))
                // Round 6: a student LEXaiNOVA linked to one of the companies.
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('company_links')->whereColumn('company_links.dmz_id', 'people.dmz_id')
                    ->where('company_links.kind', 'student')->where('company_links.status', 'active')->whereIn('company_links.company_id', $allowed)))
            ->exists();
    }

    /** @var array<string, bool> */
    private array $companyCache = [];

    /** @var array<string, bool> */
    private array $codeCache = [];

    /** The cycles a satellite passes on to platforms (decision 78). */
    private function meta(Satellite $satellite): array
    {
        $schools = $satellite->schoolIds();

        return [
            'push_seconds' => (int) $satellite->push_seconds,
            // Round 10: the codes the satellite is designated to (its consoles keep those hub lists).
            'company_codes' => $satellite->company_codes,
            'schools' => School::when($schools !== null, fn ($q) => $q->whereIn('id', $schools))->get()
                ->mapWithKeys(fn (School $s) => [$s->uid => (int) ($s->cycle_seconds ?: 60)])->all(),
        ];
    }

    /** @var array<int, array{uid: string, name: string}> */
    private array $schoolCache = [];

    private function school(int $id): array
    {
        return $this->schoolCache[$id] ??= (fn (School $s) => ['uid' => $s->uid, 'name' => $s->name])(School::findOrFail($id));
    }

    /** @return string|null the error, or null when the satellite took the batch */
    private function send(Satellite $satellite, array $items): ?string
    {
        $body = json_encode(['format_version' => '1', 'meta' => $this->meta($satellite), 'items' => $items], JSON_UNESCAPED_SLASHES);
        try {
            $response = Http::withHeaders(Signature::headers($satellite->key_id, $satellite->secretValue(), 'POST', self::PATH, $body) + ['Accept' => 'application/json'])
                ->withBody($body, 'application/json')->timeout(60)
                ->post(rtrim($satellite->url, '/').self::PATH);
        } catch (\Throwable $e) {
            return 'Could not reach the satellite: '.$e->getMessage();
        }

        if (! $response->successful()) {
            return "The satellite answered {$response->status()}: ".mb_substr($response->body(), 0, 500);
        }
        // What the satellite hands up (round 3 stages 3, 7).
        // Invitations first, so an order made from one finds it (round 5).
        $this->invitations->fromSatellite($satellite, (array) $response->json('invitations', []));
        $this->links->fromSatellite($satellite, (array) $response->json('company_links', []));
        $this->hubs->fromSatellite($satellite, (array) $response->json('hubs', []));
        $this->inbox->collect($satellite, (array) $response->json('enrollments', []));
        $this->reports->applyFromSatellite((array) $response->json('report_events', []));
        app(BacklogAlerts::class)->fromSatellite($satellite, (array) $response->json('alerts', []));

        return null;
    }

    /**
     * To an instructor DMZ (intent/36 stages 2, 6): practical enrollments
     * only, in the Sun's change order (nothing from the satellite streams
     * goes there, and practical enrollments go nowhere else, decision 125),
     * with acknowledgements and NexusLMS's answers. The answer hands up
     * results and class notices; their files are then fetched by request.
     * Every cycle sends at least once, so what waits there comes up.
     *
     * @return array{sent: int, error: ?string}
     */
    private function pushPractical(Satellite $satellite, int $maxBatches): array
    {
        $relay = app(PracticalRelay::class);
        $sent = 0;
        $schools = $satellite->school_uids;
        for ($i = 0; $i < $maxBatches; $i++) {
            $rows = PracticalEnrollment::where('seq', '>', $satellite->practical_cursor)->orderBy('seq')->limit(self::BATCH)->get();
            $acks = $relay->acksFor($satellite);
            $answers = $relay->answersFor($satellite);
            // Round 10 (decision 133): every hub, as it changes; dispatch works within the student's code.
            $hubs = Hub::where('seq', '>', $satellite->hub_cursor)->orderBy('seq')->limit(self::BATCH)->get();
            if ($i > 0 && $rows->isEmpty() && $acks === [] && $answers === [] && $hubs->isEmpty()) {
                break;
            }
            $items = $rows->filter(fn ($r) => $schools === null || in_array($r->school_uid, $schools, true))->map->toPush()->values()->all();
            [$error, $up] = $this->sendPractical($satellite, $items, $acks, $answers, $hubs->map(fn (Hub $h) => Hubs::brief($h))->all());
            if ($error) {
                return $this->failed($satellite, $sent, $error);
            }
            PracticalUp::whereIn('id', array_column($acks, 'id'))->update(['acked_at' => now()]);
            PracticalUp::whereIn('id', array_column($answers, 'id'))->update(['answer_sent_at' => now()]);
            if ($hubs->isNotEmpty()) {
                $satellite->update(['hub_cursor' => $hubs->last()->seq]);
            }
            if ($rows->isNotEmpty()) {
                $satellite->update(['practical_cursor' => $rows->last()->seq]);
                $sent += count($items);
            }
            $relay->collect($satellite, $up);
        }
        $satellite->update(['last_push_at' => now(), 'last_ok_at' => now(), 'last_error' => null]);

        return ['sent' => $sent, 'error' => null];
    }

    /** @return array{0: ?string, 1: array} the error, or null and what was handed up */
    private function sendPractical(Satellite $satellite, array $items, array $acks, array $answers, array $hubs = []): array
    {
        $strip = fn (array $rows) => array_map(fn ($r) => array_diff_key($r, ['id' => 1]), $rows);
        $body = json_encode(['format_version' => '1', 'items' => $items, 'acks' => $strip($acks), 'answers' => $strip($answers), 'hubs' => $hubs], JSON_UNESCAPED_SLASHES);
        try {
            $response = Http::withHeaders(Signature::headers($satellite->key_id, $satellite->secretValue(), 'POST', self::PATH, $body) + ['Accept' => 'application/json'])
                ->withBody($body, 'application/json')->timeout(60)
                ->post(rtrim($satellite->url, '/').self::PATH);
        } catch (\Throwable $e) {
            return ['Could not reach the instructor DMZ: '.$e->getMessage(), []];
        }

        return $response->successful() ? [null, (array) $response->json('up', [])] : ["The instructor DMZ answered {$response->status()}: ".mb_substr($response->body(), 0, 500), []];
    }

    private function failed(Satellite $satellite, int $sent, string $error): array
    {
        $satellite->update(['last_push_at' => now(), 'last_error' => $error]);

        return ['sent' => $sent, 'error' => $error];
    }
}
