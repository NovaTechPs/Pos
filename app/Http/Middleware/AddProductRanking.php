<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ProductRanking;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds sold_quantity and total_stock_quantity to every product of a catalog reply, so the cashier
 * app lists best sellers first and items with no stock in any branch last. Works on both the
 * POS catalog ({categories: [{products: [...]}]}) and the wholesale list ({products: [...]}).
 */
class AddProductRanking
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();
        if (! $response instanceof JsonResponse || ! $response->isSuccessful() || ! $user instanceof User) {
            return $response;
        }

        $data = $response->getData(true);
        if (! is_array($data)) {
            return $response;
        }
        $tenantId = (int) $user->tenant_id;
        if (isset($data['categories']) && is_array($data['categories'])) {
            $products = [];
            foreach ($data['categories'] as $category) {
                foreach ((array) ($category['products'] ?? []) as $product) {
                    $products[] = $product;
                }
            }
            ProductRanking::annotate($tenantId, $products);
            $index = 0;
            foreach ($data['categories'] as &$category) {
                foreach ((array) ($category['products'] ?? []) as $key => $product) {
                    $category['products'][$key] = $products[$index++];
                }
            }
            unset($category);
        } elseif (isset($data['products']) && is_array($data['products'])) {
            ProductRanking::annotate($tenantId, $data['products']);
        } else {
            return $response;
        }

        return $response->setData($data);
    }
}
