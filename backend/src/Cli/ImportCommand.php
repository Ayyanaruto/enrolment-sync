<?php
declare(strict_types=1);

namespace App\Cli;

use App\Core\Exception\InvalidFileException;
use App\Core\ImportService;
use App\Core\Model\RowResult;
use Closure;
use PDOException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'import', description: 'Import an enrolment CSV file')]
final class ImportCommand extends Command
{
    private const FORMATS = ['text', 'json'];

    /** @param Closure(): ImportService $importService */
    public function __construct(private readonly Closure $importService)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Path to the CSV file')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would happen without changing the database')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Errors go to stderr so that --format=json keeps stdout as pure JSON.
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $file = $input->getOption('file');
        if (!is_string($file) || trim($file) === '') {
            $errors->writeln('<error>Missing --file. Usage: php bin/sync import --file <csv> [--dry-run] [--format=json|text]</error>');
            return Command::INVALID;
        }

        $format = $input->getOption('format');
        if (!in_array($format, self::FORMATS, true)) {
            $errors->writeln('<error>Invalid --format. Use text or json.</error>');
            return Command::INVALID;
        }

        if ($input->getOption('dry-run') !== true) {
            $errors->writeln('<error>Applying imports is not built yet. Use --dry-run for now.</error>');
            return Command::FAILURE;
        }

        try {
            $service = ($this->importService)();

            if ($format === 'json') {
                $this->printJson($service, $file, $output);
            } else {
                $this->printText($service, $file, $output);
            }
        } catch (InvalidFileException $e) {
            $errors->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        } catch (PDOException $e) {
            $errors->writeln('<error>Database error: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        } catch (Throwable $e) {
            $errors->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /** Streams {"rows":[...]} one row at a time, so 200k rows never sit in memory together. */
    private function printJson(ImportService $service, string $file, OutputInterface $output): void
    {
        $first = true;
        $started = false;

        $service->dryRun($file, function (RowResult $row) use ($output, &$first, &$started): void {
            if (!$started) {
                $output->write('{"rows":[', false, OutputInterface::OUTPUT_RAW);
                $started = true;
            }
            $json = json_encode(
                ['line' => $row->line, 'action' => $row->action->value, 'reason' => $row->reason->value],
                JSON_THROW_ON_ERROR,
            );
            $output->write(($first ? '' : ',') . $json, false, OutputInterface::OUTPUT_RAW);
            $first = false;
        });

        if (!$started) {
            $output->write('{"rows":[', false, OutputInterface::OUTPUT_RAW);
        }
        $output->writeln(']}', OutputInterface::OUTPUT_RAW);
    }

    private function printText(ImportService $service, string $file, OutputInterface $output): void
    {
        /** @var array<string, int> $totals */
        $totals = [];

        $service->dryRun($file, function (RowResult $row) use ($output, &$totals): void {
            $key = $row->action->value . ' / ' . $row->reason->value;
            $totals[$key] = ($totals[$key] ?? 0) + 1;

            $line = sprintf('line %-6d %-10s %-22s', $row->line, $row->action->value, $row->reason->value);
            if (isset($row->detail['message']) && is_string($row->detail['message'])) {
                $line .= ' ' . $row->detail['message'];
            } elseif ($row->detail !== null && $row->detail !== []) {
                $line .= ' changes: ' . implode(', ', array_keys($row->detail));
            }
            $output->writeln($line, OutputInterface::OUTPUT_RAW);
        });

        $output->writeln('');
        $output->writeln('<info>Summary (dry run, nothing was written)</info>');
        ksort($totals);
        foreach ($totals as $key => $count) {
            $output->writeln(sprintf('  %-36s %d', $key, $count));
        }
    }
}
