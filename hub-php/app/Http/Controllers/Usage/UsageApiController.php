<?php

namespace App\Http\Controllers\Usage;

use App\Domain\Usage\Usage;
use App\Http\Controllers\Controller;
use App\Support\Api;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/** `POST /api/v1/usage`, the app's daily anonymous usage report. */
class UsageApiController extends Controller
{
    public function preflight(): Response
    {
        return Api::preflight();
    }

    public function store(Request $request): Response
    {
        $validator = Validator::make($request->all(), [
            'version' => ['required', 'string', 'max:20', 'regex:/^\d+\.\d+\.\d+$/D'],
            'first_this_week' => ['sometimes', 'boolean'],
        ]);
        if ($validator->fails()) {
            return Api::error('A usage report needs a version such as 1.35.0, and first_this_week must be true or false.', 422);
        }

        $data = $validator->validated();
        Usage::record($data['version'], (bool) ($data['first_this_week'] ?? false));

        return new Response('', 204, Api::CORS_HEADERS);
    }
}
