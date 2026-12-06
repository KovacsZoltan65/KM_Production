<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\RmaService;

/** Marker for the isolated admin HTTP boundary; no production routes are registered. */
abstract class RmaController extends Controller
{
    public function __construct(protected readonly RmaService $service) {}
}
