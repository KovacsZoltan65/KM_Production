<?php

namespace App\Http\Responses;

use App\Http\Controllers\Admin\RmaController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RmaExceptions
{
    /** Called by the existing Inertia exception responder after Laravel reporting. */
    public static function response(Response $response): Response
    {
        $status = $response->getStatusCode();
        $message = match (true) {
            $status >= 500 => 'rma.errors.internal',
            $status === 401 => 'rma.errors.unauthenticated',
            $status === 403 => 'rma.errors.forbidden',
            $status === 404 => 'rma.errors.not_found',
            default => null,
        };
        if ($message !== null) {
            return response()->json(['message' => __($message)], $status >= 500 ? 500 : $status);
        }

        // Retain validation details and transport status, never Laravel debug diagnostics.
        if ($status >= 400 && $response instanceof JsonResponse) {
            $data = $response->getData(true);
            if (is_array($data)) {
                $response->setData(array_intersect_key($data, array_flip(['message', 'errors'])));
            }
        }

        return $response;
    }

    public static function handles(Request $request): bool
    {
        $controller = $request->route()?->getAction('controller');

        return is_string($controller) && is_subclass_of(explode('@', $controller)[0], RmaController::class);
    }
}
