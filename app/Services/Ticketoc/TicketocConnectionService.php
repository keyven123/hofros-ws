<?php

namespace App\Services\Ticketoc;

use App\Http\Repositories\BookingPortalRepository;
use App\Models\BookingPortalConnection;
use App\Models\PartnerPortalIntegration;
use App\Models\Unit;
use App\Models\UnitRateInterval;
use App\Support\UnitStayPricing;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class TicketocConnectionService
{
    public function __construct(
        private BookingPortalRepository $portalRepository,
        private HofrosRoomCatalog $rooms,
        private TicketocStayConnectionService $stay,
    ) {
    }

    public function resolvePlatformBaseUrl(): string
    {
        if (! PartnerPortalIntegration::isEnabled(BookingPortalRepository::TICKETOC_KEY)) {
            throw new RuntimeException('Ticketoc partner integration is disabled by the platform admin.');
        }

        $baseUrl = PartnerPortalIntegration::resolveBaseUrl(BookingPortalRepository::TICKETOC_KEY);
        if ($baseUrl === null || $baseUrl === '') {
            throw new RuntimeException('Ticketoc API base URL is not configured. Ask a Hofros admin to set it under Partner integrations.');
        }

        return $baseUrl;
    }

    /**
     * @return array{ok: bool, organizationUuid: string, organizationName: ?string, listingCount: int, merchantId: string, baseUrl: string}
     */
    public function test(string $userUuid, string $merchantId): array
    {
        $this->assertStayReady();
        $merchantId = $this->normalizeMerchantId($merchantId);
        $baseUrl = $this->resolvePlatformBaseUrl();
        $resolved = $this->resolveOrganization($baseUrl, $merchantId);

        return [
            'ok' => true,
            'organizationUuid' => $merchantId,
            'organizationName' => $resolved['name'],
            'listingCount' => $this->roomCount($userUuid),
            'merchantId' => $merchantId,
            'baseUrl' => $baseUrl,
        ];
    }

    public function connect(string $userUuid, string $merchantId): BookingPortalConnection
    {
        $this->assertStayReady();
        $merchantId = $this->normalizeMerchantId($merchantId);
        $baseUrl = $this->resolvePlatformBaseUrl();
        $resolved = $this->resolveOrganization($baseUrl, $merchantId);

        $row = $this->portalRepository->ticketocRow($userUuid);

        $meta = is_array($row->connection_meta) ? $row->connection_meta : [];
        $meta['environment'] = str_contains(strtolower($baseUrl), 'localhost') || str_contains(strtolower($baseUrl), '127.0.0.1')
            ? 'testing'
            : 'production';
        $meta['last_validated_at'] = now()->toIso8601String();
        $meta['last_error'] = null;

        $row->update([
            'is_connected' => true,
            'is_active' => true,
            'listing_count' => 0,
            'last_synced_at' => now(),
            'has_sync_issue' => false,
            'external_base_url' => $baseUrl,
            'external_merchant_email' => null,
            'external_api_secret' => null,
            'external_access_token' => null,
            'external_token_expires_at' => null,
            'external_organization_uuid' => $merchantId,
            'external_organization_name' => $resolved['name'],
            'connection_meta' => $meta,
        ]);

        return $row->fresh();
    }

    public function disconnect(string $userUuid): BookingPortalConnection
    {
        $row = $this->portalRepository->ticketocRow($userUuid);

        $meta = is_array($row->connection_meta) ? $row->connection_meta : [];
        $meta['last_error'] = null;
        $meta['disconnected_at'] = now()->toIso8601String();

        $row->update([
            'is_connected' => false,
            'is_active' => false,
            'listing_count' => 0,
            'has_sync_issue' => false,
            'external_base_url' => null,
            'external_merchant_email' => null,
            'external_api_secret' => null,
            'external_access_token' => null,
            'external_token_expires_at' => null,
            'external_organization_uuid' => null,
            'external_organization_name' => null,
            'connection_meta' => $meta,
        ]);

        return $row->fresh();
    }

    public function sync(string $userUuid): BookingPortalConnection
    {
        $row = $this->portalRepository->ticketocRow($userUuid);
        if (! $row->is_connected) {
            throw new RuntimeException('Connect Ticketoc before syncing.');
        }

        $organizationUuid = $this->normalizeMerchantId((string) $row->external_organization_uuid);
        if ($organizationUuid === '') {
            throw new RuntimeException('Ticketoc merchant ID is missing. Reconnect the integration.');
        }

        try {
            $baseUrl = $this->resolvePlatformBaseUrl();
            $resolved = $this->resolveOrganization($baseUrl, $organizationUuid);

            $meta = is_array($row->connection_meta) ? $row->connection_meta : [];
            $meta['last_validated_at'] = now()->toIso8601String();
            $meta['last_error'] = null;

            $row->update([
                'last_synced_at' => now(),
                'has_sync_issue' => false,
                'external_base_url' => $baseUrl,
                'external_merchant_email' => null,
                'external_api_secret' => null,
                'external_access_token' => null,
                'external_token_expires_at' => null,
                'external_organization_uuid' => $organizationUuid,
                'external_organization_name' => $resolved['name'] ?: $row->external_organization_name,
                'connection_meta' => $meta,
            ]);
        } catch (RuntimeException $e) {
            $meta = is_array($row->connection_meta) ? $row->connection_meta : [];
            $meta['last_error'] = $e->getMessage();
            $row->update([
                'has_sync_issue' => true,
                'connection_meta' => $meta,
            ]);
            throw $e;
        }

        return $row->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function settingsPayload(BookingPortalConnection $row): array
    {
        $meta = is_array($row->connection_meta) ? $row->connection_meta : [];
        $platformBaseUrl = PartnerPortalIntegration::resolveBaseUrl(BookingPortalRepository::TICKETOC_KEY);
        $platformEnabled = PartnerPortalIntegration::isEnabled(BookingPortalRepository::TICKETOC_KEY);

        return [
            'portalKey' => BookingPortalRepository::TICKETOC_KEY,
            'isConnected' => (bool) $row->is_connected,
            'isActive' => (bool) $row->is_active,
            'apiConfigured' => $platformEnabled && filled($platformBaseUrl),
            'platformEnabled' => $platformEnabled,
            'stayConnected' => filled(PartnerPortalIntegration::forPortal(BookingPortalRepository::TICKETOC_KEY)?->otaPartnerKey()),
            'merchantId' => $row->external_organization_uuid,
            'organizationUuid' => $row->external_organization_uuid,
            'organizationName' => $row->external_organization_name,
            'listingCount' => (int) $row->listing_count,
            'lastSync' => $row->last_synced_at?->toIso8601String(),
            'hasSyncIssue' => (bool) $row->has_sync_issue,
            'lastError' => $meta['last_error'] ?? null,
            'environment' => $meta['environment'] ?? null,
            'lastValidatedAt' => $meta['last_validated_at'] ?? null,
        ];
    }

    private function assertStayReady(): void
    {
        $key = PartnerPortalIntegration::forPortal(BookingPortalRepository::TICKETOC_KEY)?->otaPartnerKey();
        if (! filled($key)) {
            throw new RuntimeException('Ticketoc Stay is not connected yet. Ask a Hofros admin to connect Stay under Partner integrations.');
        }
    }

    private function normalizeMerchantId(string $merchantId): string
    {
        return strtolower(trim($merchantId));
    }

    /**
     * @return array{name: ?string}
     */
    private function resolveOrganization(string $baseUrl, string $merchantId): array
    {
        $this->assertStayReady();
        $key = (string) PartnerPortalIntegration::forPortal(BookingPortalRepository::TICKETOC_KEY)?->otaPartnerKey();

        try {
            $response = Http::acceptJson()
                ->timeout(12)
                ->withToken($key)
                ->withHeaders(['X-Partner-Key' => $key])
                ->get($this->stay->organizationUrl($baseUrl, $merchantId));
        } catch (ConnectionException) {
            throw new RuntimeException('Ticketoc Stay could not be reached.');
        }

        if ($response->status() === 404) {
            throw new RuntimeException('Ticketoc merchant ID was not found. Use the organization UUID from Ticketoc.');
        }

        if ($response->status() === 401) {
            throw new RuntimeException('Ticketoc rejected the Stay partner key. Ask a Hofros admin to save the same key and connect again.');
        }

        if ($response->status() === 409) {
            throw new RuntimeException('Ticketoc Stay is still disconnected. Ask a Hofros admin to click Connect Stay, then try again.');
        }

        if ($response->failed()) {
            $message = trim((string) ($response->json('message') ?: 'Could not verify the Ticketoc merchant ID.'));
            throw new RuntimeException($message);
        }

        $data = is_array($response->json('data')) ? $response->json('data') : (is_array($response->json()) ? $response->json() : []);
        $name = isset($data['name']) ? trim((string) $data['name']) : null;

        return [
            'name' => $name !== '' ? $name : null,
        ];
    }

    private function roomCount(string $userUuid): int
    {
        $count = 0;
        foreach ($this->rooms->forUser($userUuid) as $property) {
            $count += count(is_array($property['units'] ?? null) ? $property['units'] : []);
        }

        return $count;
    }

    /**
     * Hofros rooms for this account, plus the Ticketoc Stay rooms the merchant created.
     *
     * @return array{hofrosRooms: list<array<string, mixed>>, ticketocRooms: list<array<string, mixed>>}
     */
    public function roomCatalog(string $userUuid): array
    {
        $row = $this->connectedRow($userUuid);
        $merchantId = $this->normalizeMerchantId((string) $row->external_organization_uuid);
        $remote = $this->fetchTicketocRooms($this->resolvePlatformBaseUrl(), $merchantId);

        return [
            'hofrosRooms' => $this->localRooms($userUuid),
            'ticketocRooms' => array_map(fn (array $room) => [
                'stayUuid' => $room['stay_uuid'] ?? null,
                'stayName' => (string) ($room['stay_name'] ?? ''),
                'stayStatus' => $room['stay_status'] ?? null,
                'unitUuid' => $room['unit_uuid'] ?? null,
                'unitName' => (string) ($room['unit_name'] ?? ''),
                'pricePerNight' => $room['price_per_night'] ?? null,
                'currency' => $room['currency'] ?? null,
                'hofrosUnitId' => $room['hofros_unit_id'] ?? null,
            ], $remote),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $mappings
     * @return array{hofrosRooms: list<array<string, mixed>>, ticketocRooms: list<array<string, mixed>>, mapped: int}
     */
    public function saveRoomMappings(string $userUuid, array $mappings): array
    {
        $row = $this->connectedRow($userUuid);
        $merchantId = $this->normalizeMerchantId((string) $row->external_organization_uuid);
        $this->assertOwnedUnits($userUuid, $mappings);

        $payload = [];
        foreach ($mappings as $mapping) {
            if (! is_array($mapping)) {
                continue;
            }
            $hofrosUnitId = strtolower((string) ($mapping['hofros_unit_id'] ?? ''));
            $linked = filled($mapping['stay_unit_uuid'] ?? null);
            $rates = $linked
                ? $this->ticketocRatePayload($hofrosUnitId)
                : ['price_per_night' => null, 'rate_intervals' => null];
            $payload[] = [
                'stay_unit_uuid' => $linked ? strtolower((string) $mapping['stay_unit_uuid']) : null,
                'hofros_unit_id' => $hofrosUnitId,
                'hofros_property_id' => filled($mapping['hofros_property_id'] ?? null) ? (string) $mapping['hofros_property_id'] : null,
                'price_per_night' => $rates['price_per_night'],
                'rate_intervals' => $rates['rate_intervals'],
                'specs' => $linked ? $this->ticketocSpecPayload($hofrosUnitId) : null,
            ];
        }

        try {
            $response = $this->ticketocRequest()
                ->put($this->stay->roomMappingsUrl($this->resolvePlatformBaseUrl(), $merchantId), [
                    'mappings' => $payload,
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Ticketoc Stay could not be reached.');
        }
        $this->throwUnlessTicketocOk($response, 'Ticketoc did not save the room mapping.');

        $mapped = (int) ($response->json('result.mapped') ?? 0);
        $row->update([
            'listing_count' => $mapped,
            'last_synced_at' => now(),
            'has_sync_issue' => false,
        ]);

        $catalog = $this->roomCatalog($userUuid);
        $catalog['mapped'] = $mapped;

        return $catalog;
    }

    private function connectedRow(string $userUuid): BookingPortalConnection
    {
        $row = $this->portalRepository->ticketocRow($userUuid);
        if (! $row->is_connected || blank($row->external_organization_uuid)) {
            throw new RuntimeException('Connect Ticketoc before mapping rooms.');
        }

        return $row;
    }

    /**
     * @param  list<array<string, mixed>>  $mappings
     */
    private function assertOwnedUnits(string $userUuid, array $mappings): void
    {
        $ids = [];
        foreach ($mappings as $mapping) {
            if (! is_array($mapping)) {
                continue;
            }
            $id = strtolower(trim((string) ($mapping['hofros_unit_id'] ?? '')));
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }

        $owned = Unit::query()
            ->where('user_uuid', $userUuid)
            ->whereIn('uuid', $ids)
            ->pluck('uuid')
            ->map(fn ($uuid) => strtolower((string) $uuid))
            ->all();

        if (count($owned) !== count($ids)) {
            throw new RuntimeException('Choose rooms from this Hofros account.');
        }
    }

    /**
     * Guest, bedroom, and bed counts Ticketoc should show for a linked room.
     *
     * @return array{type: ?string, details: ?string, max_guests: int, bedrooms: int, beds: int}|null
     */
    private function ticketocSpecPayload(string $unitId): ?array
    {
        $unit = Unit::query()->where('uuid', $unitId)->first();
        if (! $unit instanceof Unit) {
            return null;
        }

        return [
            'type' => $unit->type,
            'details' => $unit->details,
            'max_guests' => (int) $unit->max_guests,
            'bedrooms' => (int) $unit->bedrooms,
            'beds' => (int) $unit->beds,
        ];
    }

    /**
     * Nightly amount Hofros shows for this room, plus the base-rate intervals behind it.
     *
     * @return array{price_per_night: float|null, rate_intervals: list<array<string, mixed>>|null}
     */
    private function ticketocRatePayload(string $unitId): array
    {
        $unit = Unit::query()->with('rateIntervals')->where('uuid', $unitId)->first();
        if (! $unit instanceof Unit) {
            return ['price_per_night' => null, 'rate_intervals' => null];
        }

        $intervals = [];
        foreach ($unit->rateIntervals as $interval) {
            if (! $interval instanceof UnitRateInterval || $interval->start_date === null || $interval->end_date === null) {
                continue;
            }
            $days = is_array($interval->days_of_week) ? $interval->days_of_week : [];
            $stored = is_array($interval->day_prices) ? $interval->day_prices : [];
            $base = round((float) $interval->base_price, 2);
            $prices = [];
            foreach (UnitStayPricing::DAY_KEYS as $key) {
                if (empty($days[$key])) {
                    $prices[$key] = null;
                    continue;
                }
                $prices[$key] = array_key_exists($key, $stored) && is_numeric($stored[$key])
                    ? round((float) $stored[$key], 2)
                    : $base;
            }
            $intervals[] = [
                'name' => $interval->name ?: 'Hofros',
                'start_date' => $interval->start_date->toDateString(),
                'end_date' => $interval->end_date->toDateString(),
                'min_los' => $interval->min_los,
                'max_los' => $interval->max_los,
                'closed_to_arrival' => (bool) $interval->closed_to_arrival,
                'closed_to_departure' => (bool) $interval->closed_to_departure,
                'prices' => $prices,
            ];
        }

        return [
            'price_per_night' => UnitStayPricing::displayMinNightlyForPortal($unit),
            'rate_intervals' => $intervals,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function localRooms(string $userUuid): array
    {
        $rooms = [];
        foreach ($this->rooms->forUser($userUuid) as $property) {
            $units = is_array($property['units'] ?? null) ? $property['units'] : [];
            foreach ($units as $unit) {
                if (! is_array($unit)) {
                    continue;
                }
                $rooms[] = [
                    'id' => $unit['id'] ?? null,
                    'name' => $unit['name'] ?? '',
                    'propertyId' => $property['id'] ?? null,
                    'propertyName' => $property['name'] ?? '',
                ];
            }
        }

        return $rooms;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchTicketocRooms(string $baseUrl, string $merchantId): array
    {
        try {
            $response = $this->ticketocRequest()->get($this->stay->organizationRoomsUrl($baseUrl, $merchantId));
        } catch (ConnectionException) {
            throw new RuntimeException('Ticketoc Stay could not be reached.');
        }
        $this->throwUnlessTicketocOk($response, 'Could not load Ticketoc Stay rooms.');
        $rooms = $response->json('data.rooms');

        return is_array($rooms) ? array_values(array_filter($rooms, 'is_array')) : [];
    }

    private function ticketocRequest(): \Illuminate\Http\Client\PendingRequest
    {
        $this->assertStayReady();
        $key = (string) PartnerPortalIntegration::forPortal(BookingPortalRepository::TICKETOC_KEY)?->otaPartnerKey();

        return Http::acceptJson()
            ->asJson()
            ->timeout(20)
            ->withToken($key)
            ->withHeaders(['X-Partner-Key' => $key]);
    }

    private function throwUnlessTicketocOk(\Illuminate\Http\Client\Response $response, string $fallback): void
    {
        if ($response->status() === 409) {
            throw new RuntimeException('Ticketoc Stay is still disconnected. Ask a Hofros admin to click Connect Stay, then try again.');
        }
        if ($response->status() === 401) {
            throw new RuntimeException('Ticketoc rejected the Stay partner key. Ask a Hofros admin to save the same key and connect again.');
        }
        if ($response->status() === 404) {
            throw new RuntimeException('Ticketoc merchant ID was not found. Use the organization UUID from Ticketoc.');
        }
        if ($response->failed()) {
            $message = trim((string) ($response->json('message') ?: $fallback));
            throw new RuntimeException($message);
        }
    }
}
