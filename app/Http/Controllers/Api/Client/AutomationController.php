<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\CommentDmLog;
use App\Models\DripEnrollment;
use App\Models\DripSequence;
use App\Models\KeywordTrigger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Client API: keyword triggers + drip sequences ("Automations").
 */
class AutomationController extends Controller
{
    use PaginatesIndex;

    // ---------- Keyword triggers ----------

    public function indexTriggers(Request $request)
    {
        $triggers = KeywordTrigger::where('workspace_id', $request->user()->workspace_id)
            ->with('dripSequence:id,name')
            ->orderByDesc('priority')
            ->orderBy('created_at')
            ->paginate($this->perPage($request, 50));

        return response()->json($triggers);
    }

    public function storeTrigger(Request $request)
    {
        $data = $request->validate([
            'keyword' => 'required|string|max:120',
            'match_type' => ['required', Rule::in(['contains', 'exact'])],
            'response_text' => 'nullable|string|max:2000',
            'drip_sequence_id' => 'nullable|uuid',
            'skip_ai' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
            'priority' => 'sometimes|integer|min:0|max:100',
        ]);

        $workspaceId = $request->user()->workspace_id;

        if (!empty($data['drip_sequence_id'])) {
            $seq = DripSequence::where('workspace_id', $workspaceId)
                ->where('id', $data['drip_sequence_id'])->firstOrFail();
        }

        if (empty($data['response_text']) && empty($data['drip_sequence_id'])) {
            return response()->json([
                'message' => 'A trigger needs either a reply message or a drip sequence.',
            ], 422);
        }

        $data['workspace_id'] = $workspaceId;

        $trigger = KeywordTrigger::create($data);

        return response()->json(['trigger' => $trigger], 201);
    }

    public function updateTrigger(Request $request, string $id)
    {
        $trigger = KeywordTrigger::where('workspace_id', $request->user()->workspace_id)
            ->where('id', $id)->firstOrFail();

        $data = $request->validate([
            'keyword' => 'sometimes|string|max:120',
            'match_type' => ['sometimes', Rule::in(['contains', 'exact'])],
            'response_text' => 'nullable|string|max:2000',
            'drip_sequence_id' => 'nullable|uuid',
            'skip_ai' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
            'priority' => 'sometimes|integer|min:0|max:100',
        ]);

        $trigger->update($data);

        return response()->json(['trigger' => $trigger->fresh()]);
    }

    public function destroyTrigger(Request $request, string $id)
    {
        $trigger = KeywordTrigger::where('workspace_id', $request->user()->workspace_id)
            ->where('id', $id)->firstOrFail();
        $trigger->delete();

        return response()->json(['deleted' => true]);
    }

    // ---------- Drip sequences ----------

    public function indexSequences(Request $request)
    {
        $sequences = DripSequence::where('workspace_id', $request->user()->workspace_id)
            ->with('steps')
            ->withCount(['enrollments' => fn ($q) => $q->where('status', 'active')])
            ->orderBy('created_at')
            ->paginate($this->perPage($request, 50));

        // Laravel 11: withCount on a non-relation needs the relation; define inline.
        return response()->json($sequences);
    }

    public function storeSequence(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'cancel_on_reply' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
            'steps' => 'required|array|min:1|max:20',
            'steps.*.delay_minutes' => 'required|integer|min:1|max:10080',
            'steps.*.message' => 'required|string|max:2000',
        ]);

        $sequence = DripSequence::create([
            'workspace_id' => $request->user()->workspace_id,
            'name' => $data['name'],
            'cancel_on_reply' => $data['cancel_on_reply'] ?? true,
            'is_active' => $data['is_active'] ?? true,
        ]);

        foreach (array_values($data['steps']) as $i => $step) {
            $sequence->steps()->create([
                'step_order' => $i,
                'delay_minutes' => $step['delay_minutes'],
                'message' => $step['message'],
            ]);
        }

        return response()->json(['sequence' => $sequence->load('steps')], 201);
    }

    public function updateSequence(Request $request, string $id)
    {
        $sequence = DripSequence::where('workspace_id', $request->user()->workspace_id)
            ->where('id', $id)->firstOrFail();

        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'cancel_on_reply' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
            'steps' => 'sometimes|array|min:1|max:20',
            'steps.*.delay_minutes' => 'required|integer|min:1|max:10080',
            'steps.*.message' => 'required|string|max:2000',
        ]);

        $sequence->update(collect($data)->except('steps')->toArray());

        if (isset($data['steps'])) {
            $sequence->steps()->delete();
            foreach (array_values($data['steps']) as $i => $step) {
                $sequence->steps()->create([
                    'step_order' => $i,
                    'delay_minutes' => $step['delay_minutes'],
                    'message' => $step['message'],
                ]);
            }
        }

        return response()->json(['sequence' => $sequence->load('steps')]);
    }

    public function destroySequence(Request $request, string $id)
    {
        $sequence = DripSequence::where('workspace_id', $request->user()->workspace_id)
            ->where('id', $id)->firstOrFail();

        DripEnrollment::where('drip_sequence_id', $sequence->id)
            ->where('status', 'active')->update(['status' => 'cancelled']);

        $sequence->steps()->delete();
        $sequence->delete();

        return response()->json(['deleted' => true]);
    }

    // ---------- Comment-to-DM activity log ----------

    /**
     * Read-only activity log for the comment-to-DM automation.
     * Query params: status=sent|skipped, reason=<skip_reason>.
     */
    public function indexCommentDms(Request $request)
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['sent', 'skipped'])],
            'reason' => 'sometimes|string|max:64',
        ]);

        $logs = CommentDmLog::where('workspace_id', $request->user()->workspace_id)
            ->when(($data['status'] ?? null) === 'sent', fn ($q) => $q->where('message_sent', true))
            ->when(($data['status'] ?? null) === 'skipped', fn ($q) => $q->where('message_sent', false))
            ->when(!empty($data['reason']), fn ($q) => $q->where('skip_reason', $data['reason']))
            ->orderByDesc('created_at')
            ->paginate($this->perPage($request), ['id', 'commenter_name', 'post_id', 'matched_keyword', 'message_sent', 'skip_reason', 'created_at']);

        return response()->json([
            'data' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'total' => $logs->total(),
            ],
        ]);
    }
}
