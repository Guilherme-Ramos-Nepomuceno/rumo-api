<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;

class CategoryController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $categories = Category::visibleTo($user)
            ->withCount(['tasks' => fn ($q) => $q->where('user_id', $user->id)])
            ->get();

        return CategoryResource::collection($categories);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'label' => 'required|string|max:100',
            'is_recovery' => 'sometimes|boolean',
            'quadrant' => ['sometimes', 'nullable', Rule::in(Category::QUADRANTS)],
            'icon' => 'nullable|string',
            'color' => 'nullable|string',
        ]);

        $exists = $request->user()->categories()
            ->where('label', $data['label'])
            ->exists();

        if ($exists) {
            return response()->json(['message' => 'Você já possui uma categoria com este nome.'], 422);
        }

        $category = new Category($data);
        if (isset($data['id'])) {
            $category->id = $data['id'];
        }
        $request->user()->categories()->save($category);

        return new CategoryResource($category);
    }

    public function update(Request $request, Category $category)
    {
        Gate::authorize('update', $category);

        $validated = $request->validate([
            'label' => 'sometimes|required|string|max:100',
            'is_recovery' => 'sometimes|boolean',
            'quadrant' => ['sometimes', 'nullable', Rule::in(Category::QUADRANTS)],
            'color' => 'nullable|string|max:50',
            'icon'  => 'nullable|string|max:50',
            'archived' => 'sometimes|boolean',
        ]);

        // Front antigo manda só is_recovery: vira o quadrante de recuperação
        if (! empty($validated['is_recovery']) && empty($validated['quadrant'])) {
            $validated['quadrant'] = 'recovery';
        }

        if (array_key_exists('archived', $validated)) {
            $category->archived_at = $validated['archived'] ? ($category->archived_at ?? now()) : null;
            unset($validated['archived']);
        }

        $category->fill($validated)->save();

        return new CategoryResource($category->loadCount(['tasks' => fn ($q) => $q->where('user_id', $request->user()->id)]));
    }

    /** Mescla uma categoria personalizada em outra, migrando todas as tarefas da pessoa. */
    public function merge(Request $request, Category $category)
    {
        Gate::authorize('delete', $category);

        if ($category->is_system) {
            return response()->json(['message' => 'Categorias do sistema não podem ser mescladas.'], 403);
        }

        $data = $request->validate([
            'target_id' => ['required', 'uuid', Rule::notIn([$category->id])],
        ]);

        $user = $request->user();
        $target = Category::visibleTo($user)->find($data['target_id']);
        if (!$target) {
            return response()->json(['message' => 'Categoria de destino inválida.'], 422);
        }

        DB::transaction(function () use ($user, $category, $target) {
            $user->tasks()->where('category_id', $category->id)->update(['category_id' => $target->id]);
            $category->delete();
        });

        return new CategoryResource($target->loadCount(['tasks' => fn ($q) => $q->where('user_id', $user->id)]));
    }

    public function destroy(Category $category)
    {
        Gate::authorize('delete', $category);

        if ($category->is_system) {
            return response()->json(['message' => 'System categories cannot be deleted'], 403);
        }

        // As tarefas não somem com a categoria: vão para "Outros" (do sistema),
        // ou ficam sem categoria se ela não existir
        $fallbackId = Category::where('is_system', true)
            ->where('label', Category::FALLBACK_LABEL)
            ->value('id');

        DB::transaction(function () use ($category, $fallbackId) {
            $category->tasks()->update(['category_id' => $fallbackId]);
            $category->delete();
        });

        return response()->json(null, 204);
    }
}
