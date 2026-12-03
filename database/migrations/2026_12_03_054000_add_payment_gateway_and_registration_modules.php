<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_billing_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('subscription_billing_settings', 'registration_module_keys')) {
                $table->json('registration_module_keys')->nullable()->after('free_trial_days');
            }
        });

        $defaultRegistration = [
            'dashboard',
            'calendar',
            'bookings',
            'portals',
            'configuration',
            'billing',
        ];

        DB::table('subscription_billing_settings')->update([
            'registration_module_keys' => json_encode($defaultRegistration),
            'updated_at' => now(),
        ]);

        $now = now();
        $modules = [
            ['dashboard', 'Home', 'The merchant home dashboard.', 0, 1],
            ['calendar', 'Calendar', 'Availability calendar for rooms.', 0, 2],
            ['bookings', 'Bookings', 'Reservation list and booking actions.', 0, 3],
            ['discount', 'Discount', 'Discount codes for guests.', 99, 4],
            ['messages', 'Messages', 'Guest messaging.', 99, 5],
            ['customers', 'Customers', 'Guest profiles and stay history.', 149, 6],
            ['analytics', 'Analytics', 'Occupancy and revenue reports.', 199, 7],
            ['portals', 'Booking Portals', 'OTA channels and your direct booking website.', 0, 8],
            ['configuration', 'Configuration', 'Properties, rooms, and rates.', 0, 9],
            ['payment_gateway', 'Payment Gateway', 'Connect PayMongo, PayPal, or Paynamics for guest checkout.', 149, 10],
            ['billing', 'Billing', 'Subscription invoices, payments, and module activation.', 0, 11],
            ['advanced', 'Advanced', 'Profile, team users, and account settings.', 249, 12],
        ];

        foreach ($modules as [$key, $name, $description, $price, $order]) {
            $existing = DB::table('subscription_features')->where('key', $key)->first();
            if ($existing) {
                DB::table('subscription_features')->where('key', $key)->update([
                    'name' => $name,
                    'description' => $description,
                    'is_active' => true,
                    'sort_order' => $order,
                    'updated_at' => $now,
                ]);

                continue;
            }

            DB::table('subscription_features')->insert([
                'uuid' => (string) Str::uuid(),
                'key' => $key,
                'name' => $name,
                'description' => $description,
                'monthly_price' => $price,
                'currency' => 'PHP',
                'is_active' => true,
                'sort_order' => $order,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('subscription_features')->where('key', 'payment_gateway')->delete();
        DB::table('subscription_features')->where('key', 'billing')->delete();

        Schema::table('subscription_billing_settings', function (Blueprint $table): void {
            if (Schema::hasColumn('subscription_billing_settings', 'registration_module_keys')) {
                $table->dropColumn('registration_module_keys');
            }
        });
    }
};
