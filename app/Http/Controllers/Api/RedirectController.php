<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Redirect;
use Illuminate\Http\JsonResponse;

class RedirectController extends Controller
{
    public function index(): JsonResponse
    {
        $data = Redirect::where('is_active', true)->orderBy('from_path')->get()
            ->map(fn (Redirect $r) => ['from' => $r->from_path, 'to' => $r->to_path, 'status' => $r->status_code])->all();

        return response()->json(['data' => $data]);
    }
}
