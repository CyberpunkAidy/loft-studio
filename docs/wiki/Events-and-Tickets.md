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
| Tickets | One row for each kind: a name ("Adult", "Child"), a price (0 for free), an optional limit of that kind, and an optional note ("Ages 12 and under") |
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
- **Paying by card on their own phone** ([decision 57](Decisions)): under **Paid by**, choose **Card, on their phone**. See below.
- **Totals:** tickets sold of the limit, checked in, revenue, and how many were sold online or at the door.
- **Sales:** each ticket sale is in Admin → Sales under the buyer's name, even with no account.

### Paying on their own phone

For studios with Stripe connected, with no card reader needed:

1. Staff choose the tickets, **Card, on their phone**, and press **Add tickets**. A page shows the amount and a QR code.
2. The buyer points their phone's camera at it and pays on Stripe Checkout, by card or a phone wallet such as Apple Pay. Only cards are taken, so the payment is known at once.
3. The page updates by itself when they've paid, and checks them in if **Check them in now** was ticked. The buyer's phone shows their tickets.

- **Works after the show starts,** when online sales have closed, until the event is over.
- **Name and email:** if staff leave them blank, the ones typed on Stripe's page are used, so the door list says who it is and they're emailed their tickets.
- **Helping the next person meanwhile:** the sale stays on the door list as **Paying**, with **Show code to pay** to bring the code back. It settles by itself, whether or not staff have the page open.
- **Not paid:** **Cancel sale** lets the tickets go and closes Stripe's page. Otherwise they're held for 30 minutes. If the payment goes through just as staff cancel, the sale stands.
- **Refunds:** from Sales, like a card reader sale.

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
| `ticket_purchases` | One buyer's tickets: name and email (no account needed; `user_id` when signed in), `status` (`pending` while paying, `active`, `cancelled`, or `released` when the payment never came), `source` (web or staff), quantity, total, `check_in_when_paid` (paying by phone at the door), and the private `token` |
| `tickets` | One per person: the kind and price at the time of sale, the door `code`, and when and by whom it was checked in |
| `order_items.ticket_purchase_id` | The sale in the ledger, as `tickets` lines: one per kind of ticket ("Spring Showcase · Adult"), or one for the lot when staff charged their own amount |

`App\Services\TicketSales` holds the rules: what's left (tickets being paid for count as taken), online checkout, door sales, paying by phone at the door, check-in, cancelling, and settling Checkout (webhook, return page, staff's waiting page, hourly sweep). A phone sale's order is `in_person` with the method `phone`, pending and unnumbered until it's paid. The Checkout Session carries `loft_kind` `tickets`. Recorded as `tickets.bought` and `tickets.cancelled`, with no names or addresses.

## Not yet

- QR codes on tickets and scanning them at the kiosk.
- Charging tickets on a Stripe card reader (the point of sale's readers take products and plans).
- A member's tickets under My account (for now, the email's link shows them).
- Promo codes, and passing the card fee on to buyers.
- Assigned seats.
- An image for the event, and events in the mobile app.
