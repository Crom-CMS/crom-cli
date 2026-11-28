<?php

declare(strict_types=1);

namespace Crom\Cli;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Create a new Crom site (wrapper around composer create-project + setup prompts).
 */
#[AsCommand(name: 'new', description: 'Create a new Crom site')]
final class NewCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::OPTIONAL, 'Directory / project name')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'First super admin display name')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'First super admin email')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'First super admin password')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Site name written to APP_NAME')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite the directory if it already exists')
            ->addOption('no-user', null, InputOption::VALUE_NONE, 'Skip creating the first super admin')
            ->addOption('dev', null, InputOption::VALUE_NONE, 'Use path repositories for local crom + starter (dev only)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Create a new Crom site');

        $directory = $input->getArgument('name');
        if (! is_string($directory) || $directory === '') {
            $directory = $io->ask('What is the name of your project?', 'my-site', function (?string $value) {
                $value = trim((string) $value);
                if ($value === '' || preg_match('/[^\pL\pN\-_.]/u', $value)) {
                    throw new \RuntimeException('Use letters, numbers, dashes, underscores, or periods.');
                }

                return $value;
            });
        }

        $absolute = $this->absolutePath((string) $directory);
        if (file_exists($absolute)) {
            if (! $input->getOption('force')) {
                $io->error("Directory [{$absolute}] already exists. Pass --force to replace it.");

                return Command::FAILURE;
            }
            $io->warning("Removing existing directory [{$absolute}]…");
            $this->removeDirectory($absolute);
        }

        $io->section('Installing');
        $io->text('Running composer create-project crom/starter…');

        if (! $this->createProject((string) $directory, (bool) $input->getOption('dev'), $io)) {
            return Command::FAILURE;
        }

        $siteName = $input->getOption('site');
        if (! is_string($siteName) || $siteName === '') {
            $default = ucwords(str_replace(['-', '_'], ' ', (string) $directory));
            $siteName = (string) $io->ask('Site name', $default);
        }
        $this->setAppName($absolute, $siteName);

        if (! $input->getOption('no-user')) {
            $io->section('First super admin');
            $adminName = $input->getOption('name');
            $email = $input->getOption('email');
            $password = $input->getOption('password');

            if (! is_string($email) || $email === '') {
                $email = (string) $io->ask('Email address');
            }
            if (! is_string($adminName) || $adminName === '') {
                $guess = ucfirst(strstr($email, '@', true) ?: 'Admin');
                $adminName = (string) $io->ask('Name', $guess);
            }
            if (! is_string($password) || $password === '') {
                $question = new Question('Password (min 8 characters)');
                $question->setHidden(true);
                $question->setHiddenFallback(false);
                $password = (string) $io->askQuestion($question);
            }

            if (strlen($password) < 8) {
                $io->error('Password must be at least 8 characters.');

                return Command::FAILURE;
            }

            $makeUser = new Process([
                PHP_BINARY,
                'artisan',
                'crom:make-user',
                $email,
                '--name='.$adminName,
                '--password='.$password,
            ], $absolute);
            $makeUser->setTimeout(120);
            $makeUser->run(function ($type, $buffer) use ($output) {
                $output->write($buffer);
            });
            if (! $makeUser->isSuccessful()) {
                $io->warning('Could not create the user automatically. Run: php artisan crom:make-user');
            }
        }

        $io->success([
            "Crom site ready in [{$absolute}]",
            'Control panel: /crom',
            'Start: cd '.basename($absolute).' && php artisan serve',
            'Or with Herd: herd link && herd open',
        ]);

        return Command::SUCCESS;
    }

    private function createProject(string $directory, bool $dev, SymfonyStyle $io): bool
    {
        $command = array_merge($this->composerBinary(), [
            'create-project',
            'crom/starter',
            $directory,
            '--no-interaction',
            '--prefer-dist',
            '--remove-vcs',
        ]);

        if ($dev) {
            $root = dirname(__DIR__, 2); // …/crom-cms when cli lives in crom-cms/crom-cli
            $starter = $root.'/crom-starter';
            $crom = $root.'/crom';
            if (! is_dir($starter) || ! is_dir($crom)) {
                $io->error('Dev mode expected crom-starter and crom next to crom-cli.');

                return false;
            }
            $command = array_merge($this->composerBinary(), [
                'create-project',
                'crom/starter',
                $directory,
                '--repository={"type":"path","url":"'.$starter.'"}',
                '--repository={"type":"path","url":"'.$crom.'"}',
                '--stability=dev',
                '--no-interaction',
                '--prefer-dist',
                '--remove-vcs',
            ]);
        }

        $process = new Process($command, getcwd() ?: null);
        $process->setTimeout(600);
        $process->run(function ($type, $buffer) use ($io) {
            $io->write($buffer);
        });

        if (! $process->isSuccessful()) {
            $io->error('composer create-project failed.');

            return false;
        }

        if ($dev) {
            return $this->linkLocalCrom(dirname(__DIR__, 2).'/crom', $this->absolutePath($directory), $io);
        }

        return true;
    }

    private function linkLocalCrom(string $cromPath, string $projectPath, SymfonyStyle $io): bool
    {
        $io->text('Linking local crom/crom path package…');
        $config = new Process(array_merge($this->composerBinary(), [
            'config',
            'repositories.crom',
            '{"type":"path","url":"'.$cromPath.'","options":{"symlink":true}}',
        ]), $projectPath);
        $config->setTimeout(60);
        $config->run();
        if (! $config->isSuccessful()) {
            $io->warning('Could not register local crom path repository.');

            return true;
        }

        $require = new Process(array_merge($this->composerBinary(), [
            'require',
            'crom/crom:@dev',
            '--no-interaction',
        ]), $projectPath);
        $require->setTimeout(300);
        $require->run(function ($type, $buffer) use ($io) {
            $io->write($buffer);
        });
        if (! $require->isSuccessful()) {
            $io->warning('Local crom link failed; site still uses Packagist crom/crom.');
        }

        return true;
    }

    private function setAppName(string $projectPath, string $siteName): void
    {
        $env = $projectPath.'/.env';
        if (! is_file($env)) {
            return;
        }
        $contents = file_get_contents($env);
        if ($contents === false) {
            return;
        }
        $escaped = str_replace('"', '\"', $siteName);
        if (preg_match('/^APP_NAME=.*$/m', $contents)) {
            $contents = preg_replace('/^APP_NAME=.*$/m', 'APP_NAME="'.$escaped.'"', $contents, 1) ?? $contents;
        } else {
            $contents = 'APP_NAME="'.$escaped.'"'."\n".$contents;
        }
        file_put_contents($env, $contents);
    }

    private function absolutePath(string $directory): string
    {
        if ($directory === '.') {
            return getcwd() ?: $directory;
        }
        if (str_starts_with($directory, '/')) {
            return $directory;
        }

        return rtrim((string) getcwd(), '/').'/'.$directory;
    }

    /**
     * @return list<string>
     */
    private function composerBinary(): array
    {
        $local = (getcwd() ?: '.').'/composer.phar';
        if (is_file($local)) {
            return [PHP_BINARY, $local];
        }

        return ['composer'];
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }
}
