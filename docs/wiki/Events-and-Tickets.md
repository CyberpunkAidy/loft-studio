# Events and Tickets

Studios sell tickets to their shows, showcases and recitals in Loft ([decision 56](Decisions)). Anyone can buy, with or without an account: a parent buying for grandparents doesn't have to join the studio. Staff sell at the door too, and check people in by the code on each ticket.

These are different from **events in Programs**, which are one-off classes members book with a plan or a drop-in. A ticketed event is for an audience: seats, not spots in a class.

## Setting one up

**Admin → Events → New event:**

| Field | Meaning |
|---|---|
| Name, date, start and end time | The end time is optional. One earlier than the start means after midnight |
| Venue, address | Shown on the event's page and in the ticket email |
| About the event | Who it's for, how long it runs, and the studio's refund rules |
| Tickets | One row for each kind: a name ("Adult", "Kid 10 & under"), a price (0 for free), an optional limit of that kind, and an optional note ("Bring two cans of food") |
| Most tickets in all | The venue's capacity. Free tickets count too, so the studio knows who's coming |
| Most tickets per order | 10 unless changed. Staff selling at the door aren't limited by it |
| Published | Puts the event on the studio's site, with **Events** in its menu |
| Online sales are open | Untick to stop online sales; the door still works |

- **Changing a price** doesn't change tickets already sold: each ticket keeps the price it was sold at.
- **Removing a kind of ticket** people have bought isn't allowed. Set its limit to the number sold to stop selling it.
- **Admins see a draft's page** before it's published, to check it.

## Buying online

- **The event's page** (`/{studio}/events/{id}`): when and where, the description, and a number to choose for each kind of ticket, with how many are left once few remain. Then the buyer's name and email.
- **Free tickets** are issued at once. **Paid ones** go to Stripe Checkout on the studio's account; free ones in the same order ride along but aren't on the Stripe page.
- **Holding tickets:** a purchase holds its tickets for 30 minutes while the buyer pays, so the last seats can't be sold twice. Coming back without paying, letting Checkout expire, or a bank payment failing lets them go. The hourly housekeeping settles any Checkout the webhook missed.
- **When sales stop:** online sales close when the event starts, when it's sold out, or when staff close them.
- **One email** with the tickets: the event, when and where, how many of each kind, what was paid, and each ticket's door code, with a link to the buyer's tickets page.

## The tickets page

`/{studio}/tickets/{token}`: the buyer's private link, in their email, with no sign-in. It lists each ticket with its door code, such as `K7Q2-M9XD`. Codes use letters and digits that can't be misread (no 0, O, 1, I or L). The token is 40 random characters; the page isn't indexed by search engines.

## At the door

**Admin → Events → (the event):**

- **Check in:** type the code from someone's ticket, in any case and with or without the dash. A cancelled or unpaid ticket, or one already used, says so. Or press **Check in** next to the ticket on the door list; **Undo** reverses it.
- **Door list:** everyone with tickets, their codes and kinds, what they paid and whether online or at the door. Search by name, email or code.
- **Sell at the door:** choose how many of each kind, how they paid (cash, card, check and so on, or comp), and optionally an amount (the ticket prices otherwise), a name, an email (they're emailed their tickets) and a note. **Check them in now** is ticked, for people standing at the door. Sales stay open at the door until the event is over, as long as there's room.
- **Totals:** tickets sold of the limit, checked in, revenue, and how many were sold online or at the door.
- **Sales:** each ticket sale is in Admin → Sales under the buyer's name, even with no account.

## Cancelling and refunds

- **Cancel**, on the door list: the tickets stop working and the buyer is emailed. Money back is a refund, separately, under Sales.
- **Refunding or voiding the sale** does the same: a full refund (from Loft or the Stripe Dashboard) or a voided door sale cancels the tickets and emails the buyer that they were refunded.

## Linking from another website

A studio with its own website can link its event listing to the event's page on Loft. On a WordPress site with an "event link" field, that's the only change needed.

## How it's stored

| Table | What |
|---|---|
| `studio_events` | The event: name, `starts_at`, `ends_at`, venue, address, description, `capacity`, `max_per_order`, `published`, `sales_open`. Named so because `Event` is Laravel's event facade |
| `ticket_types` | What's on sale: name, note, `price_cents`, optional `capacity`, `position` |
| `ticket_purchases` | One buyer's tickets: name and email (no account needed; `user_id` when signed in), `status` (`pending` while paying, `active`, `cancelled`, or `released` when the payment never came), `source` (web or staff), quantity, total, and the private `token` |
| `tickets` | One per person: the kind and price at the time of sale, the door `code`, and when and by whom it was checked in |
| `order_items.ticket_purchase_id` | The sale in the ledger, as `tickets` lines: one per kind of ticket ("Nutcracker in the Air · Adult"), or one for the lot when staff charged their own amount |

`App\Services\TicketSales` holds the rules: what's left (tickets being paid for count as taken), online checkout, door sales, check-in, cancelling, and settling Checkout (webhook, return page, hourly sweep). The Checkout Session carries `loft_kind` `tickets`. Recorded as `tickets.bought` and `tickets.cancelled`, with no names or addresses.

## Not yet

- QR codes on tickets and scanning them at the kiosk.
- A member's tickets under My account (for now, the email's link shows them).
- Promo codes, and passing the card fee on to buyers.
- Assigned seats.
- An image for the event, and events in the mobile app.
