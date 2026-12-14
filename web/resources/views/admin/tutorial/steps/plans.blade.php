<p>Plans are what members buy. Each one covers all of your classes, or only some.</p>
<h2>The four kinds</h2>
<ul>
    <li><strong>Monthly membership:</strong> renews every month until cancelled, with an optional limit on classes a week.</li>
    <li><strong>Seasonal tuition:</strong> billed monthly until the season ends, for classes that run a term.</li>
    <li><strong>Class pack:</strong> a number of classes, one used per booking, valid for a set number of days.</li>
    <li><strong>Drop-in:</strong> one class.</li>
</ul>
<h2>What a plan covers</h2>
<p>Leave <strong>Every program</strong> ticked, or untick it and choose plan tags, so that a kids’ membership books only kids’ classes, for example. Tick <strong>Includes the video library</strong> to let members watch your videos while the plan is current.</p>
<h2>Selling online</h2>
<p>Once Stripe is connected, press <strong>Create in Stripe</strong> beside each plan. Members can then buy it from your Plans page, or while booking a class it covers.</p>
@unless ($studio->stripeReady())
    <p class="small muted">Stripe isn’t connected yet, so this step ticks itself off once you’ve connected it and created your plans in Stripe.</p>
@endunless
