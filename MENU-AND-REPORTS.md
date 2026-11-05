# Menu spreadsheet and daily report

## 1. Install
```
git add -A
git commit -m "food bot step 4: M-Pesa"
Expand-Archive -Path D:\downloads\migingo-menu-reports-overlay.zip -DestinationPath D:\migingo-guide -Force
composer dump-autoload
php artisan optimize:clear
php artisan test
```
No new database tables, so no migrate is needed.

## 2. Managing the menu in Excel
`menu-template.xlsx` (in the same download) already contains your current menu.
1. The owner edits the **Menu** sheet: change prices, add a dish on the next empty row, set `available` to `no` for a sold-out dish, set `new` to `yes` to feature a new dish.
2. Save a copy for the bot: **File > Save As > CSV UTF-8 (Comma delimited)**. Only the first sheet (Menu) is saved; keep it first.
3. Put the CSV in the project folder, for example `menu.csv`, and preview, then apply:
```
php artisan menu:import menu.csv --dry-run
php artisan menu:import menu.csv
```
The preview lists every change ("UPDATED Beef Burger: price 500 -> 550", "NEW Nyama Choma Platter (Grill) - KES 1,200") and saves nothing.

Rules worth knowing:
- Dishes are matched by category and name. Changing the spelling of a name creates a NEW dish and leaves the old one.
- Nothing is ever deleted (old orders refer to dishes). Dishes missing from the file stay as they are. Add `--prune` to mark them sold out instead.
- If any row has a mistake (a price like `450.50`, an empty name, the same dish twice, available written as `maybe`), the command lists every problem with its row number and changes NOTHING.
- Prices are whole shillings. `KES 450`, `1,200` and `450.00` are understood. Excel files saved with semicolons, accents or an "ANSI" encoding are understood too.
- To start from the live menu instead of the template: `php artisan menu:export` writes `storage/app/menu-export.csv`, which opens in Excel and imports back with no changes.
- Tags that change what the bot suggests: `breakfast`, `lunch`, `dinner` (time of day), `drink` (offered as an add-on), `vegetarian` (for customers who ask for it). Other tags are allowed but only these matter.

## 3. The daily report
Every evening the bot works out the day's numbers: orders (delivery and pickup), sales, cancelled orders, top 5 dishes, payments received by cash and M-Pesa, new customers, how much customers owe, and the three biggest debts.
```
php artisan report:daily --no-send          (just print it, to see what it looks like)
php artisan report:daily --date=2026-11-03   (any past day)
php artisan report:daily                     (send it now)
```
Where it goes:
- **Email** to `RESTAURANT_REPORT_EMAIL`. This needs real mail settings in `.env` (`MAIL_MAILER`, `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`...). While `MAIL_MAILER=log`, the email is only written to `storage/logs/laravel.log`, which is fine for testing.
- **WhatsApp** to staff, but only those who messaged the bot in the last 24 hours (WhatsApp's rule). Email is the dependable channel; WhatsApp is a bonus.

.env additions (both optional):
```
RESTAURANT_REPORT_EMAIL=owner@example.com
RESTAURANT_REPORT_TIME=21:30
```
It is sent automatically at `RESTAURANT_REPORT_TIME` (restaurant timezone) as long as the scheduler is running: `php artisan schedule:work` while developing, or one cron job on a real server. The same scheduler also runs the M-Pesa safety-net check every minute.
