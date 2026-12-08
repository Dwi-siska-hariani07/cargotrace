<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WeatherService
{
    private const ENDPOINT = 'https://api.open-meteo.com/v1/forecast';

    /**
     * Fetch current weather at given coordinates using Open-Meteo API.
     * Includes timeout, error fallback, and safe response handling.
     */
    public function getWeather(float $latitude, float $longitude): array
    {
        try {
            $response = Http::timeout(2.5)->get(self::ENDPOINT, $this->buildQuery($latitude, $longitude));

            if ($response->successful()) {
                return $this->formatSuccess($response->json('current') ?? []);
            }
        } catch (\Exception $e) {
            Log::warning("Weather API request failed for [{$latitude}, {$longitude}]: " . $e->getMessage());
        }

        return $this->offlineFallback();
    }

    /**
     * Fetch weather for multiple named points concurrently via Http::pool.
     *
     * @param  array<string, array{0: float, 1: float}|null>  $points
     * @return array<string, array|null>
     */
    public function getWeatherBatch(array $points): array
    {
        $coordMap = [];
        $keyByCoord = [];

        foreach ($points as $key => $coords) {
            if ($coords === null) {
                $coordMap[$key] = null;
                continue;
            }
            $coordKey = round((float) $coords[0], 4) . ',' . round((float) $coords[1], 4);
            $coordMap[$key] = $coordKey;
            $keyByCoord[$coordKey] ??= [(float) $coords[0], (float) $coords[1]];
        }

        $uniqueResults = [];
        if ($keyByCoord !== []) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($keyByCoord) {
                    foreach ($keyByCoord as $coordKey => $coords) {
                        $pool->as($coordKey)->timeout(2.5)->get(self::ENDPOINT, $this->buildQuery($coords[0], $coords[1]));
                    }
                });

                foreach ($keyByCoord as $coordKey => $coords) {
                    $resp = $responses[$coordKey] ?? null;
                    if ($resp instanceof \Illuminate\Http\Client\Response && $resp->successful()) {
                        $uniqueResults[$coordKey] = $this->formatSuccess($resp->json('current') ?? []);
                    } else {
                        $uniqueResults[$coordKey] = $this->offlineFallback();
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Weather API batch request failed: ' . $e->getMessage());
                foreach ($keyByCoord as $coordKey => $coords) {
                    $uniqueResults[$coordKey] = $this->offlineFallback();
                }
            }
        }

        $results = [];
        foreach ($coordMap as $key => $coordKey) {
            $results[$key] = $coordKey === null ? null : ($uniqueResults[$coordKey] ?? $this->offlineFallback());
        }

        return $results;
    }

    private function buildQuery(float $latitude, float $longitude): array
    {
        return [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'current' => 'temperature_2m,relative_humidity_2m,weather_code,wind_speed_10m',
            'timezone' => 'auto',
        ];
    }

    private function formatSuccess(array $current): array
    {
        $weatherCode = $current['weather_code'] ?? 0;

        return [
            'available' => true,
            'temperature_c' => $current['temperature_2m'] ?? null,
            'humidity_pct' => $current['relative_humidity_2m'] ?? null,
            'wind_speed_kmh' => $current['wind_speed_10m'] ?? null,
            'condition' => $this->interpretWeatherCode($weatherCode),
            'source' => 'Open-Meteo Real-time Atmospheric API',
        ];
    }

    private function offlineFallback(): array
    {
        return [
            'available' => false,
            'condition' => 'Weather data temporarily unavailable',
            'temperature_c' => null,
            'wind_speed_kmh' => null,
            'source' => 'Offline Fallback',
        ];
    }

    protected function interpretWeatherCode(int $code): string
    {
        return match (true) {
            $code === 0 => 'Clear Sky',
            in_array($code, [1, 2, 3]) => 'Partly Cloudy',
            in_array($code, [45, 48]) => 'Foggy / Low Visibility',
            in_array($code, [51, 53, 55, 61, 63, 65]) => 'Rain / Maritime Swell',
            in_array($code, [80, 81, 82, 95, 96, 99]) => 'Severe Storm / Thunderstorm',
            default => 'Moderate Conditions',
        };
    }
}

