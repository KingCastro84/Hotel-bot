<?php

namespace Tests\Feature;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use Database\Seeders\MenuSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = "category,name,description,price,tags,available,new\n";

    /** @var array<int, string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function csv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'menu');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }

    private function basicMenu(): string
    {
        return $this->csv(self::HEADER
            . "Main Meals,Beef Burger,Grilled beef patty,500,lunch;dinner,yes,no\n"
            . "Main Meals,Chapati,Soft chapati,200,vegetarian,yes,yes\n"
            . "Drinks,Soda,,80,drink,yes,no\n");
    }

    public function test_a_new_menu_is_imported_with_categories_prices_tags_and_order(): void
    {
        $this->artisan('menu:import', ['path' => $this->basicMenu()])
            ->expectsOutputToContain('Items created: 3')
            ->expectsOutputToContain('Categories created: 2')
            ->assertExitCode(0);

        $burger = MenuItem::where('name', 'Beef Burger')->first();
        $this->assertSame(500, $burger->price);
        $this->assertSame(['lunch', 'dinner'], $burger->tags);
        $this->assertTrue($burger->is_available);
        $this->assertFalse($burger->is_new);
        $this->assertSame(1, (int) $burger->sort_order);

        $chapati = MenuItem::where('name', 'Chapati')->first();
        $this->assertTrue($chapati->is_new);
        $this->assertSame(2, (int) $chapati->sort_order);

        $this->assertNull(MenuItem::where('name', 'Soda')->first()->description);
        $this->assertSame(1, (int) MenuCategory::where('name', 'Main Meals')->value('sort_order'));
        $this->assertSame(2, (int) MenuCategory::where('name', 'Drinks')->value('sort_order'));
    }

    public function test_importing_the_same_file_again_changes_nothing(): void
    {
        $file = $this->basicMenu();
        $this->artisan('menu:import', ['path' => $file])->assertExitCode(0);

        $this->artisan('menu:import', ['path' => $file])
            ->expectsOutputToContain('Items created: 0')
            ->expectsOutputToContain('Items unchanged: 3')
            ->assertExitCode(0);

        $this->assertSame(3, MenuItem::count());
    }

    public function test_a_changed_price_updates_only_that_item_and_says_so(): void
    {
        $this->artisan('menu:import', ['path' => $this->basicMenu()])->assertExitCode(0);

        $changed = $this->csv(self::HEADER
            . "Main Meals,Beef Burger,Grilled beef patty,550,lunch;dinner,yes,no\n"
            . "Main Meals,Chapati,Soft chapati,200,vegetarian,yes,yes\n"
            . "Drinks,Soda,,80,drink,yes,no\n");

        $this->artisan('menu:import', ['path' => $changed])
            ->expectsOutputToContain('Beef Burger: price 500 -> 550')
            ->expectsOutputToContain('Items updated: 1')
            ->expectsOutputToContain('Items unchanged: 2')
            ->assertExitCode(0);

        $this->assertSame(550, MenuItem::where('name', 'Beef Burger')->value('price'));
    }

    public function test_a_dry_run_shows_the_changes_but_saves_nothing(): void
    {
        $this->artisan('menu:import', ['path' => $this->basicMenu(), '--dry-run' => true])
            ->expectsOutputToContain('Items created: 3')
            ->expectsOutputToContain('Dry run: nothing was saved.')
            ->assertExitCode(0);

        $this->assertSame(0, MenuItem::count());
        $this->assertSame(0, MenuCategory::count());
    }

    public function test_one_bad_row_stops_everything_and_every_problem_is_listed(): void
    {
        $file = $this->csv(self::HEADER
            . "Main Meals,Beef Burger,Grilled,500,lunch,yes,no\n"
            . "Main Meals,Chapati,Soft,abc,vegetarian,yes,no\n"
            . "Main Meals,,No name,100,,yes,no\n");

        $this->artisan('menu:import', ['path' => $file])
            ->expectsOutputToContain('The menu was NOT changed')
            ->expectsOutputToContain('Row 3:')
            ->expectsOutputToContain('Row 4:')
            ->assertExitCode(1);

        $this->assertSame(0, MenuItem::count(), 'The valid first row must not be saved either.');
    }

    public function test_prices_must_be_whole_positive_shillings(): void
    {
        $file = $this->csv(self::HEADER
            . "Main Meals,A,,450.50,,yes,no\n"
            . "Main Meals,B,,0,,yes,no\n"
            . "Main Meals,C,,free,,yes,no\n");

        $this->artisan('menu:import', ['path' => $file])
            ->expectsOutputToContain('must be a whole number of shillings')
            ->expectsOutputToContain('at least 1 shilling')
            ->assertExitCode(1);
    }

    public function test_excel_style_files_are_understood(): void
    {
        // UTF-8 byte order mark, semicolons, Windows line endings, a blank row, "KES 80", "Yes", "50.00".
        $file = $this->csv("\xEF\xBB\xBFcategory;name;description;price;tags;available;new\r\n"
            . "Drinks;Soda;Fizzy;KES 80;vegetarian,drink;Yes;\r\n"
            . "\r\n"
            . "Drinks;Water;;50.00;drink;no;yes\r\n");

        $this->artisan('menu:import', ['path' => $file])
            ->expectsOutputToContain('Items created: 2')
            ->assertExitCode(0);

        $soda = MenuItem::where('name', 'Soda')->first();
        $this->assertSame(80, $soda->price);
        $this->assertSame(['vegetarian', 'drink'], $soda->tags);
        $this->assertTrue($soda->is_available);
        $this->assertFalse($soda->is_new);

        $water = MenuItem::where('name', 'Water')->first();
        $this->assertSame(50, $water->price);
        $this->assertNull($water->description);
        $this->assertFalse($water->is_available);
        $this->assertTrue($water->is_new);
    }

    public function test_files_saved_by_excel_in_the_windows_encoding_keep_their_accents(): void
    {
        $file = $this->csv(self::HEADER . "Drinks,Caf\xE9 Latte,,150,drink,yes,no\n");

        $this->artisan('menu:import', ['path' => $file])->assertExitCode(0);

        $this->assertTrue(MenuItem::where('name', "Caf\u{e9} Latte")->exists());
    }

    public function test_an_item_listed_twice_is_reported(): void
    {
        $file = $this->csv(self::HEADER
            . "Drinks,Soda,,80,drink,yes,no\n"
            . "drinks,soda,,90,drink,yes,no\n");

        $this->artisan('menu:import', ['path' => $file])
            ->expectsOutputToContain('already listed on row 2')
            ->assertExitCode(1);
    }

    public function test_a_missing_column_is_named(): void
    {
        $this->artisan('menu:import', ['path' => $this->csv("category,name\nDrinks,Soda\n")])
            ->expectsOutputToContain('Missing: price')
            ->assertExitCode(1);
    }

    public function test_empty_and_header_only_files_are_explained(): void
    {
        $this->artisan('menu:import', ['path' => $this->csv('')])
            ->expectsOutputToContain('The file is empty.')
            ->assertExitCode(1);

        $this->artisan('menu:import', ['path' => $this->csv(self::HEADER)])
            ->expectsOutputToContain('The file has a header but no menu rows.')
            ->assertExitCode(1);
    }

    public function test_a_missing_file_is_reported(): void
    {
        $this->artisan('menu:import', ['path' => '/no/such/file.csv'])
            ->expectsOutputToContain('I could not find the file')
            ->assertExitCode(1);
    }

    public function test_available_defaults_to_yes_and_rejects_nonsense(): void
    {
        $ok = $this->csv(self::HEADER . "Drinks,Soda,,80,,,\nDrinks,Water,,50,,no,\n");
        $this->artisan('menu:import', ['path' => $ok])->assertExitCode(0);

        $this->assertTrue(MenuItem::where('name', 'Soda')->value('is_available'));
        $this->assertFalse(MenuItem::where('name', 'Water')->value('is_available'));

        $bad = $this->csv(self::HEADER . "Drinks,Juice,,100,,maybe,\n");
        $this->artisan('menu:import', ['path' => $bad])
            ->expectsOutputToContain("'available' must be yes or no")
            ->assertExitCode(1);
    }

    public function test_items_missing_from_the_file_are_only_withdrawn_when_asked(): void
    {
        $this->artisan('menu:import', ['path' => $this->basicMenu()])->assertExitCode(0);
        $smaller = $this->csv(self::HEADER . "Main Meals,Beef Burger,Grilled beef patty,500,lunch;dinner,yes,no\n");

        $this->artisan('menu:import', ['path' => $smaller])->expectsOutputToContain('Items withdrawn: 0')->assertExitCode(0);
        $this->assertSame(3, MenuItem::where('is_available', true)->count());

        $this->artisan('menu:import', ['path' => $smaller, '--prune' => true])
            ->expectsOutputToContain('Items withdrawn: 2')
            ->assertExitCode(0);

        $this->assertSame(1, MenuItem::where('is_available', true)->count());
        $this->assertSame(3, MenuItem::count(), 'Nothing is ever deleted.');
    }

    public function test_the_menu_can_be_exported_and_imported_back_without_any_change(): void
    {
        $this->seed(MenuSeeder::class);
        $total = MenuItem::count();
        $path  = tempnam(sys_get_temp_dir(), 'menu');
        $this->files[] = $path;

        $this->artisan('menu:export', ['path' => $path])
            ->expectsOutputToContain("Saved {$total} menu item(s)")
            ->assertExitCode(0);

        $content = file_get_contents($path);
        $this->assertStringStartsWith("\xEF\xBB\xBFcategory,name,description,price,tags,available,new", $content);

        $this->artisan('menu:import', ['path' => $path])
            ->expectsOutputToContain('Items created: 0')
            ->expectsOutputToContain('Items updated: 0')
            ->expectsOutputToContain("Items unchanged: {$total}")
            ->assertExitCode(0);
    }
}
