<?php

namespace Tests\Feature\Api;

use App\Models\BookingPortalConnection;
use App\Models\PartnerPortalIntegration;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

class AdminPartnerPortalTest extends ApiTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function testAdminCanListAndUpdatePartnerPortalApis(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/partner-portals')
            ->assertOk()
            ->assertJsonPath('integrations.0.portalKey', 'ticketoc')
            ->assertJsonStructure([
                'integrations' => [
                    ['portalKey', 'name', 'apiBaseUrl', 'isEnabled', 'isConfigured'],
                ],
            ]);

        $this->putJson('/api/v1/admin/partner-portals', [
            'integrations' => [
                [
                    'portalKey' => 'ticketoc',
                    'apiBaseUrl' => 'https://ticketoc.partners.test/api/v1',
                    'isEnabled' => true,
                ],
                [
                    'portalKey' => 'booking_com',
                    'apiBaseUrl' => 'https://booking.partners.test',
                    'isEnabled' => false,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('integrations.0.apiBaseUrl', 'https://ticketoc.partners.test/api/v1')
            ->assertJsonPath('integrations.1.isEnabled', false);

        $this->assertSame(
            'https://ticketoc.partners.test/api/v1',
            PartnerPortalIntegration::resolveBaseUrl('ticketoc')
        );
        $this->assertFalse(PartnerPortalIntegration::isEnabled('booking_com'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function testAdminCanSaveTicketocStayPartnerKeyAndConnect(): void
    {
        config(['services.ticketoc.ota_partner_key' => null]);
        $key = 'tkoc_admin_partner_key_value';
        $admin = User::factory()->create(['is_platform_admin' => true]);
        Sanctum::actingAs($admin);

        $saved = $this->putJson('/api/v1/admin/partner-portals', [
            'integrations' => [
                [
                    'portalKey' => 'ticketoc',
                    'apiBaseUrl' => 'https://ticketoc.partners.test/api/v1',
                    'isEnabled' => true,
                    'stayPartnerKey' => $key,
                ],
            ],
        ])->assertOk();

        $saved->assertJsonPath('integrations.0.stayPartnerKeySet', true);
        $saved->assertJsonPath('integrations.0.stayStatus', 'saved');
        $saved->assertJsonPath('integrations.0.stayPartnerKeyPrefix', 'tkoc_admin_p');
        $this->assertStringNotContainsString($key, $saved->getContent());

        $this->withHeader('X-Partner-Key', $key)
            ->getJson('/api/v1/partners/ticketoc/ping')
            ->assertOk()
            ->assertJsonPath('platform', 'hofros');

        $kept = $this->putJson('/api/v1/admin/partner-portals', [
            'integrations' => [
                [
                    'portalKey' => 'ticketoc',
                    'apiBaseUrl' => 'https://ticketoc.partners.test/api/v1',
                    'isEnabled' => true,
                ],
            ],
        ])->assertOk();
        $kept->assertJsonPath('integrations.0.stayPartnerKeySet', true);
        $this->assertSame($key, PartnerPortalIntegration::forPortal('ticketoc')?->storedOtaPartnerKey());

        Http::fake([
            'https://ticketoc.partners.test/api/v1/integrations/stay/ping' => Http::sequence()
                ->push(['ok' => true, 'platform' => 'ticketoc'], 200)
                ->push(['message' => 'This Stay integration is disconnected.'], 409)
                ->push(['message' => 'Unauthorized.'], 401),
        ]);

        $this->postJson('/api/v1/admin/partner-portals/ticketoc/stay/connect', [
            'apiBaseUrl' => 'https://ticketoc.partners.test/api/v1',
        ])
            ->assertOk()
            ->assertJsonPath('integration.stayStatus', 'connected')
            ->assertJsonPath('message', 'Ticketoc Stay accepted the partner key. Hofros rooms can be sold on Ticketoc.');

        $this->postJson('/api/v1/admin/partner-portals/ticketoc/stay/connect', [
            'apiBaseUrl' => 'https://ticketoc.partners.test/api/v1',
            'stayPartnerKey' => $key,
        ])
            ->assertOk()
            ->assertJsonPath('integration.stayStatus', 'ready');

        $this->postJson('/api/v1/admin/partner-portals/ticketoc/stay/connect', [
            'apiBaseUrl' => 'https://ticketoc.partners.test/api/v1',
            'stayPartnerKey' => 'tkoc_wrong_partner_key_value',
        ])
            ->assertStatus(422)
            ->assertJsonPath('integration.stayStatus', 'error');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function testWaitingStayBecomesConnectedWhenTicketocAcceptsTheKey(): void
    {
        config(['services.ticketoc.ota_partner_key' => null]);
        $key = 'tkoc_admin_partner_key_value';
        $admin = User::factory()->create(['is_platform_admin' => true]);
        Sanctum::actingAs($admin);

        $this->putJson('/api/v1/admin/partner-portals', [
            'integrations' => [[
                'portalKey' => 'ticketoc',
                'apiBaseUrl' => 'https://ticketoc.partners.test/api/v1',
                'isEnabled' => true,
                'stayPartnerKey' => $key,
            ]],
        ])->assertOk();

        PartnerPortalIntegration::forPortal('ticketoc')?->markStay('ready', null);

        Http::fake([
            'https://ticketoc.partners.test/api/v1/integrations/stay/ping' => Http::response(['ok' => true, 'platform' => 'ticketoc'], 200),
        ]);

        $this->getJson('/api/v1/admin/partner-portals')
            ->assertOk()
            ->assertJsonPath('integrations.0.stayStatus', 'connected');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function testTicketocConnectPingMarksHofrosStayConnected(): void
    {
        config(['services.ticketoc.ota_partner_key' => null]);
        $key = 'tkoc_admin_partner_key_value';
        $admin = User::factory()->create(['is_platform_admin' => true]);
        Sanctum::actingAs($admin);

        $this->putJson('/api/v1/admin/partner-portals', [
            'integrations' => [[
                'portalKey' => 'ticketoc',
                'apiBaseUrl' => 'https://ticketoc.partners.test/api/v1',
                'isEnabled' => true,
                'stayPartnerKey' => $key,
            ]],
        ])->assertOk()
            ->assertJsonPath('integrations.0.stayStatus', 'saved');

        $this->withHeader('X-Partner-Key', $key)
            ->withHeader('X-Stay-Link', 'connect')
            ->getJson('/api/v1/partners/ticketoc/ping')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(
            'connected',
            PartnerPortalIntegration::forPortal('ticketoc')?->toAdminArray()['stayStatus'] ?? null,
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function testMerchantCannotAccessPartnerPortalAdmin(): void
    {
        $this->authenticate(User::factory()->create(['is_platform_admin' => false]));

        $this->getJson('/api/v1/admin/partner-portals')->assertForbidden();
        $this->postJson('/api/v1/admin/partner-portals/ticketoc/stay/connect', [])->assertForbidden();
        $this->postJson('/api/v1/admin/partner-portals/ticketoc/cancel')->assertForbidden();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function testAdminCanCancelAPartnerIntegration(): void
    {
        config(['services.ticketoc.ota_partner_key' => null]);
        $key = 'tkoc_admin_partner_key_value';
        $admin = User::factory()->create(['is_platform_admin' => true]);
        Sanctum::actingAs($admin);

        $merchant = User::factory()->create();
        BookingPortalConnection::query()->create([
            'user_uuid' => $merchant->uuid,
            'portal_key' => 'ticketoc',
            'is_connected' => true,
            'is_active' => true,
            'external_organization_uuid' => '019f8fc1-30b0-7361-962f-88ac2bda3e10',
        ]);

        $this->putJson('/api/v1/admin/partner-portals', [
            'integrations' => [[
                'portalKey' => 'ticketoc',
                'apiBaseUrl' => 'https://ticketoc.partners.test/api/v1',
                'isEnabled' => true,
                'stayPartnerKey' => $key,
            ]],
        ])->assertOk();

        $this->postJson('/api/v1/admin/partner-portals/ticketoc/cancel')
            ->assertOk()
            ->assertJsonPath('message', 'Ticketoc integration cancelled.')
            ->assertJsonPath('integrations.0.portalKey', 'ticketoc')
            ->assertJsonPath('integrations.0.isEnabled', false)
            ->assertJsonPath('integrations.0.apiBaseUrl', null)
            ->assertJsonPath('integrations.0.stayPartnerKeySet', false)
            ->assertJsonPath('integrations.0.stayStatus', 'missing');

        $this->assertNull(PartnerPortalIntegration::forPortal('ticketoc')?->storedOtaPartnerKey());

        $connection = BookingPortalConnection::query()
            ->where('user_uuid', $merchant->uuid)
            ->where('portal_key', 'ticketoc')
            ->first();
        $this->assertNotNull($connection);
        $this->assertFalse($connection->is_connected);
        $this->assertFalse($connection->is_active);
        $this->assertNull($connection->external_organization_uuid);

        $this->withHeader('X-Partner-Key', $key)
            ->getJson('/api/v1/partners/ticketoc/ping')
            ->assertNotFound();
    }
}
