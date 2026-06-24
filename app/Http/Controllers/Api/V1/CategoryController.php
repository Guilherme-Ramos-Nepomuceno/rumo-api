<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    public function index(Request $request)
    {
        $categories = Category::where('user_id', $request->user()->id)
            ->orWhere('is_system', true)
            ->get();

        return CategoryResource::collection($categories);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|uuid',
            'label' => 'required|string|max:100',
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
            'label' => 'required|string|max:100',
            'color' => 'nullable|string|max:50',
            'icon'  => 'nullable|string|max:50',
        ]);

        $category->update($validated);

        return new CategoryResource($category);
    }

    public function destroy(Category $category)
    {
        Gate::authorize('delete', $category);

        if ($category->is_system) {
            return response()->json(['message' => 'System categories cannot be deleted'], 403);
        }

        // Delete all tasks linked to this category before removing it
        $category->tasks()->delete();

        $category->delete();
        return response()->json(null, 204);
    }
}
