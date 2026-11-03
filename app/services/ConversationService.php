<?php

namespace App\Services;

use App\Exceptions\MpesaException;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\WhatsAppUser;
use App\Support\Money;
use App\Support\Phone;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The food-ordering conversation. Takes what the customer typed and returns
 * the reply, moving the customer between states and keeping their cart.
 *
 * Numbered lists are stored in state_data when shown, so "2" always means the
 * item the customer actually saw as number 2, even if the menu changes meanwhile.
 */
class ConversationService
{
    public const STATE_MAIN_MENU   = 'MAIN_MENU';
    public const STATE_CATEGORIES  = 'BROWSING_CATEGORIES';
    public const STATE_ITEM_LIST   = 'ITEM_LIST';
    public const STATE_QUANTITY    = 'QUANTITY';
    public const STATE_CART        = 'CART';
    public const STATE_REMOVE_ITEM = 'REMOVE_ITEM';
    public const STATE_FULFILLMENT = 'CHECKOUT_FULFILLMENT';
    public const STATE_ADDRESS     = 'CHECKOUT_ADDRESS';
    public const STATE_PAYMENT     = 'CHECKOUT_PAYMENT';
    public const STATE_CONFIRM     = 'CHECKOUT_CONFIRM';
    public const STATE_ACCOUNT     = 'ACCOUNT';

    private const GREETINGS = ['menu', 'hi', 'hello', 'hey', 'start', '0'];

    private const CHECKOUT_STATES = [
        self::STATE_FULFILLMENT,
        self::STATE_ADDRESS,
        self::STATE_PAYMENT,
        self::STATE_CONFIRM,
    ];

    private const MAX_LIST = 20;

    private const ACTIVE_STATUSES = [
        Order::STATUS_PLACED,
        Order::STATUS_CONFIRMED,
        Order::STATUS_PREPARING,
        Order::STATUS_READY,
        Order::STATUS_OUT_FOR_DELIVERY,
    ];

    private const STATUS_LABELS = [
        Order::STATUS_PLACED           => 'received',
        Order::STATUS_CONFIRMED        => 'confirmed',
        Order::STATUS_PREPARING        => 'being prepared',
        Order::STATUS_READY            => 'ready',
        Order::STATUS_OUT_FOR_DELIVERY => 'on the way',
        Order::STATUS_COMPLETED        => 'completed',
        Order::STATUS_CANCELLED        => 'cancelled',
    ];

    public function __construct(
        private LedgerService $ledger,
        private RecommendationService $recommender,
        private CartService $cart,
        private StaffNotifier $staffNotifier,
        private MpesaPayments $mpesa,
    ) {
    }

    /* ================================================================== */
    /* Entry point                                                         */
    /* ================================================================== */

    public function handle(WhatsAppUser $user, string $rawInput): string
    {
        $raw   = trim($rawInput);
        $input = $this->normalize($raw);

        if ($input === '' || in_array($input, self::GREETINGS, true)) {
            return $this->showMainMenu($user);
        }

        // "pay" or "pay 0712345678": ask for payment of the latest unpaid order by M-Pesa.
        if (preg_match('/^pay(?: ([0-9 ]{9,15}))?$/', $input, $payMatch)) {
            return $this->payNow($user, $payMatch[1] ?? null);
        }

        // Words that work from anywhere.
        switch ($input) {
            case 'help':
                return $this->supportText();
            case 'cart':
                return $this->showCart($user);
            case 'browse':
            case 'order':
                return $this->showCategories($user);
            case 'recommended':
            case 'recommend':
                return $this->showRecommendations($user);
            case 'account':
                return $this->showAccount($user);
            case 'reorder':
                return $this->reorderLast($user);
            case 'checkout':
                return $this->startCheckout($user);
            case 'cancel':
                return in_array($user->current_state, self::CHECKOUT_STATES, true)
                    ? $this->showCart($user)
                    : $this->showMainMenu($user);
        }

        return match ($user->current_state) {
            self::STATE_MAIN_MENU   => $this->onMainMenu($user, $input),
            self::STATE_CATEGORIES  => $this->onCategories($user, $input),
            self::STATE_ITEM_LIST   => $this->onItemList($user, $input),
            self::STATE_QUANTITY    => $this->onQuantity($user, $input),
            self::STATE_CART        => $this->onCart($user, $input),
            self::STATE_REMOVE_ITEM => $this->onRemoveItem($user, $input),
            self::STATE_FULFILLMENT => $this->onFulfillment($user, $input),
            self::STATE_ADDRESS     => $this->onAddress($user, $input, $raw),
            self::STATE_PAYMENT     => $this->onPayment($user, $input),
            self::STATE_CONFIRM     => $this->onConfirm($user, $input),
            self::STATE_ACCOUNT     => $this->onAccount($user, $input),
            default                 => $this->showMainMenu($user),
        };
    }

