<?php

declare(strict_types=1);

namespace App\Console\Athlete;

use App\Domain\Athlete\ZoneCalibration\AdaptiveZoneRecalibrator;
use App\Infrastructure\Console\ConsoleOutputAware;
use App\Infrastructure\Doctrine\Migrations\RequiresUpToDateDatabaseSchema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Scheduled console command that rechecks pace zones every 4 weeks and HR zones every 12 weeks.
 */
#[RequiresUpToDateDatabaseSchema]
#[AsCommand(
    name: RecalibrateZonesConsoleCommand::NAME,
    description: 'Recheck Pace Zones (every 4 weeks) and HR Zones (every 12 weeks) from recent telemetry'
)]
final class RecalibrateZonesConsoleCommand extends Command
{
    use ConsoleOutputAware;

    public const string NAME = 'app:athlete:recalibrate-zones';

    public function __construct(
        private readonly AdaptiveZoneRecalibrator $recalibrator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force-pace', null, InputOption::VALUE_NONE, 'Force 4-week pace zone recalibration now')
            ->addOption('force-hr', null, InputOption::VALUE_NONE, 'Force 12-week HR zone drift recalibration now')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compute recommendations without saving changes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $report = $this->recalibrator->recalibrate(
            forcePace: (bool) $input->getOption('force-pace'),
            forceHr: (bool) $input->getOption('force-hr'),
            dryRun: (bool) $input->getOption('dry-run'),
        );

        $io->title('Adaptive Zone Recalibration');
        $io->writeln(sprintf(
            'Date: %s | Mode: %s',
            $report['checkedOn'],
            $report['dryRun'] ? 'DRY-RUN' : 'LIVE'
        ));

        $pace = $report['pace'];
        $io->section(sprintf('Pace Zones (4-week cadence) — %s', strtoupper((string) $pace['status'])));
        if (isset($pace['newZones'])) {
            $io->writeln(sprintf('Source: %s | Changed: %s', $pace['source'] ?? 'n/a', !empty($pace['changed']) ? 'YES' : 'NO'));
            foreach ($pace['newZones'] as $zName => $z) {
                $io->writeln(sprintf(
                    '  %s (%s): %s - %s /km',
                    $zName,
                    $z['label'],
                    $this->fmtPace($z['min']),
                    $this->fmtPace($z['max'])
                ));
            }
        } else {
            $io->writeln(sprintf('Next due date: %s', $pace['nextDueAt'] ?? 'n/a'));
        }

        $hr = $report['hr'];
        $io->section(sprintf('HR Zones (12-week cadence) — %s', strtoupper((string) $hr['status'])));
        if (isset($hr['metrics'])) {
            $m = $hr['metrics'];
            $io->writeln(sprintf(
                'Window metrics: %d runs, %.1f km%s',
                $m['runs'] ?? 0,
                $m['distanceKm'] ?? 0.0,
                isset($m['detectedLt1Bpm']) ? sprintf(', LT1=%d bpm, Z4 start=%d bpm', $m['detectedLt1Bpm'], $m['detectedZ4StartBpm']) : ''
            ));
        }
        if (isset($hr['newZones'])) {
            foreach ($hr['newZones'] as $zName => $z) {
                $io->writeln(sprintf('  %s: %d - %s bpm', $zName, $z['from'], null === $z['to'] ? '∞' : (string) $z['to']));
            }
        } else {
            $io->writeln(sprintf('Next due date: %s', $hr['nextDueAt'] ?? 'n/a'));
        }

        return Command::SUCCESS;
    }

    private function fmtPace(?int $sec): string
    {
        if (null === $sec) {
            return '∞';
        }

        return sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
    }
}
