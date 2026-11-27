<?php

declare(strict_types=1);

namespace App\Domain\Athlete\ZoneCalibration;

use App\Domain\Activity\Running\RunningAnalyticsService;
use App\Domain\Activity\SportType\SportType;
use App\Domain\Athlete\HeartRateZone\HeartRateZoneConfiguration;
use App\Domain\Athlete\HeartRateZone\HeartRateZones;
use App\Domain\Athlete\PaceZone\PaceZone;
use App\Domain\Athlete\PaceZone\PaceZones;
use App\Domain\Settings\SettingsName;
use App\Domain\Settings\SettingsRepository;
use App\Infrastructure\Cache\Render\RenderCache;
use App\Infrastructure\Cache\Tag\RootCacheTag;
use App\Infrastructure\Exception\EntityNotFound;
use App\Infrastructure\KeyValue\Key;
use App\Infrastructure\KeyValue\KeyValue;
use App\Infrastructure\KeyValue\KeyValueStore;
use App\Infrastructure\KeyValue\Value;
use App\Infrastructure\Serialization\Json;
use App\Infrastructure\Time\Clock\Clock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Yaml\Yaml;

/**
 * Periodically recalibrates running Pace Zones (every 4 weeks / 28 days)
 * and Heart Rate Zones (every 12 weeks / 84 days) from recent telemetry.
 */
