<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\ProductSource;
use App\Models\UnansweredQuestion;
use App\Services\ThunderBot\CatalogValidator;
use Illuminate\Http\Request;

class UnansweredController extends Controller
{
    use PaginatesIndex;

    protected function scoped(Request $request)
    {
        return UnansweredQuestion::where('workspace_id', $request->user()->workspace->id);
    }

    public function index(Request $request)
    {
        $items = $this->scoped($request)
            ->latest('created_at')
            ->paginate($this->perPage($request, 20));

        return response()->json([
            'data' => $items->getCollection()->map(fn ($q) => [
                'id' => $q->id,
                'question' => $q->question,
                'conversation_id' => $q->conversation_id,
                'created_at' => $q->created_at?->toDateTimeString(),
                'resolved' => !is_null($q->resolved_at),
            ])->values(),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    public function resolve(Request $request, UnansweredQuestion $unanswered)
    {
        if ($unanswered->workspace_id !== $request->user()->workspace->id) {
            abort(403, 'Forbidden.');
        }

        $unanswered->update(['resolved_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /** Resolve several unanswered questions at once. */
    public function bulkResolve(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['string'],
        ]);

        $resolved = $this->scoped($request)
            ->whereIn('id', $data['ids'])
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now()]);

        return response()->json(['resolved' => $resolved]);
    }

    /**
     * Promote an unanswered question to a knowledge-base FAQ on the
     * workspace's product source (canonical {question, answer} shape).
     * The question is marked resolved. 422 when the workspace has no
     * product source.
     */
    public function promoteFaq(Request $request, UnansweredQuestion $unanswered)
    {
        if ($unanswered->workspace_id !== $request->user()->workspace->id) {
            abort(403, 'Forbidden.');
        }

        $data = $request->validate([
            'answer' => ['required', 'string', 'max:5000'],
        ]);

        $workspace = $request->user()->workspace;
        $source = ProductSource::where('workspace_id', $workspace->id)->first();

        if (!$source) {
            return response()->json([
                'message' => 'No product source configured for this workspace yet — add one before promoting FAQs.',
                'code' => 'no_product_source',
            ], 422);
        }

        $kb = $source->knowledge_base ?? [];
        $kb[] = ['question' => $unanswered->question, 'answer' => $data['answer']];
        $source->update(['knowledge_base' => CatalogValidator::normalizeKnowledgeBase($kb)]);

        $unanswered->update(['resolved_at' => now()]);

        return response()->json([
            'ok' => true,
            'faq' => ['question' => $unanswered->question, 'answer' => $data['answer']],
        ]);
    }
}
