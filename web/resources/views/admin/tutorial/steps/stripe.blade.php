<p>Loft takes payments through <strong>Stripe</strong>. You connect your own Stripe account, so members pay you directly: the money goes to your bank, Stripe’s fees come out of it, and refunds and disputes are handled in your Stripe account.</p>
@if ($studio->isDemo())
    <div class="alert alert-info">Payments are off in the demo, so this step can’t be finished here.</div>
@endif
<h2>Connecting</h2>
<ol>
    <li>On Payments, press <strong>Connect Stripe</strong>.</li>
    <li>Stripe asks about your business and the bank account for your payouts. Have those details to hand.</li>
    <li>Stripe sends you back to Loft. If you stop partway, press <strong>Continue Stripe setup</strong> to finish.</li>
</ol>
<p>You choose which payment methods members see (cards, Apple Pay, Google Pay, bank debit and so on) in your Stripe Dashboard, under Settings → Payment methods.</p>
<p class="small muted">Not ready for Stripe? You can still take payments at the front desk: record them on a member’s page with Add a plan, or at the point of sale.</p>
