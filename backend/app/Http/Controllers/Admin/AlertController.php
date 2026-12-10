<?php

namespace App\Http\Controllers\Admin;

use App\Models\Alert;
use App\Services\BacklogAlerts;
use Illuminate\Http\Request;

/** The Alerts mailbox: backlog events, their messages, and the admins' answers. */
class AlertController
{
    public function index(Request $request)
    {
        $archived = $request->query('show') === 'archived';
        $alerts = Alert::where('status', $archived ? 'archived' : 'open')->orderByDesc('id')->paginate(50)->withQueryString();

        return view('admin.alerts', compact('alerts', 'archived'));
    }

    public function show(string $uid)
    {
        $alert = Alert::where('uid', $uid)->with('messages')->firstOrFail();

        return view('admin.alert', compact('alert'));
    }

    public function answer(Request $request, string $uid, BacklogAlerts $alerts)
    {
        $alert = Alert::where('uid', $uid)->firstOrFail();
        $data = $request->validate(['answer' => ['required', 'string', 'min:3', 'max:5000']], ['answer.required' => 'Write what is being done about it.']);
        $alerts->answer($alert, $request->user(), trim($data['answer']));

        return redirect()->route('admin.alerts.show', $uid)->with('status', 'Answer saved. Reminders stop until the next level.');
    }
}
