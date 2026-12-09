<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentRequest;
use App\Models\Studio;
use App\Models\User;
use App\Services\PaymentRequests;
use App\Support\CheckoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Send a plan to pay (decision 52), from a member's page. */
class PaymentRequestController extends Controller
{
    public function store(Request $request, Studio $studio, User $member, PaymentRequests $requests): RedirectResponse
    {
        $data = $request->validate([
            'request_plan_id' => ['required', Rule::exists('plans', 'id')->where('studio_id', $studio->id)],
            'request_note' => ['nullable', 'string', 'max:500'],
        ], [], ['request_plan_id' => 'plan', 'request_note' => 'message']);
        $plan = $studio->plans()->findOrFail($data['request_plan_id']);
        try {
            $requests->send($studio, $member, $plan, $request->user(), $data['request_note'] ?? null);
        } catch (CheckoutException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Sent “{$plan->name}” to {$member->email}. It’s on their account once they pay.");
    }

    public function destroy(Request $request, Studio $studio, PaymentRequest $paymentRequest, PaymentRequests $requests): RedirectResponse
    {
        $requests->cancel($paymentRequest, $request->user());

        return back()->with('success', "Cancelled. The link for “{$paymentRequest->plan->name}” no longer works.");
    }
}
