@php($validity = (int) $studio->setting('waiver_validity_days'))
<p>Each person signs your waiver before their first class: adults for themselves, and a parent or guardian for a child. Loft keeps the exact text each person signed, with their signature.</p>
<ul>
    <li><strong>Every class, or only some:</strong> one waiver can cover the whole studio and another only your aerial classes, for example.</li>
    <li><strong>How long a signature lasts:</strong> your studio setting ({{ $validity ? $validity.' days' : 'no expiry' }}), or a different length for this waiver.</li>
    <li><strong>Changing the text:</strong> once anyone has signed, saving new text publishes a new version, and everyone signs again.</li>
    <li><strong>At the door:</strong> staff see who hasn’t signed. They can let someone in anyway by giving a reason, and the reason is kept.</li>
    <li><strong>Your records:</strong> Download signed waivers gives you every signature as a ZIP file.</li>
</ul>
<p class="small muted">Loft doesn’t write your waiver. Use your own, ideally checked by your lawyer or insurer.</p>
