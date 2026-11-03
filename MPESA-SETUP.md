# M-Pesa payments (STK push) - setup guide

## What customers and staff will see
1. A customer chooses **M-Pesa** at checkout and places the order.
2. The bot sends a payment prompt to their phone ("An M-Pesa payment request of KES 650 has been sent to 0712345678").
3. They enter their M-Pesa PIN. Safaricom tells the bot the result.
4. The bot records the payment in the customer's account, thanks them with the M-Pesa receipt, and tells the staff.
5. If they cancel, enter a wrong PIN or have too little money, the bot says why and tells them to reply **PAY** to try again
   (or **PAY 0712345678** to use a different number). Staff can also send the prompt with **!pay 12**.

Safety nets: a payment is recorded only once even if Safaricom reports it twice; a manual `!mpesa` entry with the same receipt
can never double-count; and if Safaricom's result never arrives, `php artisan mpesa:reconcile` (run every minute by the scheduler)
asks Safaricom directly.

## 1. Install
```
git add -A
git commit -m "food bot step 3: go-live tools"
Expand-Archive -Path D:\downloads\migingo-mpesa-overlay.zip -DestinationPath D:\migingo-guide -Force
composer dump-autoload
php artisan optimize:clear
php artisan migrate
php artisan test
```
`php artisan migrate` (not migrate:fresh) adds one table, `mpesa_payments`, and keeps your data.

## 2. Daraja portal (developer.safaricom.co.ke)
1. My Apps > create (or open) an app that has **M-Pesa Express (Lipa Na M-Pesa Online) sandbox** enabled.
2. Copy the app's **Consumer Key** and **Consumer Secret**.
3. Open APIs > M-Pesa Express > Simulate. The page shows the sandbox **Business Shortcode** (normally 174379) and the
   sandbox **Passkey**. Copy both from the portal. Never paste them into chat, code or git.

## 3. .env
Make up the callback token yourself; in PowerShell this prints a 40-character one:
```
-join ((48..57) + (65..90) + (97..122) | Get-Random -Count 40 | ForEach-Object { [char]$_ })
```
```
MPESA_ENABLED=true
MPESA_ENV=sandbox
MPESA_CONSUMER_KEY=<from the portal>
MPESA_CONSUMER_SECRET=<from the portal>
MPESA_SHORTCODE=<sandbox shortcode from the portal>
MPESA_PASSKEY=<sandbox passkey from the portal>
MPESA_TRANSACTION_TYPE=CustomerPayBillOnline
MPESA_CALLBACK_TOKEN=<the random string you generated>
MPESA_CALLBACK_BASE_URL=https://<your tunnel address>
```
`MPESA_CALLBACK_BASE_URL` must be a public https address, so Safaricom can reach you: use the same tunnel as the WhatsApp
webhook (cloudflared or ngrok). The tunnel address changes every time you restart it, so update this line and run
`php artisan config:clear` when it does. You do NOT register the callback in the portal; the bot sends it with every request.

## 4. Check, then test
```
php artisan config:clear
php artisan mpesa:check --live
```
You want: `Logged in to Safaricom (sandbox).` and `No blocking problems found.`
Terminal 1 `php artisan serve`, terminal 2 your tunnel, terminal 3 `php artisan schedule:work` (runs the safety-net check every minute).
```
php artisan mpesa:test-push 0712345678 1
```
It should print `Accepted by Safaricom. CheckoutRequestID: ws_CO_...`. Sandbox behaviour varies (a real prompt may or may not
appear on your phone), so the proof that matters is the result arriving. Look at the end of the log:
```
Get-Content storage\logs\laravel.log -Tail 15
```
You should see "M-Pesa callback for a request this app did not make" with a result_code. That is your callback address working
(this test is not tied to an order, so it is only logged).

## 5. A real order
Order through the bot (or Postman), choose M-Pesa, and place it. Watch the log and send `!order 1` as staff. When the result
arrives the order shows as paid and `!balance <phone>` shows the account settled. Try cancelling the prompt on your phone too,
and then reply PAY.

## 6. When something goes wrong
| What you see | Likely cause |
|---|---|
| `Safaricom refused the consumer key and secret` | wrong key/secret, or the app is not enabled for M-Pesa Express |
| `Safaricom did not accept the payment request: ... Invalid PhoneNumber` | number is not written like 0712345678 / 254712345678 |
| Prompt accepted but no result ever arrives | tunnel is down or its address changed (update MPESA_CALLBACK_BASE_URL, config:clear); within a few minutes `mpesa:reconcile` also catches it |
| Callback reaches you but returns 404 | the token in MPESA_CALLBACK_TOKEN changed after the request was sent; send a new request |
| Payment stays "pending" | scheduler is not running: start `php artisan schedule:work`, or run `php artisan mpesa:reconcile` by hand |
| Customer says they paid but the bot did not notice | staff can record it: `!mpesa 12 <receipt code>` (safe: the same receipt is never counted twice) |

## 7. Going live (real money) later
This needs your own Safaricom steps, which I cannot see or do for you: a live paybill or till, Safaricom's Go Live approval in
the portal, and the production consumer key, secret and passkey they give you. Then set `MPESA_ENV=production`; for a till use
`MPESA_TRANSACTION_TYPE=CustomerBuyGoodsOnline` and put the till number in `MPESA_PARTY_B`. The callback address must be a
permanent https address on real hosting, not a free tunnel. Run `php artisan mpesa:check --live` before and after, and test
with KES 1 first.

## Security rules
- The passkey, consumer secret and callback token live only in .env. Never commit .env.
- The callback token is part of the address Safaricom posts to; it is the only protection that address has. Use a long random one
  and change it if it leaks.
- A request that does not match one of our own payment requests is ignored, and every payment is recorded once.
- Amounts are whole shillings (the minimum Safaricom accepts is 1).
