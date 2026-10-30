# Connect the bot to real WhatsApp (test number)

Run commands in PowerShell from D:\migingo-guide. Do the steps IN ORDER and stop at the first one that fails:
each step proves one thing, so a failure tells you exactly where the problem is.

## What is new in this package
- `php artisan whatsapp:check` - checks your settings. Add `--live` to ask Meta whether your token and phone number id work.
- `php artisan whatsapp:send-test 0712345678 [--template]` - sends one message and explains Meta's error in plain English.

Install it like before:
```
git add -A
git commit -m "food bot step 2: owner console"
Expand-Archive -Path D:\downloads\migingo-golive-overlay.zip -DestinationPath D:\migingo-guide -Force
php artisan optimize:clear
php artisan test
```

## Step 1 - Meta dashboard: credentials and your own phone
1. developers.facebook.com > My Apps > your app > WhatsApp > API Setup.
2. Copy the **Phone number ID** (a long number; it is NOT the phone number) and generate/copy the **temporary access token**.
   The temporary token expires in about 24 hours; when things suddenly stop working, make a new one.
3. In the "To" box choose **Manage phone number list**, add YOUR own WhatsApp number with the country code, and type in the
   code WhatsApp sends to that number. Until this is done Meta refuses to message you (error 131030).
   The test number can only message numbers on this list.

## Step 2 - .env
```
WHATSAPP_TOKEN=<the temporary token>
WHATSAPP_PHONE_ID=<the Phone number ID>
WHATSAPP_VERIFY_TOKEN=<make up a long random string, for example 40 letters and digits>
WHATSAPP_SEND_ENABLED=true
WHATSAPP_VERIFY_SIGNATURE=false
RESTAURANT_STAFF_NUMBERS=<your own number, e.g. 254712345678>
```
Then:
```
php artisan config:clear
php artisan whatsapp:check
```
Fix anything it lists under "Problem". (Leave the signature check OFF for now; we turn it on in step 9.)

## Step 3 - prove your token and phone number id work
```
php artisan whatsapp:check --live
```
You want: `Connected to WhatsApp number ...`. If you see "Meta rejected the credentials", read the sentence under it: it
says exactly what to fix (usually an expired token or the wrong Phone number ID).

## Step 4 - prove outgoing messages work
```
php artisan whatsapp:send-test 0712345678 --template
```
(use your own number). The phone should receive Meta's "hello_world" message within seconds. If your phone shows an
option to allow or accept the business, accept it. Meta says "accepted" does not always mean "delivered": if the command
printed `Sent.` but nothing arrives, check that the number is on the recipient list (step 1) and is a WhatsApp number.

## Step 5 - start the app and a tunnel
Meta must reach your computer from the internet. Terminal 1:
```
php artisan serve
```
Terminal 2, pick ONE:
```
cloudflared tunnel --url http://localhost:8000      (no account needed)
ngrok http 8000                                      (free account and authtoken needed)
```
Copy the https address it prints (like https://something.trycloudflare.com). It changes every time you restart the
tunnel, and then you must update Meta (step 7).

## Step 6 - prove the tunnel reaches the bot
Open this in a browser, with your own values:
```
https://<your-tunnel-address>/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=<your WHATSAPP_VERIFY_TOKEN>&hub.challenge=12345
```
You must see just `12345`. If you see "Forbidden", the verify token differs from .env (did you run config:clear?).

## Step 7 - register the webhook in Meta
WhatsApp > Configuration > Webhook > Edit:
- Callback URL: `https://<your-tunnel-address>/api/whatsapp/webhook`   (note the /api)
- Verify token: exactly your WHATSAPP_VERIFY_TOKEN
Click **Verify and save**, then under webhook fields subscribe to **messages**. Without that subscription Meta never
sends you customers' messages.

## Step 8 - talk to the bot
From your own phone, message the test number: `hi`. You should get the Migingo Dining menu. Try ordering:
`1`, `1`, `1`, `2`, `checkout`, `2`, `1`, `1`. Then send `!help` (you are staff) and `!orders`.
Watch `storage\logs\laravel.log` while you test.

## Step 9 - turn on the signature check
Meta signs every message so nobody else can fake them. In Meta: App settings > Basic > copy the **App secret**.
```
WHATSAPP_APP_SECRET=<the app secret>
WHATSAPP_VERIFY_SIGNATURE=true
```
```
php artisan config:clear
php artisan whatsapp:check
```
Send `hi` again. It must still reply. If it stops replying, the secret is wrong (a wrong secret rejects real messages).

## When something goes wrong
| What you see | Likely cause |
|---|---|
| Verify and save fails | URL is missing /api, tunnel was restarted (new address), verify token differs, or you forgot config:clear |
| `Connected to...` never appears | expired token (190) or wrong Phone number ID (100) |
| Error 131030 | your number is not on the recipient list or was not confirmed with the code |
| You send "hi" and get no reply | webhook not subscribed to `messages`; sending is OFF; token expired (see laravel.log) |
| Reply arrives only sometimes | the free tunnel dropped, or `php artisan serve` is busy; restart both |
| Error 131047 | the person has not messaged the bot in the last 24 hours (WhatsApp rule); they must message first |
| Messages work, then stop after a day | the temporary token expired; a permanent token comes later |

Temporary tokens, the 5-recipient test limit and the 24-hour rule are all test-number limits. A real business number,
business verification and a permanent token are the next phase.
