<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Http\Requests\PlaceOrderRequest;
use App\Modules\Orders\Http\Resources\OrderResource;
use App\Modules\Orders\Services\PlaceOrderService;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    public function __construct(
        protected PlaceOrderService $service,
    ) {}

    public function store(PlaceOrderRequest $request): JsonResponse
    {
        $order = $this->service->place($request->user(), $request->validated());
        $order->load(['orderItems', 'orderedExaminations', 'overlapDecisions']);

        return response()->json([
            'order' => new OrderResource($order),
        ], 201);
    }
}
