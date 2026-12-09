<?php

namespace App\Services;

use App\Mail\StudioMessage;
use App\Models\Entitlement;
use App\Models\PaymentRequest;
use App\Models\Plan;
use App\Models\Studio;
use App\Models\User;
use App\Support\CheckoutException;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Send a plan to pay (decision 52): staff pick a plan for a member, who gets an email with a
 * signed Pay now link to Stripe Checkout for it. Paying grants the plan as any online purchase does.
 */
class PaymentRequests
{
    public function __construct(
        private readonly Messages $messages,
        private readonly DomainEvents $events,
    ) {}

    /**
     * Send it, replacing an earlier open request for the same plan.
     *
     * @throws CheckoutException when the studio or plan can't take an online payment
     */
    public function send(Studio $studio, User $member, Plan $plan, User $by, ?string $note = null): PaymentRequest
    {
        if (! $studio->stripeReady()) {
            throw new CheckoutException('Connect Stripe under Payments first, so members can pay online.');
        }
        if (! $plan->active || ! $plan->isStripeReady()) {
            throw new CheckoutException("“{$plan->name}” isn’t for sale online. Check it under Plans.");
        }
        if ($plan->kind === 'season' && $plan->season && $plan->season->ends_on->copy()->endOfDay()->isPast()) {
            throw new CheckoutException('That season has ended.');
        }

        $request = DB::transaction(function () use ($studio, $member, $plan, $by, $note) {
            $studio->paymentRequests()->open()->where('user_id', $member->id)->where('plan_id', $plan->id)->get()
                ->each(fn (PaymentRequest $old) => $this->close($old, $by, 'replaced'));
            $request = $studio->paymentRequests()->create([
                'user_id' => $member->id,
                'plan_id' => $plan->id,
                'requested_by' => $by->id,
                'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'expires_at' => now()->addDays(PaymentRequest::DAYS),
            ]);
            $this->events->record('payment_request.sent', $studio, ['plan_id' => $plan->id, 'plan_name' => $plan->name, 'by' => $by->id, 'request_id' => $request->id], $member->id);

            return $request;
        });
        $request->setRelation('studio', $studio)->setRelation('plan', $plan);
        $this->messages->email($member, $this->message($request, $by), "payment_request:{$request->id}");

        return $request;
    }

    public function cancel(PaymentRequest $request, User $by): void
    {
        if ($request->isOpen()) {
            $this->close($request, $by, 'staff');
        }
    }

    /**
     * A Checkout Session paid: if it came from a request, mark that request paid. Once; a request
     * that expired or was cancelled while they were paying is still marked paid, as it was.
     *
     * @param  array<string, mixed>  $meta  the Checkout Session's metadata
     */
    public static function paid(Studio $studio, array $meta, Entitlement $entitlement): void
    {
        $id = (int) ($meta['loft_payment_request_id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $studio->paymentRequests()->whereKey($id)->where('user_id', $entitlement->user_id)->where('plan_id', $entitlement->plan_id)
            ->where('status', '!=', 'paid')
            ->update(['status' => 'paid', 'paid_at' => now(), 'entitlement_id' => $entitlement->id, 'cancelled_at' => null]);
    }

    private function close(PaymentRequest $request, User $by, string $reason): void
    {
        $request->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        $this->events->record('payment_request.cancelled', $request->studio_id, ['plan_id' => $request->plan_id, 'plan_name' => $request->plan?->name, 'by' => $by->id, 'reason' => $reason, 'request_id' => $request->id], $request->user_id);
    }

    private function message(PaymentRequest $request, User $by): StudioMessage
    {
        $studio = $request->studio;
        $plan = $request->plan;
        $price = $plan->priceLabel();
        if ($plan->kind === 'season' && $plan->registration_fee_cents) {
            $price .= ' + '.Money::format($plan->registration_fee_cents, $plan->currency).' registration fee';
        }

        return new StudioMessage(
            $studio,
            "{$plan->name} is ready for you",
            array_values(array_filter([
                "{$by->first_name} at {$studio->name} has set up {$plan->name} for you. Pay online and it starts right away.",
                $request->note ? '“'.$request->note.'”' : null,
            ])),
            array_filter([
                'Plan' => $plan->name,
                'Price' => $price,
                'Includes' => $plan->detailLabel() ?: null,
            ]),
            ['This link works until '.$studio->local($request->expires_at)->format('l, F j').'. Questions? Just reply to this email.'],
            $request->url(),
            'Pay now',
            'payment_request',
        );
    }
}
