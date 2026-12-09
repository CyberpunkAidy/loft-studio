<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\PaymentRequest;
use App\Models\Studio;
use App\Services\PlanCheckout;
use App\Services\Stripe\StripeException;
use App\Support\CheckoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/**
 * /{studio}/pay/{request}: where a plan staff sent to pay leads (decision 52). The link is signed and
 * works without signing in, so a member who has never chosen a password can still pay.
 */
class PayController extends Controller
{
    public function show(Request $request, Studio $studio, PaymentRequest $paymentRequest): View
    {
        $this->verify($request);

        return view('studio.pay', ['payment' => $paymentRequest->load('plan.season', 'user')]);
    }

    public function start(Request $request, Studio $studio, PaymentRequest $paymentRequest, PlanCheckout $checkout): RedirectResponse
    {
        $this->verify($request);
        if (! $paymentRequest->isOpen()) {
            return redirect($paymentRequest->url());
        }
        $done = URL::signedRoute('studio.pay.done', ['studio' => $studio, 'paymentRequest' => $paymentRequest]);
        try {
            $session = $checkout->start($studio, $paymentRequest->user, $paymentRequest->plan, ['payment_request' => $paymentRequest->id],
                $done.'&session_id={CHECKOUT_SESSION_ID}', $paymentRequest->url());
        } catch (CheckoutException $e) {
            return redirect($paymentRequest->url())->with('error', $e->getMessage());
        } catch (StripeException $e) {
            report($e);

            return redirect($paymentRequest->url())->with('error', 'We couldn’t start checkout: '.$e->getMessage());
        }

        return redirect()->away($session['url']);
    }

    /** Stripe sends them back here: fulfil now rather than wait for the webhook. */
    public function done(Request $request, Studio $studio, PaymentRequest $paymentRequest, PlanCheckout $checkout): RedirectResponse
    {
        abort_unless($request->hasValidSignatureWhileIgnoring(['session_id']), 403);
        $id = (string) $request->query('session_id', '');
        if (str_starts_with($id, 'cs_')) {
            try {
                $confirmed = $checkout->confirm($studio, $paymentRequest->user, $id);
            } catch (StripeException $e) {
                report($e);
                $confirmed = null;
            }
            if ($confirmed && (int) ($confirmed['cs']['metadata']['loft_payment_request_id'] ?? 0) === $paymentRequest->id && ! $confirmed['result']->entitlement
                && ($confirmed['cs']['payment_status'] ?? '') === 'unpaid') {
                return redirect($paymentRequest->url())->with('success', 'Thanks! Your payment is processing. Bank payments can take a few business days; we’ll email you when it goes through.');
            }
        }
        $paymentRequest->refresh();

        return redirect($paymentRequest->url())->with('success', $paymentRequest->status === 'paid'
            ? 'Payment received. Thank you!'
            : 'Thanks! We’re confirming your payment; it will show here in a moment.');
    }

    private function verify(Request $request): void
    {
        abort_unless($request->hasValidSignature(), 403, 'This link isn’t valid. Use the link in your email, or ask the studio to send it again.');
    }
}
