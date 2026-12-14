<?php

namespace App\Http\Controllers\Console;

use App\Models\Hub;
use App\Services\ConsoleAccess;
use App\Services\Hubs;
use App\Services\Seats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Range hubs for consoles (intent/32 round 10, decisions 126-140). A
 * company's approved hubs (its MSA) are kept in its satellite by its
 * LEXaiNOVA console. Any console request reads the lists this satellite
 * holds (its codes and RETAIL); adding, changing and removing a hub need a
 * console the DMZ administrator allowed (dmz:console:hubs), a named user
 * whose access rule allows hubs, and a code this satellite is designated to.
 * RETAIL, the default list, is kept at the Sun only.
 */
class HubController extends ConsoleController
{
    private function writer(Request $request): ConsoleAccess|JsonResponse
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        if (! $access->console->hubs) {
            return $this->error('hubs_not_allowed', 403, ['message' => 'The DMZ administrator has not allowed this console to keep range hubs.']);
        }
        if (! $access->rule) {
            return $this->error('as_required', 403, ['message' => 'Name the console user (as) whose access rule allows hubs.']);
        }
        if (! $access->rule->allows('console.hubs')) {
            return $this->error('hubs_not_allowed', 403, ['user' => $access->rule->user]);
        }

        return $access;
    }

    private function notDesignated(string $code): JsonResponse
    {
        return $this->error('code_not_designated', 403, [
            'company_code' => $code,
            'company_codes' => Hubs::designation(),
            'message' => $code === Hub::RETAIL
                ? 'The RETAIL list is kept at the Sun by the DMZ administrator.'
                : 'This satellite is not designated to that company code; ask the DMZ administrator.',
        ]);
    }

    /** GET /v1/console/hubs: the lists held here. ?company_code=, ?status=active|removed. */
    public function index(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $code = $request->query('company_code') !== null ? Hubs::code((string) $request->query('company_code')) : null;
        $rows = Hub::where('id', '>', (int) $after)
            ->when($request->query('company_code') !== null, fn ($q) => $q->where('company_code', $code ?? '-'))
            ->when(in_array($request->query('status'), ['active', 'removed'], true), fn ($q) => $q->where('status', $request->query('status')))
            ->orderBy('id')->limit($limit + 1)->get();

        return $this->list($rows, $limit, fn (Hub $h) => Hubs::data($h) + ['writable' => Hubs::writableHere($h->company_code)]);
    }

    /** GET /v1/console/hubs/{hub_id} */
    public function show(Request $request, string $hubId)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $hub = Hub::where('uid', $hubId)->first();

        return $hub ? $this->ok(['data' => Hubs::data($hub) + ['writable' => Hubs::writableHere($hub->company_code)]]) : $this->error('not_found', 404);
    }

    /** POST /v1/console/hubs: add a hub to a company's list. */
    public function store(Request $request, Hubs $hubs)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'company_code' => ['required', 'string', 'max:10'],
        ] + self::detailRules(true));
        if ($v->fails()) {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray()]);
        }
        $data = $v->validated();
        $code = Hubs::code($data['company_code']);
        if (! $code) {
            return $this->error('invalid', 422, ['errors' => ['company_code' => ['A company code is 3 letters.']]]);
        }
        if (! Hubs::writableHere($code)) {
            return $this->notDesignated($code);
        }
        if (Hubs::nameTaken($code, $data['name'], $data['town'])) {
            return $this->error('name_taken', 422, ['message' => 'This list already has a hub with that name in that town.']);
        }
        $hub = $hubs->create($code, $data, $access->rule->user, $access->console->name);

        return response()->json(['format_version' => self::FORMAT_VERSION, 'data' => Hubs::data($hub) + ['writable' => true]], 201);
    }

    /** PATCH /v1/console/hubs/{hub_id}: change a hub's details (its list never changes). */
    public function update(Request $request, string $hubId, Hubs $hubs)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $hub = Hub::where('uid', $hubId)->first();
        if (! $hub) {
            return $this->error('not_found', 404);
        }
        if (! Hubs::writableHere($hub->company_code)) {
            return $this->notDesignated($hub->company_code);
        }
        if ($hub->status !== 'active') {
            return $this->error('hub_removed', 409, ['message' => 'A removed hub cannot be changed; add it again instead.']);
        }
        $v = Validator::make($request->all(), ['format_version' => ['required', 'in:'.self::FORMAT_VERSION]] + self::detailRules(false));
        if ($v->fails()) {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray()]);
        }
        $data = $v->validated();
        unset($data['format_version']);
        if ((isset($data['name']) || array_key_exists('town', $data)) && Hubs::nameTaken($hub->company_code, $data['name'] ?? $hub->name, array_key_exists('town', $data) ? $data['town'] : $hub->town, $hub->id)) {
            return $this->error('name_taken', 422, ['message' => 'This list already has a hub with that name in that town.']);
        }
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        $hub = $hubs->update($hub, $data, $access->rule->user, $access->console->name);

        return $this->ok(['data' => Hubs::data($hub) + ['writable' => true]]);
    }

    /** POST /v1/console/hubs/{hub_id}/remove: the company drops the hub (decision 134). */
    public function remove(Request $request, string $hubId, Hubs $hubs)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $hub = Hub::where('uid', $hubId)->first();
        if (! $hub) {
            return $this->error('not_found', 404);
        }
        if (! Hubs::writableHere($hub->company_code)) {
            return $this->notDesignated($hub->company_code);
        }
        $v = Validator::make($request->all(), ['format_version' => ['required', 'in:'.self::FORMAT_VERSION], 'reason' => ['required', 'string', 'max:2000']]);
        if ($v->fails()) {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray()]);
        }
        if ($hub->status === 'removed') {
            return $this->ok(['data' => Hubs::data($hub) + ['writable' => true]]);
        }
        $hub = $hubs->remove($hub, $access->rule->user, trim($v->validated()['reason']), $access->console->name);

        return $this->ok(['data' => Hubs::data($hub) + ['writable' => true]]);
    }

    /** @return array<string, mixed> */
    private static function detailRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:2', 'max:120'],
            // The facility's town (user 2026-12-13): required on a new hub.
            'town' => [$req, 'string', 'min:2', 'max:120'],
            'kind' => [$creating ? 'nullable' : 'sometimes', 'in:'.implode(',', Hub::KINDS)],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'msa_reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /** Where this DMZ stands: the Sun keeps every list, a satellite its designated codes. */
    public static function where(): array
    {
        return ['sun' => Seats::isSun(), 'company_codes' => Seats::isSun() ? null : Hubs::designation()];
    }
}
