<?php

namespace App\Services\Relay;

use App\Models\Event;
use App\Models\FeedItem;
use App\Models\Person;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Satellite;
use App\Models\School;
use App\Models\SchoolStudent;
use App\Services\Feed;
use App\Support\Signature;
use Illuminate\Support\Facades\Cache;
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

    /** @return array{sent: int, error: ?string} */
    public function push(Satellite $satellite, int $maxBatches = 25): array
    {
        $lock = Cache::lock("dmz:sun-push:{$satellite->id}", 300);
        if (! $lock->get()) {
            return ['sent' => 0, 'error' => null];
        }
        try {
            $sent = 0;
            $this->schoolCache = []; // names may have changed since the last run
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
            $satellite->update(['last_push_at' => now(), 'last_ok_at' => now(), 'last_error' => null]);

            return ['sent' => $sent, 'error' => null];
        } finally {
            $lock->release();
        }
    }

    /** How many feed rows and question versions are still to go. @return array{feed: int, questions: int} */
    public function backlog(Satellite $satellite): array
    {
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
            $item = match (true) {
                $row->type === 'student.purged' => ['kind' => 'purge', 'dmz_id' => $row->dmz_id],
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
            'occurred_at' => \Illuminate\Support\Carbon::parse($event->occurred_at)->toIso8601ZuluString(),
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

    /** @var array<int, array{uid: string, name: string}> */
    private array $schoolCache = [];

    private function school(int $id): array
    {
        return $this->schoolCache[$id] ??= (fn (School $s) => ['uid' => $s->uid, 'name' => $s->name])(School::findOrFail($id));
    }

    /** @return string|null the error, or null when the satellite took the batch */
    private function send(Satellite $satellite, array $items): ?string
    {
        $body = json_encode(['format_version' => '1', 'items' => $items], JSON_UNESCAPED_SLASHES);
        try {
            $response = Http::withHeaders(Signature::headers($satellite->key_id, $satellite->secretValue(), 'POST', self::PATH, $body) + ['Accept' => 'application/json'])
                ->withBody($body, 'application/json')->timeout(60)
                ->post(rtrim($satellite->url, '/').self::PATH);
        } catch (\Throwable $e) {
            return 'Could not reach the satellite: '.$e->getMessage();
        }

        return $response->successful() ? null : "The satellite answered {$response->status()}: ".mb_substr($response->body(), 0, 500);
    }

    private function failed(Satellite $satellite, int $sent, string $error): array
    {
        $satellite->update(['last_push_at' => now(), 'last_error' => $error]);

        return ['sent' => $sent, 'error' => $error];
    }
}
