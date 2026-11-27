<?php

declare(strict_types=1);

namespace App\Tests\Domain\Athlete\ZoneCalibration;

use App\Domain\Activity\Running\RunningAnalyticsService;
use App\Domain\Activity\SportType\SportType;
use App\Domain\Athlete\PaceZone\PaceZone;
use App\Domain\Athlete\PaceZone\PaceZones;
use App\Domain\Athlete\ZoneCalibration\AdaptiveZoneRecalibrator;
use App\Domain\Settings\SettingsName;
use App\Domain\Settings\SettingsRepository;
use App\Infrastructure\Cache\Render\RenderCache;
use App\Infrastructure\KeyValue\Key;
use App\Infrastructure\KeyValue\KeyValue;
use App\Infrastructure\KeyValue\KeyValueStore;
use App\Infrastructure\KeyValue\Value;
use App\Infrastructure\Serialization\Json;
use App\Tests\ContainerTestCase;
use App\Tests\Infrastructure\Time\Clock\PausedClock;
use Doctrine\DBAL\Connection;

final class AdaptiveZoneRecalibratorTest extends ContainerTestCase
{
    public function testSkipsPaceAndHrChecksBeforeIntervalsElapse(): void
    {
        $container = self::getContainer();
        /** @var KeyValueStore $kvStore */
        $kvStore = $container->get(KeyValueStore::class);

        $kvStore->save(KeyValue::fromState(Key::ZONE_RECALIBRATION, Value::fromString(Json::encode([
            'lastPaceCheckAt' => '2026-11-15',
            'lastHrCheckAt' => '2026-10-01',
        ]))));

        $recalibrator = $this->createRecalibrator('2026-11-27 04:00:00');
        $report = $recalibrator->recalibrate();

        self::assertSame('skipped', $report['pace']['status']);
        self::assertSame('2026-12-13', $report['pace']['nextDueAt']);
        self::assertSame('skipped', $report['hr']['status']);
        self::assertSame('2026-12-24', $report['hr']['nextDueAt']);
    }

    public function testResolvePaceZonesUsesPersistedFourWeekSnapshotAndForcesRecheck(): void
    {
        $container = self::getContainer();
        /** @var KeyValueStore $kvStore */
        $kvStore = $container->get(KeyValueStore::class);
        /** @var RunningAnalyticsService $analytics */
        $analytics = $container->get(RunningAnalyticsService::class);
        /** @var SettingsRepository $settingsRepo */
        $settingsRepo = $container->get(SettingsRepository::class);

        $settingsRepo->save(SettingsName::MAX_HEART_RATE_FORMULA, ['2020-01-01' => 195]);
        $settingsRepo->save(SettingsName::HEART_RATE_ZONES, [
            'mode' => 'absolute',
            'zones' => [
                ['from' => '97', 'to' => '134'],
                ['from' => '135', 'to' => '147'],
                ['from' => '148', 'to' => '169'],
                ['from' => '170', 'to' => '179'],
                ['from' => '180'],
            ],
            'advanced' => '',
        ]);

        // Pre-seed a calibrated 4-week pace snapshot and verify resolvePaceZones() picks it up directly.
        $kvStore->save(KeyValue::fromState(Key::ZONE_RECALIBRATION, Value::fromString(Json::encode([
            'lastPaceCheckAt' => '2026-11-20',
            'paceZones' => [
                'zone1' => ['min' => 420, 'max' => null, 'label' => PaceZone::DEFAULT_LABELS[PaceZone::ONE]],
                'zone2' => ['min' => 355, 'max' => 419, 'label' => PaceZone::DEFAULT_LABELS[PaceZone::TWO]],
                'zone3' => ['min' => 315, 'max' => 354, 'label' => PaceZone::DEFAULT_LABELS[PaceZone::THREE]],
                'zone4' => ['min' => 285, 'max' => 314, 'label' => PaceZone::DEFAULT_LABELS[PaceZone::FOUR]],
                'zone5' => ['min' => null, 'max' => 284, 'label' => PaceZone::DEFAULT_LABELS[PaceZone::FIVE]],
            ],
        ]))));

        $resolved = $analytics->resolvePaceZones();
        self::assertSame(355, $resolved->getZone(PaceZone::TWO)->getMinPaceInSecPerKm());
        self::assertSame(419, $resolved->getZone(PaceZone::TWO)->getMaxPaceInSecPerKm());

        // Seed synthetic runs across Z2/Z3/Z4 intensities and force a 4-week pace check.
        $this->seedRunStreamsForRecalibration($container->get(Connection::class), '2026-11-10');

        $recalibrator = $this->createRecalibrator('2026-11-27 04:00:00');
        $report = $recalibrator->recalibrate(forcePace: true);

        self::assertContains($report['pace']['status'], ['updated', 'unchanged']);
        self::assertArrayHasKey('newZones', $report['pace']);

        $stored = Json::decode((string) $kvStore->find(Key::ZONE_RECALIBRATION));
        self::assertSame('2026-11-27', $stored['lastPaceCheckAt']);
        self::assertIsArray($stored['paceZones']);

        $afterSnapshot = $analytics->resolvePaceZones();
        self::assertSame(
            $stored['paceZones'][PaceZone::TWO]['min'],
            $afterSnapshot->getZone(PaceZone::TWO)->getMinPaceInSecPerKm()
        );
    }

