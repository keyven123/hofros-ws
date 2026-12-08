<?php

namespace Tests\Feature\Api;

use App\Http\Repositories\BookingPortalRepository;
use App\Models\BookingPortalConnection;
use App\Models\PartnerPortalIntegration;
use App\Models\Property;
use App\Models\Unit;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class TicketocPortalConnectionTest extends ApiTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function testTicketocConnectRequiresMerchantId(): void
    {
        $this->authenticate();

        $this->postJson('/api/v1/booking-portals/ticketoc/connect', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['merchant_id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function testTicketocChannelOffersDedicatedConnectAction(): void
    {
        $this->authenticate();

        $this->getJson('/api/v1/booking-portals')
            ->assertOk()
            ->assertJsonFragment([
                'id' => 'ticketoc',
                'disconnectedActionKind' => 'open_ticketoc_connect',
            ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function testTicketocSettingsAndConnectFlow(): void
    {
        $this->authenticate();
        $merchantId = (string) Str::uuid();

        config([
            'services.ticketoc.base_url' => 'https://ticketoc.test/api/v1',
            'services.ticketoc.ota_partner_key' => 'tkoc_test_partner_key_1234567890',
        ]);
        PartnerPortalIntegration::forPortal('ticketoc')?->update([
            'api_base_url' => 'https://ticketoc.test/api/v1',
            'is_enabled' => true,
        ]);

        Http::fake([
            'https://ticketoc.test/api/v1/integrations/stay/organizations/'.$merchantId => Http::response([
                'ok' => true,
                'data' => [
                    'uuid' => $merchantId,
                    'name' => 'Ticketoc Merchant',
                ],
            ]),
            'https://ticketoc.test/api/v1/integrations/stay/inventory' => Http::response([
                'ok' => true,
                'result' => ['properties' => 1, 'rooms' => 1, 'blocks' => 0],
            ]),
        ]);

        $property = Property::factory()->create([
            'user_uuid' => $this->authUser->uuid,
            'property_name' => 'Harbor House',
        ]);
        Unit::factory()->create([
            'user_uuid' => $this->authUser->uuid,
            'property_uuid' => $property->uuid,
            'name' => 'Deluxe Room',
        ]);

        $this->getJson('/api/v1/booking-portals/ticketoc/settings')
            ->assertOk()
            ->assertJsonPath('settings.isConnected', false)
            ->assertJsonPath('settings.apiConfigured', true)
            ->assertJsonPath('channel.disconnectedActionKind', 'open_ticketoc_connect');

        $this->postJson('/api/v1/booking-portals/ticketoc/test', [
            'merchant_id' => $merchantId,
        ])
            ->assertOk()
            ->assertJsonPath('result.ok', true)
            ->assertJsonPath('result.merchantId', $merchantId)
            ->assertJsonPath('result.organizationName', 'Ticketoc Merchant')
            ->assertJsonPath('result.listingCount', 1);

        $this->postJson('/api/v1/booking-portals/ticketoc/connect', [
            'merchant_id' => $merchantId,
        ])
            ->assertOk()
            ->assertJsonPath('settings.isConnected', true)
            ->assertJsonPath('settings.merchantId', $merchantId)
            ->assertJsonPath('settings.organizationName', 'Ticketoc Merchant')
            ->assertJsonPath('settings.listingCount', 0)
            ->assertJsonPath('channel.isConnected', true);

        $this->assertDatabaseHas('booking_portal_connections', [
            'user_uuid' => $this->authUser->uuid,
            'portal_key' => BookingPortalRepository::TICKETOC_KEY,
            'is_connected' => 1,
            'listing_count' => 0,
            'external_organization_uuid' => $merchantId,
        ]);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/inventory'));

        $this->postJson('/api/v1/booking-portals/'.BookingPortalRepository::TICKETOC_KEY.'/sync')
            ->assertOk()
            ->assertJsonPath('channel.isConnected', true);

        $this->postJson('/api/v1/booking-portals/ticketoc/disconnect')
            ->assertOk()
            ->assertJsonPath('settings.isConnected', false);

        $row = BookingPortalConnection::query()
            ->where('user_uuid', $this->authUser->uuid)
            ->where('portal_key', BookingPortalRepository::TICKETOC_KEY)
            ->first();

        $this->assertNotNull($row);
        $this->assertFalse((bool) $row->is_connected);
        $this->assertNull($row->external_api_secret);
        $this->assertNull($row->external_organization_uuid);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function testTicketocMapsExistingRoomsInsteadOfCreatingThem(): void
    {
        $this->authenticate();
        $merchantId = (string) Str::uuid();
        $stayUnitId = (string) Str::uuid();

        config([
            'services.ticketoc.base_url' => 'https://ticketoc.test/api/v1',
            'services.ticketoc.ota_partner_key' => 'tkoc_test_partner_key_1234567890',
        ]);
        PartnerPortalIntegration::forPortal('ticketoc')?->update([
            'api_base_url' => 'https://ticketoc.test/api/v1',
            'is_enabled' => true,
        ]);

        $property = Property::factory()->create([
            'user_uuid' => $this->authUser->uuid,
            'property_name' => 'Harbor House',
        ]);
        $unit = Unit::factory()->create([
            'user_uuid' => $this->authUser->uuid,
            'property_uuid' => $property->uuid,
            'name' => 'Deluxe Room',
        ]);

        Http::fake([
            'https://ticketoc.test/api/v1/integrations/stay/organizations/'.$merchantId => Http::response([
                'ok' => true,
                'data' => ['uuid' => $merchantId, 'name' => 'Ticketoc Merchant'],
            ]),
            'https://ticketoc.test/api/v1/integrations/stay/organizations/'.$merchantId.'/rooms' => Http::sequence()
                ->push([
                    'ok' => true,
                    'data' => [
                        'rooms' => [[
                            'stay_uuid' => (string) Str::uuid(),
                            'stay_name' => 'Azure Hotel',
                            'stay_status' => 'published',
                            'unit_uuid' => $stayUnitId,
                            'unit_name' => 'Deluxe',
                            'price_per_night' => '1850.00',
                            'currency' => 'PHP',
                            'hofros_unit_id' => null,
                        ]],
                    ],
                ])
                ->push([
                    'ok' => true,
                    'data' => [
                        'rooms' => [[
                            'stay_name' => 'Azure Hotel',
                            'unit_uuid' => $stayUnitId,
                            'unit_name' => 'Deluxe',
                            'hofros_unit_id' => $unit->uuid,
                        ]],
                    ],
                ]),
            'https://ticketoc.test/api/v1/integrations/stay/organizations/'.$merchantId.'/room-mappings' => Http::response([
                'ok' => true,
                'result' => ['mapped' => 1],
                'data' => [
                    'rooms' => [[
                        'stay_name' => 'Azure Hotel',
                        'unit_uuid' => $stayUnitId,
                        'unit_name' => 'Deluxe',
                        'hofros_unit_id' => $unit->uuid,
                    ]],
                ],
            ]),
        ]);

        $this->postJson('/api/v1/booking-portals/ticketoc/connect', [
            'merchant_id' => $merchantId,
        ])->assertOk();

        $this->getJson('/api/v1/booking-portals/ticketoc/rooms')
            ->assertOk()
            ->assertJsonPath('hofrosRooms.0.name', 'Deluxe Room')
            ->assertJsonPath('hofrosRooms.0.propertyName', 'Harbor House')
            ->assertJsonPath('ticketocRooms.0.stayName', 'Azure Hotel')
            ->assertJsonPath('ticketocRooms.0.unitName', 'Deluxe');

        $this->putJson('/api/v1/booking-portals/ticketoc/room-mappings', [
            'mappings' => [[
                'hofros_unit_id' => $unit->uuid,
                'hofros_property_id' => $property->uuid,
                'stay_unit_uuid' => $stayUnitId,
            ]],
        ])->assertOk()
            ->assertJsonPath('mapped', 1)
            ->assertJsonPath('settings.listingCount', 1)
            ->assertJsonPath('ticketocRooms.0.hofrosUnitId', $unit->uuid);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/inventory'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/room-mappings') && $request->method() === 'PUT');
    }
}
