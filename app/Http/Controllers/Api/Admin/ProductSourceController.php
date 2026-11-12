<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\ProductSource;
use App\Models\Workspace;
use App\Services\ThunderBot\ProductSourceRegistry;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductSourceController extends Controller
{
    use PaginatesIndex;

    private function shape(ProductSource $source): array
    {
        return [
            'id' => $source->id,
            'workspace_id' => $source->workspace_id,
            'name' => $source->name,
            'type' => $source->type,
            'config' => $source->config ?? [],
            'bot_persona' => $source->bot_persona,
            'knowledge_base' => $source->knowledge_base ?? [],
            'created_at' => $source->created_at,
            'updated_at' => $source->updated_at,
        ];
    }

    private function rules(?ProductSource $source = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', Rule::in(ProductSourceRegistry::supportedTypes())],
            'config' => ['nullable', 'array'],
            'bot_persona' => ['nullable', 'string'],
            'knowledge_base' => ['nullable', 'array'],
        ];
    }

    public function index(Request $request, Workspace $workspace)
    {
        $sources = $workspace->productSources()->orderBy('created_at', 'desc')->paginate($this->perPage($request, 15));

        $sources->getCollection()->transform(fn ($s) => $this->shape($s));

        return response()->json($sources);
    }

    public function store(Request $request, Workspace $workspace)
    {
        $data = $request->validate($this->rules());

        $source = $workspace->productSources()->create($data);

        return response()->json(['product_source' => $this->shape($source)], 201);
    }

    public function show(Workspace $workspace, ProductSource $productSource)
    {
        $this->guardWorkspace($workspace, $productSource);

        return response()->json(['product_source' => $this->shape($productSource)]);
    }

    public function update(Request $request, Workspace $workspace, ProductSource $productSource)
    {
        $this->guardWorkspace($workspace, $productSource);

        $data = $request->validate($this->rules($productSource));

        $productSource->update($data);

        return response()->json(['product_source' => $this->shape($productSource->fresh())]);
    }

    public function destroy(Workspace $workspace, ProductSource $productSource)
    {
        $this->guardWorkspace($workspace, $productSource);

        $productSource->delete();

        return response()->noContent();
    }

    private function guardWorkspace(Workspace $workspace, ProductSource $source): void
    {
        if ($source->workspace_id !== $workspace->id) {
            abort(404);
        }
    }
}
