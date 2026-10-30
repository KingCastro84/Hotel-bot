# Owner side - install guide (step 2 overlay)

Run in PowerShell from D:\migingo-guide. This overlay only adds and replaces files; it needs no new migrations
(so `php artisan migrate:fresh --seed` is NOT required again, but run it once if you have not yet done so).

## 1. Install
```
git add -A
git commit -m "food bot step 1: ordering, ledger, tests"
Expand-Archive -Path D:\downloads\migingo-owner-overlay.zip -DestinationPath D:\migingo-guide -Force
```
Then add ONE line to .env, with the WhatsApp numbers of the owner and staff (comma separated, no spaces):
```
RESTAURANT_STAFF_NUMBERS=254700000000,254711111111
```
Then:
```
php artisan optimize:clear
php artisan test
```
Expected: 88 tests passing (51 before, plus 37 new: staff console, notifications, phone numbers and two webhook tests).

## 2. How staff use it
Staff send ordinary WhatsApp messages to the bot's number, starting with "!". Anyone not in RESTAURANT_STAFF_NUMBERS is
just a customer, even if they type "!".

| Message | What it does |
|---|---|
| !orders | active orders |
| !order 12 | details of order 12 (items, customer, address, what is unpaid) |
| !confirm 12 / !preparing 12 / !ready 12 | move the order forward; the customer is messaged automatically |
| !ontheway 12 | delivery orders only |
| !done 12 | delivered or collected; reminds you if it is still unpaid |
| !cancel 12 | cancels and reverses the charge; tells the customer |
| !cash 12 [amount] | cash received (default: the unpaid rest of the order) |
| !mpesa 12 QGH7ABCD12 [amount] | M-Pesa received; the same code can never be recorded twice |
| !balance 0712345678 | what a customer owes or is owed, with recent activity |
| !debt 0712345678 1500 old tab | record an old debt owed to you |
| !credit 0712345678 500 goodwill | give a customer credit |
| !refund 0712345678 500 mpesa CODE | money you paid back |
| !limit 0712345678 2000 | how much a customer may owe on account (0 switches it off) |
| !soldout burger / !available burger | stop or restart a menu item |
| !today | orders, sales, payments received, total owed |
| !debtors | who owes money |

## 3. Important limit: the 24-hour rule
WhatsApp only lets the bot send free-form messages to a person who messaged it in the last 24 hours.
- Staff alerts for new orders reach a staff member only if they sent the bot something (for example !help) in the last 24 hours.
  Ask staff to send !help when they start their shift.
- Customer updates (confirmed, ready, ...) are sent when the customer wrote within 24 hours. Otherwise the bot tells you
  "please call <number>". Reaching people outside the window needs Meta-approved templates, a later phase.