    /* ================================================================== */
    /* Main menu                                                           */
    /* ================================================================== */

    public function showMainMenu(WhatsAppUser $user): string
    {
        $this->go($user, self::STATE_MAIN_MENU);

        $name       = $user->name ?: 'there';
        $restaurant = config('restaurant.name');

        $lines = [
            $user->last_order_at
                ? "Welcome back, {$name}! This is *{$restaurant}*."
                : "Hello {$name}! Welcome to *{$restaurant}*.",
            '',
        ];

        $notes = [];

        if ($active = $this->activeOrder($user)) {
            $notes[] = "Your order {$active->reference} is " . (self::STATUS_LABELS[$active->status] ?? $active->status) . '.';
        }

        $cart  = $this->cart->current($user);
        $count = $this->cart->itemCount($cart);
        if ($count > 0) {
            $notes[] = "You have {$count} item(s) in your cart (" . Money::format((int) $cart->subtotal) . '). Reply CART to view it.';
        }

        $balance = $this->ledger->balance($user);
        if ($balance > 0) {
            $notes[] = 'Reminder: you have an outstanding balance of ' . Money::format($balance) . '. Reply ACCOUNT for details.';
        } elseif ($balance < 0) {
            $notes[] = 'You have a credit of ' . Money::format(abs($balance)) . ' with us.';
        }

        $last        = $this->lastOrder($user);
        $lastSummary = $last ? $this->summarise($last) : '';
        if ($lastSummary !== '') {
            $notes[] = "Your last order: {$lastSummary}. Reply 5 to order it again.";
        }

        if ($pick = $this->recommender->forCustomer($user, 1)->first()) {
            $notes[] = "Recommended for you: {$pick['item']->name} - " . Money::format((int) $pick['item']->price) . " ({$pick['reason']})";
        }

        if ($notes) {
            array_push($lines, ...$notes);
            $lines[] = '';
        }

        array_push(
            $lines,
            'Please choose an option by replying with the number:',
            '1. Browse the menu',
            '2. Recommended for you',
            '3. My cart',
            '4. My account and orders',
            '5. Order my last order again',
            '6. Help and support',
            '',
            'You can also type a food name, for example "burger".'
        );

        return $this->lines($lines);
    }

    private function onMainMenu(WhatsAppUser $user, string $input): string
    {
        return match ($input) {
            '1'     => $this->showCategories($user),
            '2'     => $this->showRecommendations($user),
            '3'     => $this->showCart($user),
            '4'     => $this->showAccount($user),
            '5'     => $this->reorderLast($user),
            '6'     => $this->supportText(),
            default => $this->searchMenu(
                $user,
                $input,
                fn () => 'Option not recognized. Reply with a number from 1 to 6, or type a food name.'
            ),
        };
    }

    private function supportText(): string
    {
        $lines = ['*Help and support*', ''];

        $phone = config('restaurant.support_phone');
        $lines[] = $phone
            ? 'Call or message us on ' . $phone . '.'
            : 'Send us a message and our team will get back to you.';

        array_push(
            $lines,
            '',
            'Handy words you can type any time:',
            'BROWSE - see the menu',
            'CART - view your cart',
            'ACCOUNT - your balance and orders',
            'REORDER - repeat your last order',
            'PAY - pay your latest unpaid order by M-Pesa',
            'MENU - back to the main menu'
        );

        return $this->lines($lines);
    }

    /* ================================================================== */
    /* Browsing                                                            */
    /* ================================================================== */

    private function showCategories(WhatsAppUser $user): string
    {
        $categories = MenuCategory::active()
            ->whereHas('items', fn ($q) => $q->where('is_available', true))
            ->get();

        if ($categories->isEmpty()) {
            $this->go($user, self::STATE_MAIN_MENU);

            return "Our menu is not available right now. Please check back soon.\n\nReply MENU for the main menu.";
        }

        $this->go($user, self::STATE_CATEGORIES, ['ids' => $categories->pluck('id')->all()]);

        $lines = ['*' . config('restaurant.name') . ' - Menu*', '', 'Choose a category:'];

        foreach ($categories->values() as $index => $category) {
            $lines[] = ($index + 1) . ". {$category->name}";
        }

        array_push($lines, '', 'Reply with a number, CART to view your cart, or 0 for the main menu.');

        return $this->lines($lines);
    }

