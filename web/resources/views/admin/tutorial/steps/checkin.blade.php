<p>Check-in lists who’s booked into each class. It’s made for a phone or tablet at the door.</p>
<ol>
    <li>Open <strong>Check-in</strong>. It shows today’s classes; the arrows at the top show another day.</li>
    <li>Pick the class.</li>
    <li>Press <strong>Here</strong> as each person arrives. Pressed it by mistake? Press it again.</li>
    <li>After class, press <strong>No-show</strong> for anyone who didn’t come.@if ($studio->setting('no_show_consumes_credit')) Under your studio’s policy, a no-show still uses their class.@endif</li>
</ol>
<p>Members can also check themselves in at a kiosk by the door, by tapping a tag or scanning the code in their account.@if (auth()->user()->hasRoleIn($studio, 'admin')) Set one up under <a href="{{ route('studio.admin.access.index') }}">Check-in devices</a>.@endif</p>