    public function testTwelveWeekHrDriftRecalibrationAppendsDatedOverride(): void
    {
        $container = self::getContainer();
        /** @var SettingsRepository $settingsRepo */
        $settingsRepo = $container->get(SettingsRepository::class);
        /** @var KeyValueStore $kvStore */
        $kvStore = $container->get(KeyValueStore::class);

        $settingsRepo->save(SettingsName::MAX_HEART_RATE_FORMULA, ['2020-01-01' => 195]);
        $settingsRepo->save(SettingsName::HEART_RATE_ZONES, [
            'mode' => 'absolute',
            'zones' => [
                ['from' => '97', 'to' => '134'],
                ['from' => '135', 'to' => '154'],
                ['from' => '155', 'to' => '174'],
                ['from' => '175', 'to' => '184'],
                ['from' => '185'],
            ],
            'advanced' => '',
        ]);

        // Set last HR check 85 days ago so automatic schedule triggers on 2026-11-27.
        $kvStore->save(KeyValue::fromState(Key::ZONE_RECALIBRATION, Value::fromString(Json::encode([
            'lastPaceCheckAt' => '2026-11-20',
            'lastHrCheckAt' => '2026-09-03',
        ]))));

        $this->seedRunStreamsForRecalibration($container->get(Connection::class), '2026-11-10');

        $recalibrator = $this->createRecalibrator('2026-11-27 04:00:00');
        $report = $recalibrator->recalibrate();

        self::assertSame('skipped', $report['pace']['status']);
        self::assertSame('updated', $report['hr']['status']);
        self::assertTrue($report['hr']['changed']);
        self::assertSame(142, $report['hr']['metrics']['detectedLt1Bpm']);
        self::assertSame(165, $report['hr']['metrics']['detectedZ4StartBpm']);

        // Current date uses the new dateRanges entry; historical date retains prior baseline.
        $config = $settingsRepo->general()->getHeartRateZoneConfiguration();
        $historicalZ2 = $config->getHeartRateZonesFor(SportType::RUN, new \DateTimeImmutable('2026-09-01'))->getZoneTwo()->getRangeInBpm(195);
        $updatedZ2 = $config->getHeartRateZonesFor(SportType::RUN, new \DateTimeImmutable('2026-11-27'))->getZoneTwo()->getRangeInBpm(195);
        $updatedZ4 = $config->getHeartRateZonesFor(SportType::RUN, new \DateTimeImmutable('2026-11-27'))->getZoneFour()->getRangeInBpm(195);

        self::assertSame([135, 154], $historicalZ2);
        self::assertSame([133, 142], $updatedZ2);
        self::assertSame([165, 184], $updatedZ4);

        // Immediately checking again 13 days later skips both checks cleanly.
        $followUp = $this->createRecalibrator('2026-12-10 04:00:00')->recalibrate();
        self::assertSame('skipped', $followUp['pace']['status']);
        self::assertSame('skipped', $followUp['hr']['status']);
    }

    private function createRecalibrator(string $now): AdaptiveZoneRecalibrator
    {
        $container = self::getContainer();

        return new AdaptiveZoneRecalibrator(
            connection: $container->get(Connection::class),
            settingsRepository: $container->get(SettingsRepository::class),
            keyValueStore: $container->get(KeyValueStore::class),
            runningAnalyticsService: $container->get(RunningAnalyticsService::class),
            renderCache: $container->get(RenderCache::class),
            clock: PausedClock::fromString($now),
        );
    }

    private function seedRunStreamsForRecalibration(Connection $connection, string $baseDate): void
    {
        $speedMps = 3.0;
        $totalSamples = 2700; // 8,100 m per run -> 16 splits of 500 m
        $times = [];
        $distances = [];
        $velocities = [];
        $hrs = [];

        for ($t = 0; $t < $totalSamples; ++$t) {
            $dist = $t * $speedMps;
            $times[] = $t;
            $distances[] = $dist;
            $velocities[] = $speedMps;

            $splitPos = fmod($dist, 500.0) / 500.0;
            if ($dist < 2500.0) {
                $hrs[] = 137; // flat < 1.2 bpm/min in 135 bucket
            } elseif ($dist < 5000.0) {
                // Median ~142 (140 bucket), slope ~1.44 bpm/min -> triggers LT1 = 142
                $hrs[] = (int) round(140 + 4.0 * $splitPos);
            } else {
                // Median ~166 (165 bucket), slope ~1.80 bpm/min -> triggers Z4 start = 165
                $hrs[] = (int) round(164 + 5.0 * $splitPos);
            }
        }

        $base = new \DateTimeImmutable($baseDate.' 06:30:00');
        for ($i = 1; $i <= 8; ++$i) {
            $activityId = sprintf('test-cal-run-%d', $i);
            $start = $base->modify(sprintf('-%d days', $i))->format('Y-m-d H:i:s');

            $connection->executeStatement(
                <<<SQL
                    INSERT INTO Activity (
                        activityId, startDateTime, sportType, activityType, worldType,
                        importSource, name, distance, elevation, averageSpeed, maxSpeed,
                        movingTimeInSeconds, elapsedTimeInSeconds, totalImageCount
                    ) VALUES (
                        :id, :start, 'Run', 'Run', 'real',
                        'stravaApi', :name, 8100, 25, 3.0, 3.4,
                        2700, 2700, 0
                    )
                SQL,
                [
                    'id' => $activityId,
                    'start' => $start,
                    'name' => sprintf('Steady Run %d', $i),
                ]
            );

            $streams = [
                'time' => $times,
                'distance' => $distances,
                'heartrate' => $hrs,
                'velocity_smooth' => $velocities,
            ];
            foreach ($streams as $type => $data) {
                $connection->executeStatement(
                    'INSERT INTO ActivityStream (activityId, streamType, data, dataSize, createdOn) VALUES (:id, :type, :data, :size, :createdOn)',
                    [
                        'id' => $activityId,
                        'type' => $type,
                        'data' => Json::encodeAndCompress($data),
                        'size' => count($data),
                        'createdOn' => $start,
                    ]
                );
            }
        }
    }
}
