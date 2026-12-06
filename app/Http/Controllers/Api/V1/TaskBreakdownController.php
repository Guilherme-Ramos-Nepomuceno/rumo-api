<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Tasks\BreakdownService;
use Illuminate\Http\Request;

class TaskBreakdownController extends Controller
{
    public function __construct(private BreakdownService $breakdown)
    {
    }

    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'title'               => 'required|string|max:255',
            'description'         => 'nullable|string|max:2000',
            'category_id'         => 'nullable|uuid',
        ]);

        return response()->json($this->breakdown->breakdown(
            $request->user(),
            $data,
            now($this->userTimezone($request)),
        ));
    }
}
