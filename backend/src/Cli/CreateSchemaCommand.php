<?php
declare(strict_types=1);

namespace App\Cli;

use Closure;
use PDO;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'create-schema', description: 'Create the database tables (safe to run more than once)')]
final class CreateSchemaCommand extends Command
{
    /** @param Closure(): PDO $connect */
    public function __construct(
        private readonly Closure $connect,
        private readonly string $migrationsDir,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $files = glob($this->migrationsDir . '/*.sql') ?: [];
        sort($files);

        if ($files === []) {
            $output->writeln('<error>No migration files found in ' . $this->migrationsDir . '</error>');
            return Command::FAILURE;
        }

        $pdo = null;

        try {
            $pdo = ($this->connect)();
            $pdo->beginTransaction();

            foreach ($files as $file) {
                $sql = file_get_contents($file);
                if ($sql === false) {
                    throw new RuntimeException('Cannot read ' . $file);
                }
                $pdo->exec($sql);
                $output->writeln('Applied ' . basename($file));
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo !== null && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $output->writeln('<info>Schema ready.</info>');
        return Command::SUCCESS;
    }
}