<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Http\Requests\AdjustPaymentRequest;
use App\Modules\Orders\Http\Requests\BillingLookupRequest;
use App\Modules\Orders\Http\Requests\PostPaymentRequest;
use App\Modules\Orders\Http\Requests\RefundPaymentRequest;
use App\Modules\Orders\Http\Requests\ReversePaymentRequest;
use App\Modules\Orders\Http\Resources\BillingResource;
use App\Modules\Orders\Http\Resources\PaymentReceiptResource;
use App\Modules\Orders\Http\Resources\PaymentResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Services\ManagePaymentWorkflowService;
use Illuminate\Http\JsonResponse;

class PaymentController extends Controller
{
    public function __construct(
        protected ManagePaymentWorkflowService $service,
    ) {}

    public function billing(BillingLookupRequest $request): JsonResponse
    {
        $billing = $this->service->billing(
            $request->user(),
            $request->validated('order_number'),
        );

        return response()->json([
            'billing' => new BillingResource($billing),
        ]);
    }

    public function store(PostPaymentRequest $request, Order $order): JsonResponse
    {
        $payment = $this->service->post($request->user(), $order, $request->validated());

        return response()->json([
            'payment' => new PaymentResource($payment),
        ], 201);
    }

    public function reverse(ReversePaymentRequest $request, Payment $payment): JsonResponse
    {
        $data = $request->validated();
        $reversal = $this->service->reverse(
            $request->user(),
            $payment,
            $data['reason'],
            $data['reference'],
        );

        return response()->json([
            'payment' => new PaymentResource($reversal),
        ], 201);
    }

    public function refund(RefundPaymentRequest $request, Payment $payment): JsonResponse
    {
        $refund = $this->service->refund($request->user(), $payment, $request->validated());

        return response()->json([
            'payment' => new PaymentResource($refund),
        ], 201);
    }

    public function adjust(AdjustPaymentRequest $request, Payment $payment): JsonResponse
    {
        $adjustment = $this->service->adjust($request->user(), $payment, $request->validated());

        return response()->json([
            'payment' => new PaymentResource($adjustment),
        ], 201);
    }

    public function receipt(Payment $payment): JsonResponse
    {
        $receipt = $this->service->receipt(request()->user(), $payment);

        return response()->json([
            'receipt' => new PaymentReceiptResource($receipt),
        ]);
    }
}
