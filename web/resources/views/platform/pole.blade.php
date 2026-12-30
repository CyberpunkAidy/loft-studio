@extends('layouts.platform')

{{-- loftstudio.app/pole-studio-software (decision 60): for owners searching for pole studio software. --}}
@section('title', 'Pole studio software: booking, courses and waivers')
@section('description', "Students book a pole, sign your waiver before class and pay into your own Stripe. Level courses, memberships, workshops and check-in too. {$price} a month.")

@section('content')
@include('platform._niche', [
    'route' => 'for.pole',
    'ogTitle' => 'Loft: pole studio software for booking, courses and waivers',
    'ogDescription' => "Numbered poles, waivers and photo choices, level courses, workshops and payments for pole studios. {$price} a month, everything included.",
    'eyebrow' => 'For pole studios',
    'headline' => 'Pole studio software, from',
    'accent' => 'first spin to showcase.',
    'lead' => "Students book their class and their pole, sign your waiver before they arrive, and pay you straight into your own Stripe account. Run level courses, sell memberships and class packs, and see who’s coming at the door. {$price} a month, everything included.",
    'points' => [
        [
            'icon' => 'calendar-days',
            'title' => 'A pole for everyone who books',
            'body' => 'Tell Loft how many poles are in each room and how many students can share one. Each booking is given a numbered pole, the class stops taking bookings when every pole is taken, and the waitlist moves up by itself when someone cancels, with an email to say so.',
            'img' => 'pole-checkin.webp', 'w' => 1200, 'h' => 1047,
            'alt' => 'The check-in roster for Pole Spin & Climb, 6 of 6 booked: each student with their age, phone number and pole number, and a note that everyone said yes to photos and video.',
        ],
        [
            'icon' => 'layers',
            'title' => 'Levels and courses',
            'body' => 'The schedule filters by level, so beginners find the right class. Sell a 6-week intro course as one booking, with a make-up class when someone cancels in time, and let members on a monthly membership book their class every week.',
            'img' => 'pole-course-phone.webp', 'w' => 600, 'h' => 1277, 'phone' => true,
            'alt' => 'Pole Fundamentals on a phone: Mondays at 7:45 PM, ages 16 and up, with a 6-week Intro to Pole course for $150.00 and 7 spots left.',
        ],
        [
            'icon' => 'shield-check',
            'title' => 'Waivers, injuries and photo choices, sorted before class',
            'body' => 'Everyone signs your waiver and answers your injury and photo questions before their first class. The roster at the door shows any injuries, and who’d rather not be in photos, before you film a routine or take a class picture.',
        ],
        [
            'icon' => 'ticket',
            'title' => 'Workshops and showcases',
            'body' => 'Sell tickets to workshops, showcases and parties, including to people without an account, and check them in at the door by code.',
        ],
        [
            'icon' => 'wallet',
            'title' => 'Paid straight to you',
            'body' => 'Memberships, class packs, drop-ins, courses and tickets, paid into your own Stripe account. Sell grip, heels and merchandise in your online shop and at the front desk, and see every sale on one page.',
            'img' => 'sales.webp', 'w' => 1200, 'h' => 828,
            'alt' => 'The Sales page for November: total, online and in-person sales, and a list of membership, pack, drop-in and merchandise sales.',
        ],
        [
            'icon' => 'file-input',
            'title' => 'Switching is on us',
            'body' => "Send your student list from your old software to {$supportEmail} and we’ll move your students and their class credits over for free. Or import it yourself, with a preview first and 30 days to undo.",
            'img' => 'import.webp', 'w' => 1100, 'h' => 803,
            'alt' => 'An import preview: 6 new accounts and 1 existing member, with each family’s children and any medical notes, before anything is imported.',
        ],
    ],
    'extras' => [
        'Memberships with weekly class limits, class packs and drop-ins',
        'A video library for choreography and tutorials, for students whose plan includes it',
        'Check-in on a tablet at the door, or with students’ cards and fobs',
        'Class reminders and waitlist news by email, and by text from your own number',
        'Emails that go out by themselves after a first class and on birthdays',
        'An app for students who want one',
    ],
    'faqs' => [
        ['q' => 'Does each student get their own pole?', 'a' => 'Yes. Set how many poles a class uses and how many students can share one. Each booking is given a numbered pole, shown on the student’s booking and on your roster, and the class stops taking bookings when every pole is taken.'],
        ['q' => 'Can students stay out of class photos?', 'a' => 'Yes. Everyone answers your photo question once, and the check-in roster shows who’d rather not be photographed, so you know before you film or post.'],
        ['q' => 'Can I sell workshops to people who aren’t members?', 'a' => 'Yes. Events have their own tickets, which anyone can buy, with or without an account, and you check them in at the door by code.'],
        ['q' => 'What does Loft cost?', 'a' => "{$price} a month per studio".($yearly ? ", or {$yearly} a year" : '').", with unlimited students, staff and classes. It’s free for {$trialDays} days, and you don’t need a card to start."],
        ['q' => 'Do my students need to download an app?', 'a' => 'No. They book, sign and pay from your schedule link on any phone or computer. There’s an app too, for those who want it.'],
    ],
    'other' => ['route' => 'for.aerial', 'label' => 'Loft for aerial studios', 'text' => 'Teach aerial too? See'],
])
@endsection
