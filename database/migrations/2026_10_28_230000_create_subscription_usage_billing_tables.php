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
        Schema::create('subscription_features', function (Blueprint $table): void {
            $table->uuid('uuid')->primary();
            $table->string('key')->unique();
            $table->string('name');
            $table->string('description')->nullable();
            $table->decimal('monthly_price', 10, 2);
            $table->string('currency', 8)->default('PHP');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('subscription_feature_toggles', function (Blueprint $table): void {
            $table->uuid('uuid')->primary();
            $table->uuid('user_uuid');
            $table->string('feature_key');
            $table->boolean('enabled')->default(false);
            $table->decimal('price_at_activation', 10, 2)->default(0);
            $table->timestamp('enabled_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();

            $table->unique(['user_uuid', 'feature_key']);
        });

        Schema::create('subscription_usage_units', function (Blueprint $table): void {
            $table->uuid('uuid')->primary();
            $table->uuid('user_uuid');
            $table->string('resource_type', 32);
            $table->unsignedInteger('quantity')->default(0);
            $table->timestamps();

            $table->unique(['user_uuid', 'resource_type']);
        });

        $now = now();
        // [key, name, description, monthly_price, sort_order, is_active]
        $features = [
            ['dashboard', 'Home', 'The merchant home dashboard.', 0, 1, true],
            ['calendar', 'Calendar', 'Availability calendar for rooms.', 99, 2, true],
            ['bookings', 'Bookings', 'Reservation list and booking actions.', 149, 3, true],
            ['discount', 'Discount', 'Discount codes for guests.', 99, 4, true],
            ['messages', 'Messages', 'Guest messaging.', 99, 5, true],
            ['customers', 'Customers', 'Guest profiles and stay history.', 149, 6, true],
            ['analytics', 'Analytics', 'Occupancy and revenue reports.', 199, 7, true],
            ['portals', 'Booking Portals', 'OTA channels and your direct booking website.', 199, 8, true],
            ['configuration', 'Configuration', 'Properties, rooms, and rates.', 99, 9, true],
            ['payment_gateway', 'Payment Gateway', 'Connect PayMongo, PayPal, or Paynamics for guest checkout.', 149, 10, true],
            ['billing', 'Billing', 'Subscription invoices, payments, and module activation.', 0, 11, true],
            ['advanced', 'Advanced', 'Profile, team users, and account settings.', 249, 12, true],
            // Retired add-ons, kept inactive.
            ['sms_notifications', 'SMS Notifications', 'Text alerts for new bookings, check-in, and check-out.', 500, 1, false],
            ['advanced_analytics', 'Advanced Analytics', 'Extra revenue and occupancy reports on the analytics page.', 800, 2, false],
        ];

        foreach ($features as [$key, $name, $description, $price, $order, $isActive]) {
            DB::table('subscription_features')->insert([
                'uuid' => (string) Str::uuid(),
                'key' => $key,
                'name' => $name,
                'description' => $description,
                'monthly_price' => $price,
                'currency' => 'PHP',
                'is_active' => $isActive,
                'sort_order' => $order,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_usage_units');
        Schema::dropIfExists('subscription_feature_toggles');
        Schema::dropIfExists('subscription_features');
    }
};
