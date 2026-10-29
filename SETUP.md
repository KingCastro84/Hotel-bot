# Food bot overlay - install guide (made for YOUR project)

This package was built from the project you uploaded (Laravel 13, PHP 8.3, PHPUnit 12).
Run every command in PowerShell from the project folder (D:\migingo-guide).

## Step 0 - save a snapshot so you can undo anything
```
git add -A
git commit -m "snapshot before food bot overlay"
```
(To undo later: `git reset --hard HEAD` returns to this snapshot.)

## Step 1 - delete the old pieces that clash
These are replaced by the new design (menu categories + items, orders + order lines, one ledger).
```
Remove-Item app\Models\Attraction.php, app\Models\Hotel.php, app\Models\CustomerCredit.php, app\Models\menu.php -ErrorAction SilentlyContinue
Remove-Item app\Services\WhatsAppBotService.php -ErrorAction SilentlyContinue
Remove-Item database\seeders\MenuItemSeeder.php -ErrorAction SilentlyContinue
Remove-Item database\migrations\2026_10_26_091404_create_menu_items_table.php -ErrorAction SilentlyContinue
Remove-Item database\migrations\2026_10_26_091420_create_customer_credits_table.php -ErrorAction SilentlyContinue
Remove-Item database\migrations\2026_10_26_091432_create_orders_table.php -ErrorAction SilentlyContinue
Remove-Item database\migrations\2026_10_27_082114_create_attractions_table.php -ErrorAction SilentlyContinue
Remove-Item database\migrations\2026_10_27_082141_create_hotels_table.php -ErrorAction SilentlyContinue
Remove-Item database\migrations\2026_10_28_083548_create_ledger_entries_table.php -ErrorAction SilentlyContinue
Remove-Item database\migrations\2026_10_28_083720_create_orders_table.php -ErrorAction SilentlyContinue
```
Why: the old `create_menu_items` migration actually created a table called `menus`, there were two
`create_orders_table` migrations (the second one crashed every test with "orders already exists"),
and the old balance table (`customer_credits`) is replaced by the ledger.

## Step 2 - copy the overlay in
Save the zip OUTSIDE the project (for example D:\downloads), then:
```
Expand-Archive -Path D:\downloads\migingo-food-overlay.zip -DestinationPath D:\migingo-guide -Force
```
This adds or replaces: app\, config\restaurant.php, config\services.php, database\, routes\api.php,
routes\web.php and tests\. It does NOT touch .env, vendor, or your database file.

## Step 3 - add these lines to .env
(WHATSAPP_TOKEN, WHATSAPP_SEND_ENABLED=false and WHATSAPP_VERIFY_SIGNATURE=false are already there; keep them.)
```
WHATSAPP_PHONE_ID=1412812195246859
RESTAURANT_NAME="Migingo Dining"
RESTAURANT_TIMEZONE=Africa/Nairobi
RESTAURANT_DELIVERY_FEE=150
RESTAURANT_MIN_ORDER=300
RESTAURANT_SUPPORT_PHONE="+254 700 000 000"
RESTAURANT_MPESA_TILL=
RESTAURANT_ETA_DELIVERY=45
RESTAURANT_ETA_PICKUP=20
```
Verify token: the code now reads WHATSAPP_VERIFY_TOKEN and falls back to your META_WA_VERIFY_TOKEN.
It must equal what is typed in the Meta dashboard. The old insecure default is gone.
The old code showed an M-Pesa till "543210". If that is your real till, put it in RESTAURANT_MPESA_TILL; otherwise leave it empty.

## Step 4 - refresh and test
```
composer dump-autoload
php artisan optimize:clear
php artisan test
```
Expected test files: Ledger, Recommendation, Conversation, Webhook, BroadcastNewMeal, plus Laravel's two example tests.

## Step 5 - rebuild your development database
Wipes the local dev database and loads the menu (this is development data only):
```
php artisan migrate:fresh --seed
```

## Step 6 - try a conversation in Postman (no Meta needed)
POST http://127.0.0.1:8000/api/whatsapp/webhook
```json
{"entry":[{"changes":[{"value":{
  "contacts":[{"profile":{"name":"Amina"}}],
  "messages":[{"from":"254700111222","id":"wamid.T1","type":"text","text":{"body":"hi"}}]
}}]}]}
```
Change `body`, and give every request a NEW `id` (the same id is treated as a duplicate).
Try: hi, 1, 1, 1, 2, cart, checkout, 2, 1, 1.

## Meta callback URL
The webhook is now ONLY at /api/whatsapp/webhook. The old duplicate at /whatsapp/webhook (in routes/web.php)
was removed because it fails Laravel's CSRF check. If your Meta dashboard points at /whatsapp/webhook, change it.

## New command
`php artisan whatsapp:broadcast-new-meal --dry-run` shows who would be told about the meal marked is_new.
It only messages customers who wrote in the last 24 hours and have not opted out (WhatsApp's rule for
free-form messages). Reaching everyone needs approved message templates, a later phase.

## Money rules (do not break these)
- All amounts are whole Kenya shillings stored as integers.
- Balance = sum of ledger entries. Positive: customer owes the restaurant. Negative: the restaurant owes the customer.
- Ledger entries are never edited or deleted. Mistakes are fixed with an adjustment entry.
- M-Pesa orders are charged to the ledger when placed, but payment is NOT recorded until it is confirmed.