    private function onCategories(WhatsAppUser $user, string $input): string
    {
        if (ctype_digit($input)) {
            $id = $this->pickNumber($input, $this->data($user)['ids'] ?? []);

            if ($id === null) {
                return "That number is not on the list.\n\n" . $this->showCategories($user);
            }

            $category = MenuCategory::find($id);
            $items    = MenuItem::available()
                ->where('menu_category_id', $id)
                ->orderBy('sort_order')->orderBy('id')
                ->get();

            if (! $category || $items->isEmpty()) {
                return "Sorry, nothing is available in that category right now.\n\n" . $this->showCategories($user);
            }

            return $this->presentItemList($user, $category->name, $items->map(fn ($i) => ['item' => $i, 'note' => null]));
        }

        return $this->searchMenu($user, $input, fn () => $this->showCategories($user));
    }

    /**
     * Show a numbered list of items and remember what each number means.
     *
     * @param Collection<int, array{item: MenuItem, note: ?string}> $rows
     */
    private function presentItemList(WhatsAppUser $user, string $title, Collection $rows, string $prefix = ''): string
    {
        $rows  = $rows->take(self::MAX_LIST)->values();
        $ids   = [];
        $notes = [];
        $lines = ["*{$title}*", ''];

        foreach ($rows as $index => $row) {
            /** @var MenuItem $item */
            $item  = $row['item'];
            $ids[] = $item->id;
            $line  = ($index + 1) . ". {$item->name} - " . Money::format((int) $item->price) . ($item->is_new ? ' [NEW]' : '');

            if (! empty($row['note'])) {
                $line .= " ({$row['note']})";
                $notes[$item->id] = $row['note'];
            }

            $lines[] = $line;
        }

        array_push($lines, '', 'Reply with a number to choose an item, CART to view your cart, BROWSE for all categories, or 0 for the main menu.');

        $this->go($user, self::STATE_ITEM_LIST, ['title' => $title, 'ids' => $ids, 'notes' => $notes]);

        return $prefix . $this->lines($lines);
    }

    /** Rebuild the list the customer was looking at (used after a wrong entry). */
    private function renderStoredList(WhatsAppUser $user, string $prefix): string
    {
        $data  = $this->data($user);
        $items = MenuItem::available()->whereIn('id', $data['ids'] ?? [])->get()->keyBy('id');
        $rows  = collect();

        foreach ($data['ids'] ?? [] as $id) {
            if ($items->has($id)) {
                $rows->push(['item' => $items[$id], 'note' => $data['notes'][$id] ?? null]);
            }
        }

        if ($rows->isEmpty()) {
            return $prefix . $this->showCategories($user);
        }

        return $this->presentItemList($user, $data['title'] ?? 'Menu', $rows, $prefix);
    }

    private function onItemList(WhatsAppUser $user, string $input): string
    {
        if (ctype_digit($input)) {
            $id = $this->pickNumber($input, $this->data($user)['ids'] ?? []);

            if ($id === null) {
                return $this->renderStoredList($user, "That number is not on the list.\n\n");
            }

            $item = MenuItem::available()->find($id);

            if (! $item) {
                return $this->renderStoredList($user, "Sorry, that item is no longer available.\n\n");
            }

            return $this->itemDetail($user, $item);
        }

        return $this->searchMenu($user, $input, fn () => $this->renderStoredList($user, "I did not understand that.\n\n"));
    }

    /** Typing a food name finds it. $fallback runs when the text is too short or not food. */
    private function searchMenu(WhatsAppUser $user, string $input, callable $fallback): string
    {
        $term = trim(str_replace('_', '', $input));

        if (ctype_digit($term) || mb_strlen($term) < 3) {
            return $fallback();
        }

        $matches = MenuItem::available()
            ->where('name', 'like', "%{$term}%")
            ->orderBy('sort_order')->orderBy('id')
            ->limit(self::MAX_LIST)
            ->get();

        if ($matches->isEmpty()) {
            return "I could not find \"{$term}\" on our menu.\n\nReply BROWSE to see the full menu.";
        }

        if ($matches->count() === 1) {
            return $this->itemDetail($user, $matches->first());
        }

        return $this->presentItemList($user, "Matches for \"{$term}\"", $matches->map(fn ($i) => ['item' => $i, 'note' => null]));
    }

    private function itemDetail(WhatsAppUser $user, MenuItem $item): string
    {
        $this->go($user, self::STATE_QUANTITY, ['item_id' => $item->id]);

        $lines = ["*{$item->name}*"];

        if ($item->description) {
            $lines[] = $item->description;
        }

        array_push(
            $lines,
            '',
            'Price: ' . Money::format((int) $item->price),
            '',
            'How many would you like? Reply with a number from 1 to ' . CartService::MAX_QUANTITY . ', or 0 to cancel.'
        );

        return $this->lines($lines);
    }

