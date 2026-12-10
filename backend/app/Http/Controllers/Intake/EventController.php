<?php

namespace App\Http\Controllers\Intake;

use App\Jobs\ProjectEvents;
use App\Models\Event;
use App\Services\EventTypes;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * POST /v1/events: a batch of up to 500 events from a school. Each is
 * checked against its type and stored once (school + source event id):
 * sending the same event again is accepted and changes nothing. The
 * answer lists each event as accepted (new), duplicate, or rejected with
 * the reason. Accepted events are turned into tables by ProjectEvents.
 */
class EventController
{
    public function store(Request $request)
    {
        $school = $request->attributes->get('dmz_school');
        $data = $request->validate([
            'format_version' => ['required', 'string'],
            'events' => ['required', 'array', 'min:1', 'max:500'],
            'events.*.id' => ['required', 'string', 'max:64'],
            'events.*.type' => ['required', 'string', 'max:60'],
            'events.*.occurred_at' => ['required', 'date'],
            'events.*.payload' => ['required', 'array'],
        ]);
        if (! in_array($data['format_version'], EventTypes::FORMAT_VERSIONS, true)) {
            return response()->json(['error' => 'format_unsupported', 'supported' => EventTypes::FORMAT_VERSIONS], 422);
        }

        $rules = EventTypes::rules();
        $results = [];
        $accepted = 0;
        foreach ($data['events'] as $e) {
            $result = ['id' => $e['id']];
            if (! isset($rules[$e['type']])) {
                $results[] = $result + ['status' => 'rejected', 'reason' => 'unknown_type'];

                continue;
            }
            $forbidden = array_values(array_intersect(self::keys($e['payload']), EventTypes::FORBIDDEN_KEYS));
            if ($forbidden !== []) {
                $results[] = $result + ['status' => 'rejected', 'reason' => 'forbidden_field', 'fields' => $forbidden];

                continue;
            }
            $check = Validator::make($e['payload'], $rules[$e['type']]);
            if ($check->fails()) {
                $results[] = $result + ['status' => 'rejected', 'reason' => 'invalid_payload', 'errors' => $check->errors()->toArray()];

                continue;
            }
            $inserted = DB::table('events')->insertOrIgnore([
                'school_id' => $school->id,
                'source_event_id' => $e['id'],
                'type' => $e['type'],
                'format_version' => $data['format_version'],
                'dmz_id' => $e['payload']['dmz_student_id'] ?? null,
                'occurred_at' => Carbon::parse($e['occurred_at'])->utc(),
                'payload' => json_encode($e['payload']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $accepted += $inserted;
            $results[] = $result + ['status' => $inserted ? 'accepted' : 'duplicate'];
        }

        $school->forceFill(['last_event_at' => now()])->saveQuietly();
        if ($accepted > 0) {
            ProjectEvents::dispatch($school->id);
        }

        return response()->json(['results' => $results]);
    }

    /** Every key at every level of a payload. @return list<string> */
    private static function keys(array $data): array
    {
        $keys = [];
        foreach ($data as $k => $v) {
            $keys[] = (string) $k;
            if (is_array($v)) {
                array_push($keys, ...self::keys($v));
            }
        }

        return $keys;
    }
}
