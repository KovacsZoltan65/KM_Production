<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\RmaQueryRequest;
use App\Http\Responses\RmaQueryData;
use App\Services\Admin\RmaQueryService;
use Illuminate\Http\JsonResponse;

/** Inherit only the existing RMA JSON exception boundary; never invoke business commands. */
final class RmaQueryController extends RmaController
{
    public function __construct(private readonly RmaQueryService $queries) {}

    public function index(RmaQueryRequest $request): JsonResponse
    {
        $kind = (string) $request->route('query');

        return response()->json(RmaQueryData::page($kind, $this->queries->search($kind, $request->validated())));
    }
}
