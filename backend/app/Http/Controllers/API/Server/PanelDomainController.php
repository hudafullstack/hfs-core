<?php

namespace App\Http\Controllers\API\Server;

use App\Http\Controllers\Controller;
use App\Services\Server\PanelDomainService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

class PanelDomainController extends Controller
{
    public function show(PanelDomainService $service): JsonResponse
    {
        return response()->json([
            'panel_domain' => $service->status(),
        ]);
    }

    public function update(Request $request, PanelDomainService $service): JsonResponse
    {
        $validated = $request->validate([
            'panel_domain' => ['required', 'string', 'max:253'],
            'api_domain' => ['required', 'string', 'max:253'],
            'ssl_mode' => ['required', 'in:letsencrypt,custom,proxy'],
            'certificate_pem' => ['nullable', 'required_if:ssl_mode,custom', 'string', 'max:16384'],
            'private_key_pem' => ['nullable', 'required_if:ssl_mode,custom', 'string', 'max:16384'],
            'ca_bundle_pem' => ['nullable', 'string', 'max:16384'],
        ]);

        try {
            $result = $service->apply($validated);

            return response()->json([
                'result' => $result,
                'panel_domain' => $service->status(),
                'message' => $result['message'],
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['panel_domain' => [$e->getMessage()]],
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