    private function onQuantity(WhatsAppUser $user, string $input): string
    {
        $item = MenuItem::available()->find($this->data($user)['item_id'] ?? 0);

        if (! $item) {
            return "Sorry, that item is no longer available.\n\n" . $this->showCategories($user);
        }

        if (! ctype_digit($input) || (int) $input < 1) {
            return 'Please reply with a number of portions, for example 1 or 2. Reply 0 to cancel.';
        }

        $quantity = (int) $input;

        if ($quantity > CartService::MAX_QUANTITY) {
            return 'The most you can add at once is ' . CartService::MAX_QUANTITY . '. For bigger orders please contact us. Reply with a smaller number, or 0 to cancel.';
        }

        $order  = $this->cart->add($user, $item, $quantity);
        $added  = "Added {$quantity} x {$item->name} to your cart.\n";
        $upsell = $this->recommender->upsell($user, $this->cart->itemIds($order), 2);

        if ($upsell->isEmpty()) {
            return $this->showCart($user, $added . "\n");
        }

        return $this->presentItemList(
            $user,
            'Goes well with your order',
            $upsell->map(fn ($row) => ['item' => $row['item'], 'note' => $row['reason']]),
            $added . 'Cart total: ' . Money::format((int) $order->subtotal) . "\n\n"
        );
    }

    private function showRecommendations(WhatsAppUser $user): string
    {
        $picks = $this->recommender->forCustomer($user, 3, $this->cart->itemIds($this->cart->current($user)));

        if ($picks->isEmpty()) {
            return "I have no recommendations right now.\n\nReply BROWSE to see the menu.";
        }

        return $this->presentItemList(
            $user,
            'Recommended for you',
            $picks->map(fn ($row) => ['item' => $row['item'], 'note' => $row['reason']])
        );
    }

    /* ================================================================== */
    /* Cart                                                                */
    /* ================================================================== */

    private function showCart(WhatsAppUser $user, string $prefix = ''): string
    {
        $order = $this->cart->current($user);

        if (! $order || $this->cart->itemCount($order) === 0) {
            $this->go($user, self::STATE_MAIN_MENU);

            return $prefix . "Your cart is empty.\n\nReply BROWSE to see the menu, or 2 for recommendations.";
        }

        $lines   = $order->items()->orderBy('id')->get();
        $text    = ['*Your cart*', ''];

        foreach ($lines as $index => $line) {
            $text[] = ($index + 1) . ". {$line->quantity} x {$line->name} - " . Money::format((int) $line->line_total);
        }

        array_push(
            $text,
            '',
            'Subtotal: ' . Money::format((int) $order->subtotal),
            '(Delivery fee, if any, is added at checkout.)',
            '',
            '1. Checkout',
            '2. Add more items',
            '3. Remove an item',
            '4. Clear my cart',
            '0. Main menu'
        );

        $this->go($user, self::STATE_CART, ['line_ids' => $lines->pluck('id')->all()]);

        return $prefix . $this->lines($text);
    }

    private function onCart(WhatsAppUser $user, string $input): string
    {
        switch ($input) {
            case '1':
                return $this->startCheckout($user);

            case '2':
                return $this->showCategories($user);

            case '3':
                $this->go($user, self::STATE_REMOVE_ITEM, ['line_ids' => $this->data($user)['line_ids'] ?? []]);

                return 'Which item should I remove? Reply with its number from your cart, or CART to go back.';

            case '4':
                $this->cart->clear($user);
                $this->go($user, self::STATE_MAIN_MENU);

                return "Your cart has been cleared.\n\nReply BROWSE to see the menu.";
        }

        return $this->showCart($user, "Please reply with 1, 2, 3 or 4.\n\n");
    }

    private function onRemoveItem(WhatsAppUser $user, string $input): string
    {
        $order  = $this->cart->current($user);
        $lineId = $this->pickNumber($input, $this->data($user)['line_ids'] ?? []);

        if (! $order || $lineId === null) {
            return 'Please reply with the number of the item to remove, or CART to go back.';
        }

        $name = $order->items()->whereKey($lineId)->value('name') ?? 'Item';
        $this->cart->removeLine($order, (int) $lineId);

        return $this->showCart($user, "Removed {$name}.\n\n");
    }

    /* ================================================================== */
    /* Checkout                                                            */
    /* ================================================================== */