final readonly class AdaptiveZoneRecalibrator
{
    public const int PACE_CHECK_INTERVAL_DAYS = 28;
    public const int HR_CHECK_INTERVAL_DAYS = 84;
    private const int MIN_HR_RUN_COUNT = 6;
    private const int MIN_HR_DISTANCE_METERS = 40_000;
    private const float LT1_SLOPE_THRESHOLD_BPM_PER_MIN = 1.20;
    private const float LT2_SLOPE_THRESHOLD_BPM_PER_MIN = 1.50;

    public function __construct(
        private Connection $connection,
        private SettingsRepository $settingsRepository,
        private KeyValueStore $keyValueStore,
        private RunningAnalyticsService $runningAnalyticsService,
        private RenderCache $renderCache,
        private Clock $clock,
    ) {
    }

    /**
     * Evaluate whether 4-week pace zone or 12-week HR zone recalibrations are due and run them.
     *
     * @return array<string, mixed>
     */
    public function recalibrate(bool $forcePace = false, bool $forceHr = false, bool $dryRun = false): array
    {
        $now = $this->clock->getCurrentDateTimeImmutable();
        $today = $now->format('Y-m-d');
        $state = $this->loadState();

        $paceDue = $forcePace || $this->isIntervalElapsed($state['lastPaceCheckAt'] ?? null, self::PACE_CHECK_INTERVAL_DAYS, $now);
        $hrDue = $forceHr || $this->isIntervalElapsed($state['lastHrCheckAt'] ?? null, self::HR_CHECK_INTERVAL_DAYS, $now);

        $report = [
            'checkedOn' => $today,
            'dryRun' => $dryRun,
            'pace' => ['status' => 'skipped', 'nextDueAt' => $this->nextDueDate($state['lastPaceCheckAt'] ?? null, self::PACE_CHECK_INTERVAL_DAYS)],
            'hr' => ['status' => 'skipped', 'nextDueAt' => $this->nextDueDate($state['lastHrCheckAt'] ?? null, self::HR_CHECK_INTERVAL_DAYS)],
        ];

        $stateChanged = false;

        if ($paceDue) {
            $paceResult = $this->recheckPaceZones($state['paceZones'] ?? null);
            $report['pace'] = $paceResult;
            if (!$dryRun) {
                if (isset($paceResult['newZones'])) {
                    $state['paceZones'] = $paceResult['newZones'];
                }
                $state['lastPaceCheckAt'] = $today;
                $stateChanged = true;

                if (!empty($paceResult['changed'])) {
                    $this->renderCache->invalidateTags(RootCacheTag::ACTIVITIES);
                }
            }
        }

        if ($hrDue) {
            $hrResult = $this->recheckHeartRateZones($now);
            $report['hr'] = $hrResult;
            if (!$dryRun) {
                if (!empty($hrResult['changed']) && isset($hrResult['newZones'])) {
                    $this->persistHeartRateDateRange($hrResult['newZones'], $today);
                    $this->renderCache->invalidateTags(RootCacheTag::SETTINGS_GENERAL, RootCacheTag::ACTIVITIES);
                }
                $state['lastHrCheckAt'] = $today;
                $state['lastHrMetrics'] = $hrResult['metrics'] ?? null;
                $stateChanged = true;
            }
        }

        if ($stateChanged && !$dryRun) {
            $this->keyValueStore->save(KeyValue::fromState(Key::ZONE_RECALIBRATION, Value::fromString(Json::encode($state))));
        }

        return $report;
    }

    /**
     * @param array<string, mixed>|null $previousSnapshot
     *
     * @return array<string, mixed>
     */
    private function recheckPaceZones(?array $previousSnapshot): array
    {
        $detected = $this->runningAnalyticsService->detectPaceZonesFromHeartRateTelemetry();
        $source = 'hr_telemetry';

        if (!$detected instanceof PaceZones) {
            $thresholdSec = $this->runningAnalyticsService->autoDetectThresholdPace();
            if ($thresholdSec > 0) {
                $detected = PaceZones::fromThresholdPace($thresholdSec);
                $source = 'best_effort_threshold';
            }
        }

        if (!$detected instanceof PaceZones) {
            return [
                'status' => 'insufficient_data',
                'changed' => false,
            ];
        }

        $serialized = $this->serializePaceZones($detected);
        $changed = $this->hasPaceZonesShifted($previousSnapshot, $serialized, minDeltaSec: 2);

        return [
            'status' => $changed ? 'updated' : 'unchanged',
            'source' => $source,
            'changed' => $changed,
            'previousZones' => $previousSnapshot,
            'newZones' => $serialized,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recheckHeartRateZones(\DateTimeImmutable $now): array
    {
        $since = $now->modify(sprintf('-%d days', self::HR_CHECK_INTERVAL_DAYS))->format('Y-m-d 00:00:00');

        /** @var list<array{activityId: string, name: string, distance: int|string}> $runs */
        $runs = $this->connection->executeQuery(
            <<<SQL
                SELECT a.activityId, a.name, a.distance
                FROM Activity a
                WHERE a.sportType = 'Run'
                  AND a.startDateTime >= :since
                  AND a.distance >= 2000
                  AND EXISTS (SELECT 1 FROM ActivityStream s WHERE s.activityId = a.activityId AND s.streamType = 'heartrate')
                  AND EXISTS (SELECT 1 FROM ActivityStream s WHERE s.activityId = a.activityId AND s.streamType = 'distance')
                  AND EXISTS (SELECT 1 FROM ActivityStream s WHERE s.activityId = a.activityId AND s.streamType = 'time')
                ORDER BY a.startDateTime ASC
            SQL,
            ['since' => $since]
        )->fetchAllAssociative();

        $totalDistance = array_sum(array_map(static fn (array $r): int => (int) $r['distance'], $runs));
        if (count($runs) < self::MIN_HR_RUN_COUNT || $totalDistance < self::MIN_HR_DISTANCE_METERS) {
            return [
                'status' => 'insufficient_volume',
                'changed' => false,
                'metrics' => [
                    'runs' => count($runs),
                    'distanceKm' => round($totalDistance / 1000, 2),
                ],
            ];
        }

        $splits = $this->collectCleanConstantPaceSplits($runs);
        if (count($splits) < 20) {
            return [
                'status' => 'insufficient_clean_splits',
                'changed' => false,
                'metrics' => [
                    'runs' => count($runs),
                    'distanceKm' => round($totalDistance / 1000, 2),
                    'cleanSplits' => count($splits),
                ],
            ];
        }

        $general = $this->settingsRepository->general();
        $maxHr = $general->getAthlete()->getMaxHeartRate($now);
        $currentZones = $general->getHeartRateZoneConfiguration()->getHeartRateZonesFor(SportType::RUN, $now);

        $derived = $this->deriveHrZonesFromSplits($splits, $maxHr, $currentZones);
        $currentSerialized = $this->serializeHrZones($currentZones, $maxHr);
        $changed = $this->hasHrZonesShifted($currentSerialized, $derived['zones'], minDeltaBpm: 2);

        return [
            'status' => $changed ? 'updated' : 'unchanged',
            'changed' => $changed,
            'previousZones' => $currentSerialized,
            'newZones' => $derived['zones'],
            'metrics' => [
                'runs' => count($runs),
                'distanceKm' => round($totalDistance / 1000, 2),
                'cleanSplits' => count($splits),
                'detectedLt1Bpm' => $derived['lt1'],
                'detectedZ4StartBpm' => $derived['z4Start'],
                'maxHr' => $maxHr,
            ],
        ];
    }

    /**
     * Collect settled 500m constant-pace splits (>= 1000m into steady runs),
     * filtering out interval sessions and slow-pace optical cadence-lock outliers.
     *
     * @param list<array{activityId: string, name: string, distance: int|string}> $runs
     *
     * @return list<array{medianHr: float, paceSec: float, slope: float}>
     */
    private function collectCleanConstantPaceSplits(array $runs): array
    {
        $ids = array_map(static fn (array $r): string => (string) $r['activityId'], $runs);
        $streamRows = $this->connection->executeQuery(
            <<<SQL
                SELECT activityId, streamType, data
                FROM ActivityStream
                WHERE activityId IN (?)
                  AND streamType IN ('time', 'distance', 'heartrate', 'velocity_smooth')
            SQL,
            [$ids],
            [ArrayParameterType::STRING]
        )->fetchAllAssociative();

        $streamsByRun = [];
        foreach ($streamRows as $row) {
            $streamsByRun[(string) $row['activityId']][(string) $row['streamType']] = Json::uncompressAndDecode((string) $row['data']);
        }

        $cleanSplits = [];
        foreach ($runs as $run) {
            $id = (string) $run['activityId'];
            $name = strtolower((string) $run['name']);
            if (str_contains($name, '4x4') || str_contains($name, 'hiit') || str_contains($name, 'rolling 400')) {
                continue;
            }

            $streams = $streamsByRun[$id] ?? [];
            $times = $streams['time'] ?? [];
            $distances = $streams['distance'] ?? [];
            $hrs = $streams['heartrate'] ?? [];
            $vels = $streams['velocity_smooth'] ?? [];

            $count = min(count($times), count($distances), count($hrs));
            if ($count < 200 || $this->hasHighWalkFraction($vels)) {
                continue;
            }

            $cleanSplits = array_merge($cleanSplits, $this->extractRun500mSplits($times, $distances, $hrs, $count));
        }

        return $cleanSplits;
    }

    /**
     * @param list<int|float|null> $vels
     */
    private function hasHighWalkFraction(array $vels): bool
    {
        if (count($vels) < 200) {
            return false;
        }

        $walkSeconds = 0;
        $total = 0;
        for ($i = 180, $n = count($vels); $i < $n; ++$i) {
            $v = $vels[$i];
            if (null === $v) {
                continue;
            }
            ++$total;
            if ($v >= 0.4 && $v < 1.7) {
                ++$walkSeconds;
            }
        }

        return $total > 60 && ($walkSeconds / $total) > 0.12;
    }

    /**
     * @param list<int> $times
     * @param list<float|int> $distances
     * @param list<int|null> $hrs
     *
     * @return list<array{medianHr: float, paceSec: float, slope: float}>
     */
    private function extractRun500mSplits(array $times, array $distances, array $hrs, int $count): array
    {
        $maxDist = (float) ($distances[$count - 1] ?? 0);
        $numSplits = (int) floor($maxDist / 500.0);
        $results = [];
        $prevPaceSec = null;

        for ($k = 1; $k <= $numSplits; ++$k) {
            $i1 = $this->nearestDistanceIndex($distances, $count, ($k - 1) * 500.0);
            $i2 = $this->nearestDistanceIndex($distances, $count, $k * 500.0);
            if ($i2 <= $i1) {
                continue;
            }

            $dt = (float) ($times[$i2] - $times[$i1]);
            $dd = (float) ($distances[$i2] - $distances[$i1]);
            if ($dt <= 0 || $dd < 450.0) {
                continue;
            }

            $paceSec = $dt / ($dd / 1000.0);
            if ($paceSec < 240.0 || $paceSec > 540.0) {
                $prevPaceSec = $paceSec;
                continue;
            }

            $hrSlice = [];
            for ($i = $i1; $i <= $i2; ++$i) {
                $val = $hrs[$i] ?? null;
                if (null !== $val && $val > 50) {
                    $hrSlice[] = (int) $val;
                }
            }

            if (count($hrSlice) < 15) {
                $prevPaceSec = $paceSec;
                continue;
            }

            $medianHr = $this->median($hrSlice);
            // Skip warmup/start lag (first 1000m), cadence-lock outliers, and non-steady splits
            $isCadenceLock = $paceSec > 400.0 && $medianHr >= 162.0;
            $isSteadyPace = null !== $prevPaceSec && abs($paceSec - $prevPaceSec) <= 15.0;

            if ($k >= 3 && !$isCadenceLock && $isSteadyPace) {
                $results[] = [
                    'medianHr' => $medianHr,
                    'paceSec' => $paceSec,
                    'slope' => $this->linearSlopeBpmPerMin($hrSlice),
                ];
            }

            $prevPaceSec = $paceSec;
        }

        return $results;
    }

    /**
     * Group constant-pace splits into 5-bpm buckets and locate LT1 and Z3->Z4 drift inflections.
     *
     * @param list<array{medianHr: float, paceSec: float, slope: float}> $splits
     *
     * @return array{lt1: int, z4Start: int, zones: array<string, array{from: int, to: int|null}>}
     */
    private function deriveHrZonesFromSplits(array $splits, int $maxHr, HeartRateZones $currentZones): array
    {
        $buckets = [];
        foreach ($splits as $split) {
            $bucketFloor = (int) (floor($split['medianHr'] / 5.0) * 5);
            $buckets[$bucketFloor][] = $split['slope'];
        }
        ksort($buckets);

        $currentZ2End = $currentZones->getZoneTwo()->getRangeInBpm($maxHr)[1] ?? (int) round($maxHr * 0.75);
        $currentZ4Start = $currentZones->getZoneFour()->getRangeInBpm($maxHr)[0];
        $currentZ5Start = $currentZones->getZoneFive()->getRangeInBpm($maxHr)[0];

        // 1. Locate LT1 (Zone 2 ceiling): lowest 5-bpm bucket >= 135 with n >= 4 climbing > 1.20 bpm/min
        $lt1 = $currentZ2End;
        foreach ($buckets as $floorBpm => $slopes) {
            if ($floorBpm < 135 || count($slopes) < 4) {
                continue;
            }
            if ($this->medianFloat($slopes) >= self::LT1_SLOPE_THRESHOLD_BPM_PER_MIN) {
                $lt1 = $floorBpm + 2; // midpoint of onset bucket
                break;
            }
        }
        $lt1 = max(138, min((int) round($maxHr * 0.82), $lt1));

        // 2. Locate Z3->Z4 inflection: first bucket >= LT1 + 12 climbing > 1.50 bpm/min
        $z4Start = $currentZ4Start;
        foreach ($buckets as $floorBpm => $slopes) {
            if ($floorBpm < $lt1 + 12 || count($slopes) < 4) {
                continue;
            }
            if ($this->medianFloat($slopes) >= self::LT2_SLOPE_THRESHOLD_BPM_PER_MIN) {
                $z4Start = $floorBpm;
                break;
            }
        }
        $z4Start = max($lt1 + 10, min((int) round($maxHr * 0.90), $z4Start));

        $z5Start = max($z4Start + 6, min($maxHr - 10, $currentZ5Start > $z4Start ? $currentZ5Start : (int) round($maxHr * 0.923)));
        $z1Floor = (int) floor($maxHr * 0.50);
        $z1End = min($lt1 - 10, 134);

        return [
            'lt1' => $lt1,
            'z4Start' => $z4Start,
            'zones' => [
                'zone1' => ['from' => $z1Floor, 'to' => $z1End],
                'zone2' => ['from' => $z1End + 1, 'to' => $lt1],
                'zone3' => ['from' => $lt1 + 1, 'to' => $z4Start - 1],
                'zone4' => ['from' => $z4Start, 'to' => $z5Start - 1],
                'zone5' => ['from' => $z5Start, 'to' => null],
            ],
        ];
    }

    /**
     * Persist updated HR zones as a dated override inside heartRateZones.advanced YAML
     * so historical activities preserve their original baseline zones.
     *
     * @param array<string, array{from: int, to: int|null}> $newZones
     */
    private function persistHeartRateDateRange(array $newZones, string $todayYmd): void
    {
        $raw = $this->settingsRepository->find(SettingsName::HEART_RATE_ZONES);
        if (!is_array($raw)) {
            $raw = [];
        }

        $parsed = [];
        $advancedYaml = $raw['advanced'] ?? '';
        if (is_string($advancedYaml) && '' !== trim($advancedYaml)) {
            $decoded = Yaml::parse($advancedYaml);
            if (is_array($decoded)) {
                $parsed = $decoded;
            }
        }

        $parsed['dateRanges'][$todayYmd] = $newZones;
        $raw['mode'] = $raw['mode'] ?? 'absolute';
        $raw['advanced'] = Yaml::dump($parsed, 4, 2);

        // Validate full configuration before persisting to DB.
        HeartRateZoneConfiguration::fromArray($raw);

        $this->settingsRepository->save(SettingsName::HEART_RATE_ZONES, $raw);
    }

    /**
     * @param list<float|int> $distances
     */
    private function nearestDistanceIndex(array $distances, int $count, float $target): int
    {
        $low = 0;
        $high = $count - 1;
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ((float) $distances[$mid] < $target) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        if ($low > 0 && abs((float) $distances[$low - 1] - $target) <= abs((float) $distances[$low] - $target)) {
            return $low - 1;
        }

        return $low;
    }

    /**
     * Compute OLS slope in bpm per minute across a 1 Hz HR slice.
     *
     * @param list<int> $values
     */
    private function linearSlopeBpmPerMin(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }

        $meanX = ($n - 1) / 120.0;
        $meanY = array_sum($values) / $n;
        $num = 0.0;
        $den = 0.0;

        for ($i = 0; $i < $n; ++$i) {
            $x = ($i / 60.0) - $meanX;
            $num += $x * ($values[$i] - $meanY);
            $den += $x * $x;
        }

        return $den > 0.0 ? $num / $den : 0.0;
    }

    /**
     * @param list<int> $values
     */
    private function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $mid = intdiv($count, 2);

        return 0 === $count % 2 ? ($values[$mid - 1] + $values[$mid]) / 2.0 : (float) $values[$mid];
    }

    /**
     * @param list<float> $values
     */
    private function medianFloat(array $values): float
    {
        sort($values);
        $count = count($values);
        $mid = intdiv($count, 2);

        return 0 === $count % 2 ? ($values[$mid - 1] + $values[$mid]) / 2.0 : $values[$mid];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadState(): array
    {
        try {
            $decoded = Json::decode((string) $this->keyValueStore->find(Key::ZONE_RECALIBRATION));

            return is_array($decoded) ? $decoded : [];
        } catch (EntityNotFound) {
            return [];
        }
    }

    private function isIntervalElapsed(?string $lastDate, int $intervalDays, \DateTimeImmutable $now): bool
    {
        if (null === $lastDate || '' === trim($lastDate)) {
            return true;
        }

        try {
            $last = new \DateTimeImmutable($lastDate.' 00:00:00');
            $daysElapsed = (int) $last->diff($now)->format('%r%a');

            return $daysElapsed >= $intervalDays;
        } catch (\Throwable) {
            return true;
        }
    }

    private function nextDueDate(?string $lastDate, int $intervalDays): string
    {
        if (null === $lastDate || '' === trim($lastDate)) {
            return 'due_now';
        }

        try {
            return (new \DateTimeImmutable($lastDate.' 00:00:00'))
                ->modify(sprintf('+%d days', $intervalDays))
                ->format('Y-m-d');
        } catch (\Throwable) {
            return 'due_now';
        }
    }

    /**
     * @return array<string, array{min: int|null, max: int|null, label: string}>
     */
    private function serializePaceZones(PaceZones $paceZones): array
    {
        $out = [];
        foreach ($paceZones->getZones() as $zone) {
            $out[$zone->getName()] = [
                'min' => $zone->getMinPaceInSecPerKm(),
                'max' => $zone->getMaxPaceInSecPerKm(),
                'label' => $zone->getLabel(),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $prev
     * @param array<string, array{min: int|null, max: int|null, label: string}> $next
     */
    private function hasPaceZonesShifted(?array $prev, array $next, int $minDeltaSec): bool
    {
        if (null === $prev) {
            return true;
        }

        foreach ([PaceZone::ONE, PaceZone::TWO, PaceZone::THREE, PaceZone::FOUR] as $key) {
            $oldMin = $prev[$key]['min'] ?? null;
            $newMin = $next[$key]['min'] ?? null;
            if (null === $oldMin || null === $newMin || abs((int) $oldMin - (int) $newMin) >= $minDeltaSec) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array{from: int, to: int|null}>
     */
    private function serializeHrZones(HeartRateZones $zones, int $maxHr): array
    {
        $out = [];
        foreach ($zones->getZones() as $zone) {
            [$lo, $hi] = $zone->getRangeInBpm($maxHr);
            $out[$zone->getName()] = [
                'from' => $lo,
                'to' => null === $zone->getTo() ? null : $hi,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, array{from: int, to: int|null}> $prev
     * @param array<string, array{from: int, to: int|null}> $next
     */
    private function hasHrZonesShifted(array $prev, array $next, int $minDeltaBpm): bool
    {
        foreach (['zone1', 'zone2', 'zone3', 'zone4', 'zone5'] as $key) {
            if (abs($prev[$key]['from'] - $next[$key]['from']) >= $minDeltaBpm) {
                return true;
            }
            if (null !== $prev[$key]['to'] && null !== $next[$key]['to'] && abs($prev[$key]['to'] - $next[$key]['to']) >= $minDeltaBpm) {
                return true;
            }
        }

        return false;
    }
}
