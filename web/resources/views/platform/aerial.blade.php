@extends('layouts.platform')

{{-- loftstudio.app/aerial-studio-software (decision 60): for owners searching for aerial studio software. --}}
@section('title', 'Aerial studio software for silks, lyra and trapeze')
@section('description', "Members book a silk, lyra or trapeze, sign your waiver before class and pay into your own Stripe. Courses, kids’ classes and check-in too. {$price} a month.")

@section('content')
@include('platform._niche', [
    'route' => 'for.aerial',
    'ogTitle' => 'Loft: aerial studio software for silks, lyra and trapeze',
    'ogDescription' => "Apparatus booking, waivers and injury notes, courses, kids’ classes and payments for aerial studios. {$price} a month, everything included.",
    'eyebrow' => 'For aerial studios',
    'headline' => 'Aerial studio software that knows your',
    'accent' => 'silks from your lyras.',
    'lead' => "Members choose their apparatus when they book, answer your waiver and injury questions before they’re in the air, and pay you straight into your own Stripe account. {$price} a month, everything included.",
    'points' => [
        [
            'icon' => 'calendar-days',
            'title' => 'Book the apparatus, not just the class',
            'body' => 'Tell Loft what’s rigged in each room and how many people can share each silk, lyra or trapeze. Members pick their apparatus when they book, or No preference, and see the spots left on each. When the lyras are full, they join the waitlist and move up by themselves when someone cancels.',
            'img' => 'book-phone.webp', 'w' => 600, 'h' => 1271, 'phone' => true,
            'alt' => 'Booking Open Practice on a phone: choose who’s coming, then Silks (8 spots left) or Lyra (full, join the waitlist).',
        ],
        [
            'icon' => 'shield-check',
            'title' => 'Waivers and injury notes before anyone leaves the ground',
            'body' => 'Everyone signs your waiver and answers your injury and photo questions before their first class, and a parent or guardian signs for children. At the door, the roster shows each person’s apparatus, waiver and injury notes.',
            'img' => 'checkin.webp', 'w' => 1200, 'h' => 1031,
            'alt' => 'The check-in roster for Kids Aerial Silks: each child with their age, parent’s phone number, silk number and a medical note.',
        ],
        [
            'icon' => 'layers',
            'title' => 'Courses, levels and kids’ classes',
            'body' => 'Sell an 8-week course as one booking, with a make-up class when someone cancels in time. The schedule filters by age group and level, parents book every child from one account, and members on a monthly membership can book their class every week.',
            'img' => 'schedule-phone.webp', 'w' => 600, 'h' => 1131, 'phone' => true,
            'alt' => 'The studio’s schedule on a parent’s phone: Kids Aerial Silks, with Maya and Leo booked.',
        ],
        [
            'icon' => 'wallet',
            'title' => 'Paid straight to you',
            'body' => 'Memberships, class packs, drop-ins, courses and event tickets, paid into your own Stripe account. Sell at the front desk too, and see every sale on one page.',
            'img' => 'sales.webp', 'w' => 1200, 'h' => 828,
            'alt' => 'The Sales page for November: total, online and in-person sales, and a list of membership, pack, drop-in and merchandise sales.',
        ],
        [
            'icon' => 'file-input',
            'title' => 'Switching is on us',
            'body' => "Send your member list from your old software to {$supportEmail} and we’ll move your members, families and class credits over for free. Or import it yourself, with a preview first and 30 days to undo.",
            'img' => 'import.webp', 'w' => 1100, 'h' => 803,
            'alt' => 'An import preview: 6 new accounts and 1 existing member, with each family’s children and any medical notes, before anything is imported.',
        ],
    ],
    'extras' => [
        'Memberships with weekly class limits, class packs and drop-ins',
        'Tickets for showcases and workshops, also sold to people without an account',
        'Check-in on a tablet at the door, or with members’ cards and fobs',
        'A video library of recorded classes and tutorials for members',
        'Class reminders and waitlist news by email, and by text from your own number',
        'Emails that go out by themselves after a first class and on birthdays',
        'An online shop and point of sale',
        'An app for members who want one',
    ],
    'faqs' => [
        ['q' => 'Can members choose between silks, lyra and trapeze?', 'a' => 'Yes. When a class uses more than one kind of apparatus, members choose one when they book and see the spots left on each, or choose No preference. Their spot shows on their booking and on your check-in roster, and you can move someone to another apparatus.'],
        ['q' => 'How do waivers work for kids?', 'a' => 'Parents book from their own account and sign for each child. Everyone answers your injury and photo questions once, and you see the answers on the roster at check-in.'],
        ['q' => 'Can I sell an 8-week course?', 'a' => 'Yes. Sell a run of a weekly class as one series: members pay once for the whole course, people who join late pay for the classes left, and cancelling in time earns a make-up class.'],
        ['q' => 'What does Loft cost?', 'a' => "{$price} a month per studio".($yearly ? ", or {$yearly} a year" : '').", with unlimited members, staff and classes. It’s free for {$trialDays} days, and you don’t need a card to start."],
        ['q' => 'Do my members need to download an app?', 'a' => 'No. They book, sign and pay from your schedule link on any phone or computer. There’s an app too, for those who want it.'],
    ],
    'other' => ['route' => 'for.pole', 'label' => 'Loft for pole studios', 'text' => 'Teach pole too? See'],
])
@endsection