    private function startCheckout(WhatsAppUser $user): string
    {
        $order = $this->cart->current($user);

        if (! $order || $this->cart->itemCount($order) === 0) {
            return $this->showCart($user);
        }

        $minimum = (int) config('restaurant.min_order');

        if ($minimum > 0 && (int) $order->subtotal < $minimum) {
            return $this->showCart($user, 'The minimum order is ' . Money::format($minimum) . ". Please add more items.\n\n");
        }

        $this->go($user, self::STATE_FULFILLMENT);

        return $this->lines([
            '*Checkout*',
            '',
            'How would you like to receive your order?',
            '1. Delivery (fee ' . Money::format((int) config('restaurant.delivery_fee')) . ')',
            '2. Pickup (no fee)',
            '',
            'Reply 1 or 2. Reply CANCEL to go back to your cart.',
        ]);
    }

    private function onFulfillment(WhatsAppUser $user, string $input): string
    {
        $order = $this->cart->current($user);

        if (! $order || $this->cart->itemCount($order) === 0) {
            return $this->showCart($user);
        }

        if ($input === '1') {
            $order->update(['fulfillment' => 'delivery']);
            $order->recalculateTotals();

            return $this->askAddress($user);
        }

        if ($input === '2') {
            $order->update(['fulfillment' => 'pickup', 'delivery_address' => null]);
            $order->recalculateTotals();

            return $this->askPayment($user, $order);
        }

        return 'Please reply 1 for delivery or 2 for pickup. Reply CANCEL to go back to your cart.';
    }

    private function askAddress(WhatsAppUser $user): string
    {
        if ($saved = $user->default_address) {
            $this->go($user, self::STATE_ADDRESS, ['has_saved' => true]);

            return $this->lines([
                '*Delivery address*',
                '',
                "1. Use my saved address: {$saved}",
                '2. Enter a different address',
                '',
                'Reply 1 or 2, or type the new address.',
            ]);
        }

        $this->go($user, self::STATE_ADDRESS, ['has_saved' => false]);

        return $this->lines([
            '*Delivery address*',
            '',
            'Please type your delivery address (street, building and a nearby landmark).',
        ]);
    }

    private function onAddress(WhatsAppUser $user, string $input, string $raw): string
    {
        $order    = $this->cart->current($user);
        $hasSaved = (bool) ($this->data($user)['has_saved'] ?? false);

        if (! $order) {
            return $this->showCart($user);
        }

        if ($hasSaved && $input === '1') {
            $address = $user->default_address;
        } elseif ($hasSaved && $input === '2') {
            $this->go($user, self::STATE_ADDRESS, ['has_saved' => false]);

            return 'Please type your delivery address (street, building and a nearby landmark).';
        } elseif (mb_strlen($raw) >= 5 && ! ctype_digit($input)) {
            $address = mb_substr($raw, 0, 255);
        } else {
            return 'That address looks too short. Please type your street, building and a nearby landmark.';
        }

        $order->update(['delivery_address' => $address]);
        $user->update(['default_address' => $address]);

        return $this->askPayment($user, $order);
    }

    /** @return array<string, string> payment key => label */
    private function paymentOptions(WhatsAppUser $user, Order $order): array
    {
        $options = [
            'cash'  => $order->fulfillment === 'delivery' ? 'Cash on delivery' : 'Cash at pickup',
            'mpesa' => 'M-Pesa',
        ];

        if ($this->ledger->canUseAccount($user, (int) $order->total)) {
            $options['account'] = 'Put it on my account';
        }

        return $options;
    }

    private function askPayment(WhatsAppUser $user, Order $order): string
    {
        $options = $this->paymentOptions($user, $order);

        $this->go($user, self::STATE_PAYMENT, ['options' => array_keys($options)]);

        $lines = ['*How would you like to pay?*', ''];
        $number = 1;

        foreach ($options as $label) {
            $lines[] = $number++ . ". {$label}";
        }

        array_push($lines, '', 'Reply with a number. Reply CANCEL to go back to your cart.');

        return $this->lines($lines);
    }

    private function onPayment(WhatsAppUser $user, string $input): string
    {
        $order = $this->cart->current($user);

        if (! $order) {
            return $this->showCart($user);
        }

        $key = $this->pickNumber($input, $this->data($user)['options'] ?? []);

        if ($key === null) {
            return $this->askPayment($user, $order);
        }

        $order->update(['payment_method' => $key]);

        return $this->showConfirm($user, $order->fresh());
    }

