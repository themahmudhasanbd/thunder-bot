<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Coupon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Client API: coupon CRUD + redemption history (workspace-scoped).
 */
class CouponController extends Controller
{
    use PaginatesIndex;

    public function index(Request $request)
    {
        $coupons = Coupon::where('workspace_id', $request->user()->workspace_id)
            ->orderByDesc('created_at')
            ->paginate($this->perPage($request, 50));

        return response()->json($coupons);
    }

    public function store(Request $request)
    {
        $workspaceId = $request->user()->workspace_id;

        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate($this->rules($workspaceId));
        $this->assertSaneValue($data);

        $data['workspace_id'] = $workspaceId;

        $coupon = Coupon::create($data);

        return response()->json(['coupon' => $coupon], 201);
    }

    public function update(Request $request, string $id)
    {
        $workspaceId = $request->user()->workspace_id;

        $coupon = Coupon::where('workspace_id', $workspaceId)->findOrFail($id);

        if ($request->has('code')) {
            $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        }
        if ($request->has('value') && !$request->has('type')) {
            $request->merge(['type' => $coupon->type]);
        }
        $data = $request->validate($this->rules($workspaceId, $coupon->id, true));
        $this->assertSaneValue($data);

        $coupon->update($data);

        return response()->json(['coupon' => $coupon->fresh()]);
    }

    public function destroy(Request $request, string $id)
    {
        $coupon = Coupon::where('workspace_id', $request->user()->workspace_id)->findOrFail($id);
        $coupon->delete();

        return response()->json(['ok' => true]);
    }

    public function redemptions(Request $request, string $id)
    {
        $coupon = Coupon::where('workspace_id', $request->user()->workspace_id)->findOrFail($id);

        $rows = $coupon->redemptions()
            ->with('order:id,order_number')
            ->orderByDesc('created_at')
            ->paginate($this->perPage($request, 50));

        return response()->json($rows);
    }

    protected function assertSaneValue(array $data): void
    {
        if (($data['type'] ?? null) === 'percent' && (float) ($data['value'] ?? 0) > 100) {
            abort(response()->json(['message' => 'Percent value cannot exceed 100.'], 422));
        }
    }

    protected function rules(string $workspaceId, ?string $ignoreId = null, bool $forUpdate = false): array
    {
        $unique = Rule::unique('coupons')->where(fn ($q) => $q->where('workspace_id', $workspaceId));
        if ($ignoreId) {
            $unique->ignore($ignoreId);
        }
        $req = $forUpdate ? 'sometimes' : 'required';

        return [
            'code' => [$req, 'string', 'max:64', $unique],
            'type' => [$req, Rule::in(Coupon::TYPES)],
            'value' => [$req, 'numeric', 'min:0.01'],
            'min_order_amount' => ['sometimes', 'numeric', 'min:0'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'per_customer_limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
