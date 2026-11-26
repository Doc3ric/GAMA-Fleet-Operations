<?php

namespace App\Services;

use App\Models\Location;
use App\Models\TelemetryEvent;

class TelemetryEventLocationResolver
{
    public function __construct(private GeocodingService $geocoding) {}

    public function hasValidGpsFix(TelemetryEvent $event): bool
    {
        return $event->latitude !== null
            && $event->longitude !== null
            && abs($event->latitude) <= 90
            && abs($event->longitude) <= 180
            && ! ($event->latitude == 0.0 && $event->longitude == 0.0);
    }

    public function resolve(TelemetryEvent $event): ?string
    {
        if (filled($event->address)) {
            return $event->address;
        }

        if (! $this->hasValidGpsFix($event)) {
            return null;
        }

        $nearbyLocation = $this->nearbyFleetLocation($event->latitude, $event->longitude);
        if ($nearbyLocation !== null) {
            $event->update(['address' => $nearbyLocation]);

            return $nearbyLocation;
        }

        $place = $this->geocoding->reverse($event->latitude, $event->longitude);
        if ($place === null) {
            return null;
        }

        $name = trim((string) ($place['title'] ?? ''));
        $address = trim((string) ($place['address'] ?? ''));
        $locationName = implode(', ', array_unique(array_filter([$name, $address])));
        if ($locationName === '') {
            return null;
        }

        $event->update(['address' => $locationName]);

        return $locationName;
    }

    private function nearbyFleetLocation(float $latitude, float $longitude): ?string
    {
        $nearestName = null;
        $nearestDistance = 100.0;

        $locations = Location::query()
            ->where('status', Location::STATUS_ACTIVE)
            ->whereBetween('latitude', [$latitude - 0.001, $latitude + 0.001])
            ->whereBetween('longitude', [$longitude - 0.001, $longitude + 0.001])
            ->get(['official_name', 'latitude', 'longitude']);

        foreach ($locations as $location) {
            $latitudeDifference = deg2rad($location->latitude - $latitude);
            $longitudeDifference = deg2rad($location->longitude - $longitude);
            $haversine = sin($latitudeDifference / 2) ** 2
                + cos(deg2rad($latitude)) * cos(deg2rad($location->latitude)) * sin($longitudeDifference / 2) ** 2;
            $distance = 6371000 * 2 * asin(min(1, sqrt($haversine)));

            if ($distance < $nearestDistance) {
                $nearestName = $location->official_name;
                $nearestDistance = $distance;
            }
        }

        return $nearestName;
    }
}