    private function showConfirm(WhatsAppUser $user, Order $order): string
    {
        $this->go($user, self::STATE_CONFIRM);

        $lines = ['*Please confirm your order*', ''];

        foreach ($order->items()->orderBy('id')->get() as $line) {
            $lines[] = "{$line->quantity} x {$line->name} - " . Money::format((int) $line->line_total);
        }

        $lines[] = '';
        $lines[] = 'Subtotal: ' . Money::format((int) $order->subtotal);

        if ((int) $order->delivery_fee > 0) {
            $lines[] = 'Delivery fee: ' . Money::format((int) $order->delivery_fee);
        }

        $lines[] = 'Total: ' . Money::format((int) $order->total);
        $lines[] = '';
        $lines[] = $order->fulfillment === 'delivery'
            ? "Delivery to: {$order->delivery_address}"
            : 'Pickup: you will collect your order at the restaurant';
        $lines[] = 'Payment: ' . ($this->paymentOptions($user, $order)[$order->payment_method] ?? ucfirst((string) $order->payment_method));

        $balance      = $this->ledger->balance($user);
        $balanceAfter = $balance + (int) $order->total;

        if ($order->payment_method === 'account') {
            $lines[] = 'This will be charged to your account. Balance after this order: ' . $this->balanceWords($balanceAfter) . '.';
        } else {
            $creditApplied = min(max(0, -$balance), (int) $order->total);

            if ($creditApplied > 0) {
                $lines[] = 'Account credit applied: ' . Money::format($creditApplied);
            }

            $toPay = $this->amountToPay($balanceAfter, (int) $order->total);

            $lines[] = $toPay > 0 ? 'To pay: ' . Money::format($toPay) : 'Nothing to pay now. Your account credit covers this order.';

            if ($balance > 0) {
                $lines[] = 'Note: you also have an earlier balance of ' . Money::format($balance) . ' outstanding.';
            }
        }

        array_push(
            $lines,
            '',
            '1. Place my order',
            '2. Change my order',
            '',
            'Reply CANCEL at any time to go back to your cart.'
        );

        return $this->lines($lines);
    }

    private function onConfirm(WhatsAppUser $user, string $input): string
    {
        if ($input === '1') {
            return $this->placeOrder($user);
        }

        if ($input === '2') {
            return $this->showCart($user);
        }

        return 'Reply 1 to place your order or 2 to change it. Reply CANCEL to go back to your cart.';
    }

    private function placeOrder(WhatsAppUser $user): string
    {
        $order = $this->cart->current($user);

        if (! $order || $this->cart->itemCount($order) === 0) {
            return $this->showCart($user);
        }

        if (! $order->fulfillment || ! $order->payment_method) {
            return $this->startCheckout($user);
        }

        $unavailable = $order->items()->get()
            ->filter(fn ($line) => $line->menu_item_id === null
                || ! MenuItem::available()->whereKey($line->menu_item_id)->exists())
            ->pluck('name')
            ->all();

        if ($unavailable) {
            return $this->showCart(
                $user,
                'Sorry, these items are no longer available: ' . implode(', ', $unavailable) . ". Please remove them from your cart.\n\n"
            );
        }

        $order->recalculateTotals();
        $order = $order->fresh();

        if ($order->payment_method === 'account' && ! $this->ledger->canUseAccount($user, (int) $order->total)) {
            return "Sorry, this order is above your account limit. Please choose another way to pay.\n\n" . $this->askPayment($user, $order);
        }

        $balanceAfter = $this->ledger->balance($user) + (int) $order->total;
        $toPay        = $this->amountToPay($balanceAfter, (int) $order->total);

        DB::transaction(function () use ($order, $user) {
            $order->update(['status' => Order::STATUS_PLACED, 'placed_at' => now()]);
            $this->ledger->chargeOrder($order->fresh());
            $user->update(['last_order_at' => now()]);
        });

        $this->go($user, self::STATE_MAIN_MENU);

        $this->staffNotifier->newOrder($order->fresh(['items', 'user']));

        $order     = $order->fresh();
        $mpesaNote = ($order->payment_method === 'mpesa' && $toPay > 0)
            ? $this->requestMpesa($order, $toPay)
            : null;

        return $this->placedText($order, $toPay, $mpesaNote);
    }

