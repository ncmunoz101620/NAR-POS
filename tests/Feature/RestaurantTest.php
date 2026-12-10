<?php

namespace Tests\Feature;

use App\Models\AppUser;
use App\Models\EventSale;
use App\Models\Ingredient;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\Role;
use App\Models\Setting;
use App\Models\StockLedger;
use App\Models\User;
use App\Services\InventoryService;
use Database\Seeders\RestaurantSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class RestaurantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RestaurantSeeder::class);
    }

    private function staff(string $role = 'ADMIN', string $branch = 'All'): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $r = Role::where('name', $role)->firstOrFail();
        $profile = new AppUser(['name' => $user->name, 'email' => $user->email, 'role_name' => $role, 'branch' => $branch, 'is_active' => true]);
        $profile->user_id = $user->id;
        $profile->role_id = $r->id;
        $profile->save();

        return $user;
    }

    private function order(array $override = []): array
    {
        $p = Product::first();

        return array_replace(['branch' => 'NAR Armal', 'customer_name' => 'Customer', 'customer_phone' => '09170000000', 'order_type' => 'Pick-up', 'payment_method' => 'Cash', 'items' => [['product_id' => $p->id, 'variant_name' => 'Regular', 'quantity' => 2, 'unit_price' => 1, 'subtotal' => 1, 'modifiers' => []]], 'total' => 1, 'subtotal' => 1], $override);
    }

    public function test_kitchen_receives_kare_kare_and_pancit_preparation_options(): void
    {
        $this->actingAs($this->staff());
        $product = Product::firstOrFail();
        $cases = [
            ['Legendary Kare-Kare', 'No balat, No kangkong'],
            ['Pancit Malabon', 'NO SHRIMP, NO MSG'],
        ];
        $ids = [];
        foreach ($cases as [$name, $notes]) {
            $product->update(['name' => $name]);
            $ids[] = $this->postJson('/api/orders', $this->order([
                'source' => 'Manual',
                'items' => [[
                    'product_id' => $product->id, 'variant_name' => 'Regular',
                    'quantity' => 1, 'notes' => $notes,
                ]],
            ]))->assertOk()->json('id');
        }

        $kitchen = collect($this->getJson('/api/kitchen')->assertOk()->assertJsonCount(2)->json())->keyBy('id');
        foreach ($cases as $index => [$name, $notes]) {
            $this->assertSame($name, $kitchen[$ids[$index]]['items'][0]['product_name']);
            $this->assertSame($notes, $kitchen[$ids[$index]]['items'][0]['notes']);
        }
    }

    public function test_branch_rename_migrates_existing_records_without_changing_balances(): void
    {
        $branchStaff = $this->staff('ADMIN', 'NAR Armal');
        $this->actingAs($this->staff());
        $ingredient = Ingredient::firstOrFail();
        $this->postJson('/api/orders', $this->order())->assertOk();
        $this->postJson('/api/inventory/transfers', [
            'item_id' => $ingredient->id, 'item_type' => 'Production',
            'from_branch' => 'NAR Armal', 'to_branch' => 'NAR Greenwoods', 'quantity' => 2,
        ])->assertCreated();
        $this->postJson('/api/inventory/transfers', [
            'item_id' => $ingredient->id, 'item_type' => 'Production',
            'from_branch' => 'NAR Greenwoods', 'to_branch' => 'NAR Armal', 'quantity' => 1,
        ])->assertCreated();
        $balance = StockLedger::where('item_id', $ingredient->id)->sum('current_stock');

        $migration = require database_path('migrations/2026_11_27_000001_rename_commi_branch_to_armal.php');
        $migration->down();
        $this->assertDatabaseHas('orders', ['branch' => 'NAR Commi']);
        $migration->up();

        foreach (['app_users', 'orders', 'stock_ledgers', 'inventory_transactions'] as $table) {
            $this->assertSame(0, DB::table($table)->where('branch', 'NAR Commi')->count());
            $this->assertGreaterThan(0, DB::table($table)->where('branch', 'NAR Armal')->count());
        }
        $this->assertDatabaseHas('stock_transfers', ['from_branch' => 'NAR Armal', 'to_branch' => 'NAR Greenwoods']);
        $this->assertDatabaseHas('stock_transfers', ['from_branch' => 'NAR Greenwoods', 'to_branch' => 'NAR Armal']);
        $this->assertEquals($balance, StockLedger::where('item_id', $ingredient->id)->sum('current_stock'));
        $this->actingAs($branchStaff);
        $this->getJson('/api/orders?branch=NAR%20Armal')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/reports/dashboard?branch=NAR%20Armal')->assertOk()->assertJsonPath('orderCount', 1);
        $this->getJson('/api/reports/reports?branch=NAR%20Armal')->assertOk()->assertJsonPath('validCount', 1);
        $this->getJson('/api/reports/dashboard?branch=NAR%20Commi')->assertUnprocessable();
    }

    public function test_event_sales_add_to_overall_totals_without_affecting_orders_or_branch_filtered_sales(): void
    {
        $this->actingAs($this->staff());
        $inventoryBefore = InventoryTransaction::count();
        $auditBefore = \App\Models\AuditLog::count();
        $this->postJson('/api/reports/event-sales', ['event_name' => 'Community Fair', 'event_date' => '2026-10-06', 'gross_sales' => '1234.56', 'discount' => '34.56'])
            ->assertCreated()->assertJsonPath('event_name', 'Community Fair')->assertJsonPath('event_date', '2026-10-06')->assertJsonPath('gross_sales', '1234.56')->assertJsonPath('discount', '34.56')->assertJsonPath('net_sales', '1200.00');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('inventory_transactions', $inventoryBefore);
        $this->assertDatabaseCount('audit_logs', $auditBefore + 1);
        $this->getJson('/api/reports/dashboard?from=2026-10-06&to=2026-10-06')->assertOk()->assertJsonPath('sales', 1200)->assertJsonPath('eventSales', 1200)->assertJsonPath('netSales', 1200)->assertJsonPath('grossSales', 1234.56)->assertJsonPath('discounts', 34.56)->assertJsonPath('orderCount', 0)->assertJsonPath('byDay.0.day', '2026-10-06')->assertJsonPath('byDay.0.sales', 1200);
        $this->getJson('/api/reports/reports?from=2026-10-06&to=2026-10-06')->assertOk()->assertJsonPath('eventGrossTotal', 1234.56)->assertJsonPath('eventDiscountTotal', 34.56)->assertJsonPath('eventNetTotal', 1200)->assertJsonPath('eventSales.0.0', '2026-10-06')->assertJsonPath('eventSales.0.3', '₱1,234.56')->assertJsonPath('eventSales.0.4', '₱34.56')->assertJsonPath('eventSales.0.5', '₱1,200.00')->assertJsonCount(1, 'daily')->assertJsonPath('daily.0.0', '2026-10-06')->assertJsonPath('daily.0.1', 0)->assertJsonPath('daily.0.2', '₱1,234.56')->assertJsonPath('daily.0.3', '₱34.56')->assertJsonPath('daily.0.7', '₱1,200.00');
        $this->getJson('/api/reports/dashboard?from=2026-10-07&to=2026-10-07')->assertOk()->assertJsonPath('eventSales', 0);
        $this->getJson('/api/reports/dashboard?branch=NAR%20Armal')->assertOk()->assertJsonPath('eventSales', 0);
        $this->getJson('/api/reports/reports?method=Cash')->assertOk()->assertJsonPath('eventSalesTotal', 0);
        $daily = app(\App\Services\DailySalesReportService::class)->dataForDate(\Carbon\CarbonImmutable::parse('2026-10-06', 'Asia/Manila'));
        $this->assertEquals(1200, $daily['totalSales']);
        $this->assertEquals(1200, $daily['eventSales']);
        $this->assertEquals(1234.56, $daily['eventGross']);
        $this->assertEquals(34.56, $daily['eventDiscount']);
        $this->assertSame(0, $daily['orderCount']);
        $this->assertSame(0, $daily['averageOrder']);
        $this->assertEquals(0, app(\App\Services\DailySalesReportService::class)->dataForDate(\Carbon\CarbonImmutable::parse('2026-10-07', 'Asia/Manila'))['eventSales']);
        $sale = EventSale::firstOrFail();
        $this->expectException(\LogicException::class);
        $sale->update(['gross_sales' => '1.00']);
    }

    public function test_event_sales_require_permissions_and_valid_amount(): void
    {
        $this->postJson('/api/reports/event-sales', ['event_name' => 'Fair', 'event_date' => '2026-10-06', 'gross_sales' => '25.00', 'discount' => '0'])->assertUnauthorized();
        $this->actingAs($this->staff('ADMIN', 'NAR Armal'));
        $this->postJson('/api/reports/event-sales', ['event_name' => 'Fair', 'event_date' => '2026-10-06', 'gross_sales' => '25.00', 'discount' => '0'])->assertForbidden();
        $this->actingAs($this->staff());
        $this->postJson('/api/reports/event-sales', ['event_name' => 'Fair', 'gross_sales' => '25.00', 'discount' => '0'])->assertUnprocessable()->assertJsonValidationErrors('event_date');
        $this->postJson('/api/reports/event-sales', ['event_name' => 'Fair', 'event_date' => 'invalid', 'gross_sales' => '25.00', 'discount' => '0'])->assertUnprocessable()->assertJsonValidationErrors('event_date');
        $this->postJson('/api/reports/event-sales', ['event_name' => 'Fair', 'event_date' => '2026-10-06', 'gross_sales' => '0', 'discount' => '0'])->assertUnprocessable();
        $this->postJson('/api/reports/event-sales', ['event_name' => '', 'event_date' => '2026-10-06', 'gross_sales' => '2.123', 'discount' => '0'])->assertUnprocessable();
        $this->postJson('/api/reports/event-sales', ['event_name' => 'Fair', 'event_date' => '2026-10-06', 'gross_sales' => '25.00', 'discount' => '25.01'])->assertUnprocessable()->assertJsonValidationErrors('discount');
        $this->postJson('/api/reports/event-sales', ['event_name' => 'Fair', 'event_date' => '2026-10-06', 'gross_sales' => '25.00', 'discount' => '-1'])->assertUnprocessable()->assertJsonValidationErrors('discount');
        $this->assertDatabaseCount('event_sales', 0);
    }

    public function test_existing_event_sales_keep_their_manila_reporting_date_when_migrated(): void
    {
        $discountMigration = require database_path('migrations/2026_11_04_000003_add_event_sale_discounts.php');
        $migration = require database_path('migrations/2026_11_04_000002_add_event_date_to_event_sales.php');
        $discountMigration->down();
        $migration->down();
        DB::table('event_sales')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'event_name' => 'Prior event',
            'amount' => '100.00',
            'created_at' => '2026-10-06 18:30:00',
            'updated_at' => '2026-10-06 18:30:00',
        ]);
        $migration->up();
        $discountMigration->up();

        $this->assertDatabaseHas('event_sales', ['event_name' => 'Prior event', 'event_date' => '2026-10-07', 'gross_sales' => '100.00', 'discount' => '0.00']);
    }

    public function test_daily_report_totals_match_dashboard_with_event_sales_and_cancellation(): void
    {
        $this->actingAs($this->staff());
        $date = \Carbon\CarbonImmutable::now('Asia/Manila')->toDateString();
        $this->postJson('/api/orders', $this->order(['source' => 'Manual']))->assertOk();
        $cancelled = $this->postJson('/api/orders', $this->order(['source' => 'Manual']))->assertOk()->json();
        $this->patchJson('/api/orders/'.$cancelled['id'], ['status' => 'Cancelled', 'reason' => 'Customer cancellation'])->assertOk();
        $this->postJson('/api/reports/event-sales', ['event_name' => 'Market Day', 'event_date' => $date, 'gross_sales' => '100.00', 'discount' => '10.00'])->assertCreated();

        $query = '?from='.$date.'&to='.$date.'&branch=all';
        $dashboard = $this->getJson('/api/reports/dashboard'.$query)->assertOk()->json();
        $reports = $this->getJson('/api/reports/reports'.$query)->assertOk()->json();
        $money = fn ($value) => '₱'.number_format($value, 2);

        $this->assertSame(1, $dashboard['validCount']);
        $this->assertSame(2, $dashboard['orderCount']);
        $this->assertSame(2, $reports['dailyTotals'][1]);
        $this->assertSame($money($dashboard['grossSales']), $reports['dailyTotals'][2]);
        $this->assertSame($money($dashboard['discounts']), $reports['dailyTotals'][3]);
        $this->assertSame($money($dashboard['netSales']), $reports['dailyTotals'][7]);
        $this->assertSame('₱90.00', $reports['dailyTotals'][8]);
        $this->assertSame(1, $reports['dailyTotals'][5]);
        $this->assertSame($reports['dailyTotals'][2], $reports['daily'][0][2]);
        $this->assertSame($reports['dailyTotals'][7], $reports['daily'][0][7]);
    }

    public function test_public_catalog_and_guest_checkout_recalculate_prices_and_tracking_is_private(): void
    {
        $this->getJson('/api/entities/Product')->assertOk()->assertJsonCount(1);
        $result = $this->postJson('/api/orders', $this->order(['payment_status' => 'Paid', 'discount' => 500, 'tax' => 0]))->assertOk()->assertJsonPath('total', 300)->assertJsonPath('payment_status', 'Unpaid')->assertJsonPath('discount', 0)->json();
        $this->assertDatabaseCount('order_items', 1);
        $this->getJson('/api/track?number='.$result['order_number'])->assertOk();
        $this->flushSession();
        $this->getJson('/api/track?number='.$result['order_number'])->assertNotFound();
        $this->getJson('/api/track?number='.$result['order_number'].'&token='.$result['tracking_token'])->assertOk()->assertJsonMissingPath('0.payment_reference');
        $this->getJson('/api/entities/Order')->assertForbidden();
    }

    public function test_manual_delivery_accepts_imported_variant_spacing_and_preserves_stored_name(): void
    {
        $this->actingAs($this->staff());
        $product = Product::first();
        $product->variants()->where('name', 'Regular')->update(['name' => 'Regular ']);
        \App\Models\Recipe::where('product_id', $product->id)->where('variant_name', 'Regular')->update(['variant_name' => 'Regular ']);
        $this->postJson('/api/orders', $this->order([
            'source' => 'Manual', 'order_type' => 'Delivery',
            'address' => '145 Test Street', 'province' => 'Metro Manila', 'city' => 'Quezon City', 'barangay' => 'Socorro',
        ]))->assertOk()->assertJsonPath('items.0.variant_name', 'Regular ')->assertJsonPath('total', 300);
    }

    public function test_delivery_identifies_missing_barangay_even_when_street_is_filled(): void
    {
        $this->actingAs($this->staff());
        $this->postJson('/api/orders', $this->order([
            'source' => 'Manual', 'order_type' => 'Delivery',
            'address' => '145 Test Street, Barangay Socorro', 'province' => 'Metro Manila', 'city' => 'Quezon City',
        ]))->assertUnprocessable()->assertJsonPath('errors.barangay.0', 'Barangay is required for delivery.');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_manual_order_can_be_created_without_stock_and_does_not_mutate_inventory(): void
    {
        $this->actingAs($this->staff());
        $ingredient = Ingredient::first();
        $before = InventoryTransaction::count();
        $this->postJson('/api/orders', $this->order(['source' => 'Manual', 'branch' => 'NAR Greenwoods']))
            ->assertOk()->assertJsonPath('status', 'Confirmed')->assertJsonPath('inventory_deducted', false);
        StockLedger::where('item_id', $ingredient->id)->where('branch', 'NAR Greenwoods')->update(['current_stock' => -5]);
        $this->postJson('/api/orders', $this->order(['source' => 'Manual', 'branch' => 'NAR Greenwoods']))->assertOk();
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('inventory_transactions', $before);
        $this->assertEquals(-5, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Greenwoods'));
        $this->assertEquals(20, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Armal'));
    }

    public function test_manual_order_requires_an_explicit_branch(): void
    {
        $this->actingAs($this->staff());
        $payload = $this->order(['source' => 'Manual']);
        unset($payload['branch']);
        $this->postJson('/api/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('branch');
        $this->postJson('/api/orders', array_replace($payload, ['branch' => '']))->assertUnprocessable()->assertJsonValidationErrors('branch');
        $this->assertDatabaseCount('orders', 0);
        foreach (['NAR Armal', 'NAR Greenwoods'] as $branch) {
            $this->postJson('/api/orders', array_replace($payload, ['branch' => $branch]))->assertOk()->assertJsonPath('branch', $branch);
        }
    }

    public function test_public_orders_still_require_stock_and_cannot_claim_manual_access(): void
    {
        StockLedger::where('item_type', 'Production')->update(['current_stock' => 0]);
        $this->postJson('/api/orders', $this->order())->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson('/api/orders', $this->order(['source' => 'Manual']))->assertForbidden();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_manual_grab_orders_do_not_require_payment_reference(): void
    {
        \App\Models\PaymentMethod::create(['name' => 'GRAB', 'requires_reference' => true, 'is_active' => true]);
        $this->actingAs($this->staff());
        $payload = $this->order(['source' => 'Manual', 'customer_source' => 'Grab', 'payment_method' => 'GRAB', 'payment_status' => 'Paid']);
        $id = $this->postJson('/api/orders', $payload)->assertOk()->assertJsonPath('payment_status', 'Paid')->json('id');
        $this->patchJson('/api/orders/'.$id, ['payment_method' => 'GRAB', 'payment_reference' => null])->assertOk();
        foreach (['Meta', 'Walk-in'] as $source) {
            $this->postJson('/api/orders', array_replace($payload, ['customer_source' => $source]))
                ->assertUnprocessable()->assertJsonValidationErrors('payment_reference');
        }
        $this->postJson('/api/orders', array_replace($payload, ['source' => 'Online']))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_reference');
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_availability_uses_same_precision_as_stock_deduction(): void
    {
        $product = Product::first();
        $ingredient = Ingredient::first();
        \App\Models\Recipe::first()->items()->update(['quantity' => 0.1]);
        StockLedger::where('item_id', $ingredient->id)->where('branch', 'NAR Armal')->update(['current_stock' => 0.3]);
        app(InventoryService::class)->validateAvailability([
            ['product_id' => $product->id, 'variant_name' => 'Regular', 'quantity' => 3],
        ], 'NAR Armal');
        $this->assertEquals(0.3, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Armal'));
    }

    public function test_variant_spacing_does_not_bypass_availability_or_ambiguous_matches(): void
    {
        $this->actingAs($this->staff());
        $product = Product::first();
        $product->variants()->where('name', 'Regular')->update(['name' => 'Regular ', 'is_available' => false]);
        $this->postJson('/api/orders', $this->order(['source' => 'Manual']))->assertUnprocessable()->assertJsonValidationErrors('items');
        $product->variants()->update(['is_available' => true]);
        $product->variants()->create(['name' => ' Regular', 'price' => 999, 'is_available' => true]);
        $this->postJson('/api/orders', $this->order(['source' => 'Manual']))->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_dashboard_separates_gross_discounts_and_net_with_date_and_branch_filters(): void
    {
        $this->actingAs($this->staff());
        $fixtures = [
            ['total' => 105, 'discount' => 15, 'subtotal' => 100, 'tax' => 10, 'delivery_fee' => 10, 'created_at' => '2026-10-05 16:00:00'],
            ['total' => 220, 'discount' => 20, 'created_at' => '2026-10-06 15:59:59'],
            ['status' => 'Cancelled', 'total' => 800, 'discount' => 80],
            ['status' => 'Refunded', 'total' => 700, 'discount' => 70],
            ['deleted_at' => '2026-10-06 02:00:00', 'total' => 600, 'discount' => 60],
            ['branch' => 'NAR Greenwoods', 'total' => 500, 'discount' => 50],
            ['created_at' => '2026-10-05 15:59:59', 'total' => 400, 'discount' => 40],
            ['created_at' => '2026-10-06 16:00:00', 'total' => 300, 'discount' => 30],
        ];
        foreach ($fixtures as $index => $fixture) {
            DB::table('orders')->insert(array_replace([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'tracking_token' => (string) \Illuminate\Support\Str::uuid(),
                'order_number' => 'DASHBOARD-'.$index,
                'branch' => 'NAR Armal', 'status' => 'Completed',
                'created_at' => '2026-10-06 02:00:00',
            ], $fixture));
        }
        $this->getJson('/api/reports/dashboard?from=2026-10-06&to=2026-10-06&branch=NAR%20Armal')
            ->assertOk()->assertJsonPath('grossSales', 360)->assertJsonPath('discounts', 35)
            ->assertJsonPath('netSales', 325)->assertJsonPath('sales', 325)
            ->assertJsonPath('validCount', 2)->assertJsonPath('avg', 162.5)
            ->assertJsonPath('byDay.0.day', '2026-10-06')->assertJsonPath('byDay.0.sales', 325)
            ->assertJsonPath('byDay.0.orders', 4);
        $this->getJson('/api/reports/dashboard?from=2026-10-10&to=2026-10-10')
            ->assertOk()->assertJsonPath('grossSales', 0)->assertJsonPath('discounts', 0)->assertJsonPath('netSales', 0);
    }

    public function test_customers_have_no_implicit_admin_role(): void
    {
        $this->actingAs(User::factory()->create())->postJson('/api/entities/Product', ['name' => 'Attack'])->assertForbidden();
        $this->getJson('/api/entities/Ingredient')->assertForbidden();
        $this->postJson('/api/orders', $this->order(['source' => 'Manual']))->assertForbidden();
    }

    public function test_login_logout_and_reset_password(): void
    {
        $user = User::factory()->create(['email' => 'auth@example.test', 'password' => 'Secure-password-123']);
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'Secure-password-123'])->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->postJson('/api/auth/logout')->assertOk();
        $this->assertGuest();
        Notification::fake();
        $this->postJson('/api/auth/forgot', ['email' => $user->email])->assertOk();
        Notification::assertSentTo($user, ResetPassword::class);
        $token = Password::createToken($user);
        $this->postJson('/api/auth/reset', ['email' => $user->email, 'token' => $token, 'password' => 'New-secure-password-123'])->assertOk();
        $this->assertTrue(Hash::check('New-secure-password-123', $user->fresh()->password));
    }

    public function test_google_provider_reports_configuration_state(): void
    {
        config(['services.google.client_id' => null, 'services.google.client_secret' => null]);

        $this->getJson('/api/auth/providers')
            ->assertOk()
            ->assertJsonPath('google.configured', false);

        config(['services.google.client_id' => 'client-id', 'services.google.client_secret' => 'client-secret']);

        $this->getJson('/api/auth/providers')
            ->assertOk()
            ->assertJsonPath('google.configured', true);
    }

    public function test_registration_verification_and_role_injection(): void
    {
        $this->postJson('/api/auth/register', ['email' => 'new@example.test', 'password' => 'Strong-password-123', 'role' => 'admin'])->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'new@example.test', 'role' => 'user']);
        DB::table('email_codes')->where('email', 'new@example.test')->update(['code' => Hash::make('123456')]);
        $this->postJson('/api/auth/verify', ['email' => 'new@example.test', 'otpCode' => '123456'])->assertOk();
        $this->assertAuthenticated();
        $this->assertNotNull(User::where('email', 'new@example.test')->first()->email_verified_at);
    }

    public function test_admin_can_create_staff_user_with_password(): void
    {
        $this->actingAs($this->staff());
        $payload = [
            'name' => 'New Staff',
            'email' => 'staff-password@example.test',
            'password' => 'Staff-password-123',
            'role_name' => 'CSR',
            'branch' => 'NAR Armal',
            'is_active' => true,
        ];

        $this->postJson('/api/entities/AppUser', $payload)->assertOk()->assertJsonPath('email', 'staff-password@example.test');
        $user = User::where('email', 'staff-password@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('Staff-password-123', $user->password));

        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'staff-password@example.test', 'password' => 'Staff-password-123'])->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_deleted_staff_email_can_be_reused_for_new_user(): void
    {
        $this->actingAs($this->staff());
        $payload = [
            'name' => 'Reusable Staff',
            'email' => 'reusable@example.test',
            'password' => 'Reusable-password-123',
            'role_name' => 'CSR',
            'branch' => 'NAR Armal',
            'is_active' => true,
        ];

        $profileId = $this->postJson('/api/entities/AppUser', $payload)->assertOk()->json('id');
        $this->deleteJson('/api/entities/AppUser/'.$profileId)->assertNoContent();
        $this->assertDatabaseMissing('app_users', ['email' => 'reusable@example.test']);
        $this->assertDatabaseHas('users', ['email' => 'reusable@example.test', 'is_active' => false]);

        $this->postJson('/api/entities/AppUser', array_replace($payload, ['name' => 'Reusable Staff Again']))->assertOk();
        $this->assertDatabaseHas('app_users', ['email' => 'reusable@example.test', 'name' => 'Reusable Staff Again']);
        $this->assertDatabaseHas('users', ['email' => 'reusable@example.test', 'is_active' => true]);
    }

    public function test_active_login_email_cannot_be_claimed_as_staff(): void
    {
        $this->actingAs($this->staff());
        User::factory()->create(['email' => 'active-account@example.test', 'is_active' => true]);

        $this->postJson('/api/entities/AppUser', [
            'name' => 'Taken Email',
            'email' => 'active-account@example.test',
            'password' => 'Taken-password-123',
            'role_name' => 'CSR',
            'branch' => 'NAR Armal',
            'is_active' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_role_menu_permissions_save_is_idempotent(): void
    {
        $this->actingAs($this->staff());
        $role = Role::where('name', 'CSR')->firstOrFail();
        $permissions = [
            ['module' => 'dashboard', 'actions' => ['view']],
            ['module' => 'orders', 'actions' => ['view', 'create', 'edit', 'print']],
            ['module' => 'manual_order', 'actions' => ['view', 'create']],
        ];

        $this->patchJson('/api/entities/Role/'.$role->id, ['permissions' => $permissions])->assertOk();
        $firstCount = $role->fresh()->grants()->count();

        $this->patchJson('/api/entities/Role/'.$role->id, ['permissions' => $permissions])->assertOk();

        $this->assertSame($firstCount, $role->fresh()->grants()->count());
        $this->assertDatabaseHas('role_permissions', ['role_id' => $role->id, 'module' => 'orders', 'action' => 'create']);
    }

    public function test_product_crud_permissions_and_normalized_variants(): void
    {
        $this->actingAs($this->staff());
        $id = $this->postJson('/api/entities/Product', ['name' => 'New product', 'variants' => [['name' => 'Small', 'price' => 85]], 'show_on_landing' => true])->assertOk()->json('id');
        $this->patchJson('/api/entities/Product/'.$id, ['name' => 'Updated'])->assertOk();
        $this->getJson('/api/entities/Product/'.$id)->assertJsonPath('variants.0.price', 85);
        $this->deleteJson('/api/entities/Product/'.$id)->assertNoContent();
        $this->assertDatabaseMissing('products', ['id' => $id]);
        $this->actingAs($this->staff('RND COOK'))->postJson('/api/entities/Product', ['name' => 'No'])->assertForbidden();
    }

    public function test_stock_receive_adjustment_and_atomic_transfer(): void
    {
        $this->actingAs($this->staff());
        $ing = Ingredient::first();
        $data = ['ingredient_id' => $ing->id, 'ingredient_type' => 'Production', 'branch' => 'NAR Armal', 'type' => 'Stock In', 'quantity' => 5];
        $this->postJson('/api/inventory/movements', $data)->assertOk()->assertJsonPath('current_stock', 25);
        $this->postJson('/api/inventory/movements', array_replace($data, ['type' => 'Adjustment', 'quantity' => -2]))->assertOk()->assertJsonPath('current_stock', 23);
        $transfer = ['item_id' => $ing->id, 'item_type' => 'Production', 'from_branch' => 'NAR Armal', 'to_branch' => 'NAR Greenwoods', 'quantity' => 3];
        $this->postJson('/api/inventory/transfers', $transfer)->assertCreated();
        $this->assertDatabaseHas('stock_ledgers', ['item_id' => $ing->id, 'branch' => 'NAR Armal', 'current_stock' => 20]);
        $this->assertDatabaseHas('stock_ledgers', ['item_id' => $ing->id, 'branch' => 'NAR Greenwoods', 'current_stock' => 3]);
        $this->postJson('/api/inventory/transfers', array_replace($transfer, ['quantity' => 100]))->assertUnprocessable();
        $this->assertDatabaseCount('stock_transfers', 1);
        $this->assertEquals(23, Ingredient::first()->current_stock);
        $this->patchJson('/api/entities/StockLedger/'.StockLedger::first()->id, ['current_stock' => 999])->assertStatus(405);
    }

    public function test_ingredient_ledger_shows_opening_receipts_consumption_and_running_balance(): void
    {
        $this->actingAs($this->staff());
        $ingredient = Ingredient::firstOrFail();
        $this->postJson('/api/inventory/movements', [
            'ingredient_id' => $ingredient->id, 'ingredient_type' => 'Production',
            'branch' => 'NAR Armal', 'type' => 'Stock In', 'quantity' => -5,
        ])->assertUnprocessable();
        $this->postJson('/api/inventory/movements', [
            'ingredient_id' => $ingredient->id, 'ingredient_type' => 'Production',
            'branch' => 'NAR Armal', 'type' => 'Stock In', 'quantity' => 5,
            'reference' => 'DR-100',
        ])->assertOk();
        $orderId = $this->postJson('/api/orders', $this->order())->assertOk()->json('id');
        $this->patchJson('/api/orders/'.$orderId, ['status' => 'Completed'])->assertOk();
        $this->postJson('/api/inventory/movements', [
            'ingredient_id' => $ingredient->id, 'ingredient_type' => 'Production',
            'branch' => 'NAR Armal', 'type' => 'Waste', 'quantity' => 1,
        ])->assertOk();

        $url = '/api/reports/ingredient-ledger/'.$ingredient->id.'?branch=NAR%20Armal&per_page=2';
        $this->getJson($url)->assertOk()
            ->assertJsonPath('opening', 0)->assertJsonPath('stockIn', 25)
            ->assertJsonPath('consumed', 0.5)->assertJsonPath('other', -1)
            ->assertJsonPath('closing', 23.5)->assertJsonPath('total', 4)
            ->assertJsonPath('pages', 2)->assertJsonPath('rows.0.balance', 20)
            ->assertJsonPath('rows.1.reference', 'DR-100')
            ->assertJsonPath('rows.1.balance', 25);
        $this->getJson($url.'&page=2')->assertOk()
            ->assertJsonPath('rows.0.consumed', 0.5)
            ->assertJsonPath('rows.0.balance', 24.5)
            ->assertJsonPath('rows.1.other', -1)
            ->assertJsonPath('rows.1.balance', 23.5);

        $tomorrow = \Carbon\CarbonImmutable::now('Asia/Manila')->addDay()->toDateString();
        $this->getJson($url.'&from='.$tomorrow)->assertOk()
            ->assertJsonPath('opening', 23.5)->assertJsonPath('closing', 23.5)
            ->assertJsonPath('total', 0);
        $this->actingAs($this->staff('ADMIN', 'NAR Greenwoods'));
        $this->getJson($url)->assertForbidden();
    }

    public function test_completion_consumption_reversal_and_repeated_status_are_idempotent(): void
    {
        $this->actingAs($this->staff());
        $id = $this->postJson('/api/orders', $this->order(['source' => 'Manual', 'branch' => 'NAR Armal']))->assertOk()->json('id');
        $this->patchJson('/api/orders/'.$id, ['status' => 'Completed'])->assertOk()->assertJsonPath('inventory_deducted', true);
        $this->patchJson('/api/orders/'.$id, ['status' => 'Completed'])->assertOk();
        $this->assertEquals(19.5, Ingredient::first()->current_stock);
        $this->patchJson('/api/orders/'.$id, ['status' => 'Cancelled', 'reason' => 'Customer cancellation'])->assertOk();
        $this->patchJson('/api/orders/'.$id, ['status' => 'Cancelled'])->assertOk();
        $this->assertEquals(20, Ingredient::first()->current_stock);
        $this->patchJson('/api/orders/'.$id, ['status' => 'Completed'])->assertOk();
        $this->patchJson('/api/orders/'.$id, ['status' => 'Refunded'])->assertOk()->assertJsonPath('payment_status', 'Refunded');
        $this->assertEquals(20, Ingredient::first()->current_stock);
        $this->assertEquals(2, InventoryTransaction::where('type', 'Return')->count());
    }

    public function test_correcting_order_branch_moves_consumption_between_branch_ledgers(): void
    {
        $this->actingAs($this->staff());
        $ingredient = Ingredient::firstOrFail();
        $id = $this->postJson('/api/orders', $this->order(['source' => 'Manual']))->assertOk()->json('id');
        $this->patchJson('/api/orders/'.$id, ['branch' => 'NAR Greenwoods'])->assertOk()->assertJsonPath('branch', 'NAR Greenwoods');
        $this->assertSame(0, InventoryTransaction::where('order_id', $id)->count());

        $this->patchJson('/api/orders/'.$id, ['status' => 'Completed'])->assertOk();
        $this->assertEquals(-0.5, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Greenwoods'));
        $this->patchJson('/api/orders/'.$id, ['branch' => 'NAR Armal'])->assertOk()->assertJsonPath('inventory_deducted', true);
        $this->assertEquals(0, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Greenwoods'));
        $this->assertEquals(19.5, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Armal'));
        $this->assertSame(2, InventoryTransaction::where('order_id', $id)->where('type', 'Sales Consumption')->count());
        $this->assertSame(1, InventoryTransaction::where('order_id', $id)->where('type', 'Return')->whereNotNull('reversal_of')->count());
        $this->patchJson('/api/orders/'.$id, ['status' => 'Cancelled', 'reason' => 'Customer cancellation'])->assertOk();
        $this->assertEquals(20, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Armal'));
        $this->assertEquals(0, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Greenwoods'));
    }

    public function test_branch_correction_requires_access_to_both_branches_and_rolls_back_if_stock_is_short(): void
    {
        $this->actingAs($this->staff());
        $id = $this->postJson('/api/orders', $this->order())->assertOk()->json('id');
        $this->patchJson('/api/orders/'.$id, ['status' => 'Completed'])->assertOk();
        $this->patchJson('/api/orders/'.$id, ['branch' => 'NAR Greenwoods'])->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => $id, 'branch' => 'NAR Armal', 'inventory_deducted' => true]);
        $this->assertSame(1, InventoryTransaction::where('order_id', $id)->count());

        $this->actingAs($this->staff('ADMIN', 'NAR Armal'));
        $this->patchJson('/api/orders/'.$id, ['branch' => 'NAR Greenwoods'])->assertForbidden();
        $this->assertDatabaseHas('orders', ['id' => $id, 'branch' => 'NAR Armal']);
    }

    public function test_insufficient_stock_rolls_back_order_status_and_history(): void
    {
        $this->actingAs($this->staff());
        $id = $this->postJson('/api/orders', $this->order())->assertOk()->json('id');
        app(InventoryService::class)->adjustStock(Ingredient::first()->id, 'Production', 'NAR Armal', -20, 'Waste');
        $this->patchJson('/api/orders/'.$id, ['status' => 'Completed'])->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => $id, 'status' => 'Pending', 'inventory_deducted' => false]);
        $this->assertDatabaseCount('order_status_histories', 1);
    }

    public function test_manual_orders_complete_below_zero_and_reverse_once(): void
    {
        $this->actingAs($this->staff());
        $ingredient = Ingredient::first();
        StockLedger::where('item_id', $ingredient->id)->where('branch', 'NAR Armal')->update(['current_stock' => -2]);
        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $ids[] = $this->postJson('/api/orders', $this->order(['source' => 'Manual', 'branch' => 'NAR Armal']))->assertOk()->json('id');
        }
        foreach ($ids as $id) {
            $this->patchJson('/api/orders/'.$id, ['status' => 'Completed'])->assertOk()->assertJsonPath('inventory_deducted', true);
            $this->patchJson('/api/orders/'.$id, ['status' => 'Completed'])->assertOk();
        }
        $this->assertEquals(-3, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Armal'));
        $this->assertEquals(2, InventoryTransaction::whereIn('order_id', $ids)->where('type', 'Sales Consumption')->count());
        foreach ([$ids[0] => 'Cancelled', $ids[1] => 'Refunded'] as $id => $status) {
            $this->patchJson('/api/orders/'.$id, ['status' => $status, 'reason' => 'Test reversal'])->assertOk();
            $this->patchJson('/api/orders/'.$id, ['status' => $status])->assertOk();
        }
        $this->assertEquals(-2, app(InventoryService::class)->calculateAvailableStock($ingredient->id, 'Production', 'NAR Armal'));
        $this->assertEquals(2, InventoryTransaction::whereIn('order_id', $ids)->where('type', 'Return')->whereNotNull('reversal_of')->count());
    }

    public function test_branch_and_kitchen_restrictions(): void
    {
        $this->actingAs($this->staff());
        $id = $this->postJson('/api/orders', $this->order())->assertOk()->json('id');
        $this->actingAs($this->staff('CSR', 'NAR Greenwoods'));
        $this->getJson('/api/entities/Order')->assertOk()->assertJsonCount(0);
        $this->patchJson('/api/orders/'.$id, ['status' => 'Completed'])->assertForbidden();
        $this->actingAs($this->staff('RND COOK', 'NAR Armal'));
        $this->patchJson('/api/orders/'.$id, ['status' => 'Preparing', 'cook_name' => 'Cook'])->assertOk();
        $this->patchJson('/api/orders/'.$id, ['payment_status' => 'Paid'])->assertForbidden();
        $this->patchJson('/api/orders/'.$id, ['status' => 'Refunded'])->assertForbidden();
    }

    public function test_discounts_tax_reports_and_payment_authority(): void
    {
        Setting::first()->update(['tax_rate' => 12]);
        $this->actingAs($this->staff());
        $order = $this->postJson('/api/orders', $this->order(['source' => 'Manual', 'discount_type' => 'senior', 'discount_id_url' => '/api/uploads/example.png', 'payment_status' => 'Paid']))->assertOk()->assertJsonPath('discount', 60)->assertJsonPath('tax', 28.8)->assertJsonPath('total', 268.8)->json();
        $this->getJson('/api/reports/dashboard')->assertOk()->assertJsonPath('sales', 268.8)->assertJsonPath('validCount', 1);
        $this->getJson('/api/reports/reports')->assertOk()->assertJsonPath('validCount', 1)->assertJsonCount(1, 'productSales');
        $this->getJson('/api/reports/dashboard?from=2000-01-01&to=2000-01-02')->assertOk()->assertJsonPath('sales', 0);
        $this->patchJson('/api/orders/'.$order['id'], ['status' => 'Refunded'])->assertOk();
        $this->getJson('/api/reports/dashboard')->assertOk()->assertJsonPath('sales', 0);
    }

    public function test_payment_summary_combines_grab_orders_but_keeps_gcash_account_types_separate(): void
    {
        $this->actingAs($this->staff());
        foreach ([['GRAB', null], ['GRAB', 'Corporate'], ['GCash', 'Corporate'], ['GCash', 'Personal']] as [$method, $type]) {
            $id = $this->postJson('/api/orders', $this->order(['source' => 'Manual']))->assertOk()->json('id');
            DB::table('orders')->where('id', $id)->update(['payment_method' => $method, 'gcash_type' => $type]);
        }

        $payments = collect($this->getJson('/api/reports/reports')->assertOk()->json('payments'))->keyBy(0);
        $this->assertCount(3, $payments);
        $this->assertSame(['GRAB', 2, '₱600.00'], $payments->get('GRAB'));
        $this->assertSame(['GCash (Corporate)', 1, '₱300.00'], $payments->get('GCash (Corporate)'));
        $this->assertSame(['GCash (Personal)', 1, '₱300.00'], $payments->get('GCash (Personal)'));
    }

    public function test_inactive_staff_and_audit_tampering_are_denied(): void
    {
        $user = $this->staff();
        $this->actingAs($user);
        $this->postJson('/api/entities/AuditLog', ['action' => 'Fake', 'module' => 'users'])->assertStatus(405);
        $user->profile->update(['is_active' => false]);
        $this->getJson('/api/entities/Ingredient')->assertForbidden();
    }

    public function test_upload_validation(): void
    {
        $this->actingAs($this->staff());
        $this->postJson('/api/uploads', ['purpose' => 'catalog', 'file' => UploadedFile::fake()->create('evil.php', 1, 'text/x-php')])->assertUnprocessable();
    }
}
