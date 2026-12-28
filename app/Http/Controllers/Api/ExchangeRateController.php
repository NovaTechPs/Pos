<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CurrencyRates;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** «أسعار الصرف» for the apps. */
class ExchangeRateController extends Controller
{
    public function __construct(private CurrencyRates $rates) {}

    public function show(Request $request): JsonResponse
    {
        return $this->answer($request);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['jod_to_ils' => ['required', 'numeric', 'gt:0', 'max:100000'], 'usd_to_ils' => ['required', 'numeric', 'gt:0', 'max:100000']]);
        $this->rates->save((int) $request->user()->tenant_id, (float) $data['jod_to_ils'], (float) $data['usd_to_ils']);

        return $this->answer($request);
    }

    public function refresh(Request $request): JsonResponse
    {
        try {
            $this->rates->refresh((int) $request->user()->tenant_id);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['rates' => $exception->getMessage()]);
        }

        return $this->answer($request);
    }

    private function answer(Request $request): JsonResponse
    {
        return response()->json(['rates' => $this->rates->get((int) $request->user()->tenant_id)]);
    }
}