    private function placedText(Order $order, int $toPay, ?string $mpesaNote = null): string
    {
        $delivery = $order->fulfillment === 'delivery';
        $minutes  = (int) config($delivery ? 'restaurant.eta_delivery_minutes' : 'restaurant.eta_pickup_minutes');

        $lines = [
            '*Order placed!*',
            "Reference: {$order->reference}",
            'Total: ' . Money::format((int) $order->total),
            '',
            $delivery ? "We will deliver to: {$order->delivery_address}" : 'Please collect your order at the restaurant.',
            "Estimated time: about {$minutes} minutes.",
            '',
        ];

        if ($order->payment_method === 'account') {
            $lines[] = 'The amount has been added to your account.';
        } elseif ($toPay === 0) {
            $lines[] = 'Nothing to pay. Your account credit covers this order.';
        } elseif ($order->payment_method === 'mpesa' && $mpesaNote !== null) {
            $lines[] = $mpesaNote;
        } elseif ($order->payment_method === 'mpesa') {
            $till = config('restaurant.mpesa_till');

            $lines[] = $till
                ? 'Please pay ' . Money::format($toPay) . " by M-Pesa to {$till}, using {$order->reference} as the reference. We will confirm your payment shortly."
                : 'We will send you the M-Pesa payment details shortly. Amount to pay: ' . Money::format($toPay) . '.';
        } else {
            $lines[] = 'Please pay ' . Money::format($toPay) . ($delivery ? ' in cash on delivery.' : ' in cash at pickup.');
        }

        array_push($lines, '', 'Reply MENU any time to order again or check your account.');

        return $this->lines($lines);
    }

    /* ================================================================== */
    /* M-Pesa                                                              */
    /* ================================================================== */

    /**
     * Send the payment prompt. Returns the sentence to show the customer,
     * or null when online M-Pesa is switched off (the caller then explains how to pay).
     */
    private function requestMpesa(Order $order, int $amount, ?string $phone = null): ?string
    {
        if (! $this->mpesa->enabled()) {
            return null;
        }

        try {
            $payment = $this->mpesa->request($order, $amount, $phone);
        } catch (DomainException $e) {
            return $e->getMessage();
        } catch (MpesaException $e) {
            Log::warning('M-Pesa request failed: ' . $e->getMessage());

            return 'We could not send the M-Pesa request right now. Reply PAY to try again in a minute.';
        }

        return 'An M-Pesa payment request of ' . Money::format($amount) . ' has been sent to ' . Phone::local($payment->phone)
            . '. Enter your M-Pesa PIN on your phone to pay. If you do not see it, reply PAY to try again, or PAY 07xxxxxxxx to use a different number.';
    }

    private function payNow(WhatsAppUser $user, ?string $phone): string
    {
        if (! $this->mpesa->enabled()) {
            return 'Online M-Pesa payments are not switched on yet. Please pay in cash, or ask the restaurant staff.';
        }

        $balance = $this->ledger->balance($user);

        $unpaid = Order::where('whats_app_user_id', $user->id)
            ->whereIn('status', Order::COUNTED_STATUSES)
            ->latest('id')
            ->limit(5)
            ->get()
            ->first(fn (Order $order) => (int) $order->total - $order->amountPaid() > 0);

        if (! $unpaid) {
            return "You have no unpaid orders right now.\n\nReply BROWSE to see the menu.";
        }

        // Existing credit on the account already covers part of an order, so never ask for more than is owed.
        $due = min((int) $unpaid->total - $unpaid->amountPaid(), max(0, $balance));

        if ($due < 1) {
            return "Nothing to pay for {$unpaid->reference}. Your account credit covers it.";
        }

        return "*{$unpaid->reference}*\n" . $this->requestMpesa($unpaid, $due, $phone);
    }

    /* ================================================================== */
    /* Account, history and reorder                                        */
    /* ================================================================== */

    private function showAccount(WhatsAppUser $user): string
    {
        $this->go($user, self::STATE_ACCOUNT);

        $lines = ['*Your account*', '', $this->ledger->describe($this->ledger->balance($user))];

        $recent = $this->ledger->statement($user, 3);

        if ($recent->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Latest activity:';
            foreach ($recent as $row) {
                $lines[] = $this->statementLine($row);
            }
        }

        array_push(
            $lines,
            '',
            '1. Full statement',
            '2. My recent orders',
            '',
            'Reply REORDER to order your last order again, or 0 for the main menu.'
        );

        return $this->lines($lines);
    }

