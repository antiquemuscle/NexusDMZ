<?php

namespace App\Http\Controllers\Intake;

use App\Models\Question;
use App\Models\QuestionVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PUT /v1/bank/questions: a school's questions by serial and version
 * (intent/32 decisions 8, 9, 18). A version already held is left as it
 * was (versions never change; a new version is a new number). The
 * question's current version is the highest received.
 */
class BankController
{
    public function upsert(Request $request)
    {
        $school = $request->attributes->get('dmz_school');
        $data = $request->validate([
            'format_version' => ['required', 'string'],
            'questions' => ['required', 'array', 'min:1', 'max:500'],
            'questions.*.serial' => ['required', 'string', 'max:64'],
            'questions.*.version' => ['required', 'integer', 'min:1'],
            'questions.*.objective_code' => ['nullable', 'string', 'max:64'],
            'questions.*.concentration_code' => ['nullable', 'string', 'max:64'],
            'questions.*.content' => ['required', 'array'],
            'questions.*.content.type' => ['required', 'string', 'max:20'],
            'questions.*.content.text' => ['required', 'string'],
        ]);

        $added = 0;
        DB::transaction(function () use ($school, $data, &$added) {
            foreach ($data['questions'] as $q) {
                $question = Question::firstOrCreate(
                    ['school_id' => $school->id, 'serial' => $q['serial']],
                    ['current_version' => $q['version']],
                );
                $version = QuestionVersion::firstOrCreate(
                    ['question_id' => $question->id, 'version' => $q['version']],
                    ['content' => $q['content']],
                );
                $added += $version->wasRecentlyCreated ? 1 : 0;
                $question->update([
                    'current_version' => max($question->current_version, $q['version']),
                    'objective_code' => $q['objective_code'] ?? $question->objective_code,
                    'concentration_code' => $q['concentration_code'] ?? $question->concentration_code,
                ]);
            }
        });

        return response()->json(['received' => count($data['questions']), 'new_versions' => $added]);
    }
}