    private function onAccount(WhatsAppUser $user, string $input): string
    {
        if ($input === '1') {
            $rows = $this->ledger->statement($user, 10);

            if ($rows->isEmpty()) {
                return "There is no activity on your account yet.\n\nReply 0 for the main menu.";
            }

            $lines = ['*Your statement (latest 10)*', ''];
            foreach ($rows as $row) {
                $lines[] = $this->statementLine($row);
            }
            array_push($lines, '', 'A negative balance means you have credit with us.', 'Reply 0 for the main menu.');

            return $this->lines($lines);
        }

        if ($input === '2') {
            $orders = Order::where('whats_app_user_id', $user->id)
                ->where('status', '!=', Order::STATUS_DRAFT)
                ->latest('id')->limit(5)->get();

            if ($orders->isEmpty()) {
                return "You have not placed any orders yet.\n\nReply BROWSE to see the menu.";
            }

            $lines = ['*Your recent orders*', ''];
            foreach ($orders as $order) {
                $lines[] = "{$order->reference} - " . $this->orderDate($order) . ' - ' . Money::format((int) $order->total)
                    . ' - ' . (self::STATUS_LABELS[$order->status] ?? $order->status);
            }
            array_push($lines, '', 'Reply REORDER to order your last order again, or 0 for the main menu.');

            return $this->lines($lines);
        }

        return $this->showAccount($user);
    }

    private function statementLine(array $row): string
    {
        $entry  = $row['entry'];
        $date   = $entry->created_at->timezone(config('restaurant.timezone'))->format('j M');
        $amount = $entry->amount > 0 ? '+' . Money::format($entry->amount) : Money::format($entry->amount);

        return "{$date} - {$entry->description}: {$amount} (balance " . Money::format($row['balance_after']) . ')';
    }

    private function reorderLast(WhatsAppUser $user): string
    {
        $last = $this->lastOrder($user);

        if (! $last) {
            return "You have no previous orders yet.\n\nReply BROWSE to see the menu.";
        }

        $added       = [];
        $unavailable = [];

        foreach ($last->items as $line) {
            $item = $line->menu_item_id ? MenuItem::available()->find($line->menu_item_id) : null;

            if ($item) {
                $this->cart->add($user, $item, (int) $line->quantity);
                $added[] = "{$line->quantity} x {$line->name}";
            } else {
                $unavailable[] = $line->name;
            }
        }

        if (empty($added)) {
            return "Sorry, none of the items from your last order are available today.\n\nReply BROWSE to see the menu.";
        }

        $prefix = "Added from your last order ({$last->reference}): " . implode(', ', $added) . ".\n";

        if ($unavailable) {
            $prefix .= 'Not available today: ' . implode(', ', $unavailable) . ".\n";
        }

        return $this->showCart($user, $prefix . "\n");
    }

    /* ================================================================== */
    /* Helpers                                                             */
    /* ================================================================== */

    private function lastOrder(WhatsAppUser $user): ?Order
    {
        return Order::with('items')
            ->where('whats_app_user_id', $user->id)
            ->whereIn('status', Order::COUNTED_STATUSES)
            ->latest('id')
            ->first();
    }

    private function activeOrder(WhatsAppUser $user): ?Order
    {
        return Order::where('whats_app_user_id', $user->id)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->latest('id')
            ->first();
    }

    private function summarise(Order $order): string
    {
        $items = $order->items;
        $text  = $items->take(3)->map(fn ($line) => "{$line->quantity} x {$line->name}")->implode(', ');

        return $items->count() > 3 ? $text . ' and more' : $text;
    }

    private function orderDate(Order $order): string
    {
        $when = $order->placed_at ?? $order->created_at;

        return $when->timezone(config('restaurant.timezone'))->format('j M');
    }

    /** What the customer pays now: the order total, reduced by any credit they hold. */
    private function amountToPay(int $balanceAfter, int $orderTotal): int
    {
        return max(0, min($orderTotal, $balanceAfter));
    }

    private function balanceWords(int $balance): string
    {
        if ($balance > 0) {
            return Money::format($balance) . ' owed';
        }

        if ($balance < 0) {
            return Money::format(abs($balance)) . ' credit';
        }

        return 'settled';
    }

    private function data(WhatsAppUser $user): array
    {
        return $user->state_data ?? [];
    }

    private function go(WhatsAppUser $user, string $state, array $data = []): void
    {
        $user->update([
            'current_state' => $state,
            'state_data'    => $data ?: null,
        ]);
    }

    /** Returns the stored value for a typed number ("1" is the first), or null if invalid. */
    private function pickNumber(string $input, array $list): mixed
    {
        if (! ctype_digit($input)) {
            return null;
        }

        $number = (int) $input;
        $list   = array_values($list);

        return ($number >= 1 && $number <= count($list)) ? $list[$number - 1] : null;
    }

    private function normalize(string $raw): string
    {
        $clean = mb_strtolower(trim($raw));
        $clean = preg_replace('/[^\p{L}\p{N}\s_]/u', '', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    private function lines(array $lines): string
    {
        return implode("\n", $lines);
    }
}
