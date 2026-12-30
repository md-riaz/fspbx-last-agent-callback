<?php

namespace Modules\LastAgentCallback\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class LastAgentCallbackRuntime
{
    private const LIFECYCLE_LOCK = [1279345475, 1]; // LACC namespace, lifecycle operation

    private const FILES = [
        'app/last_agent_callback/index.lua',
        'app/last_agent_callback/lib.lua',
        'app/last_agent_callback_hangup/index.lua',
        'app/last_agent_callback_consume/index.lua',
    ];

    public function __construct(private readonly LastAgentCallbackDialplan $dialplan) {}

    public function install(OutputInterface $output): void
    {
        $this->withLifecycleLock(fn () => $this->installRuntime($output));
    }

    public function uninstall(OutputInterface $output): void
    {
        $this->withLifecycleLock(fn () => $this->uninstallRuntime($output));
    }

    private function withLifecycleLock(callable $operation): void
    {
        // Keep the lock across database commit/rollback AND file compensation.
        // Use the write connection; this is a session lock, not a transaction lock.
        $connection = DB::connection();
        $lock = $connection->selectOne('SELECT pg_try_advisory_lock(?, ?) AS acquired', self::LIFECYCLE_LOCK, false);
        if (! $lock->acquired) {
            throw new RuntimeException('Another Last Agent Callback lifecycle command is running. Retry when it finishes.');
        }

        try {
            $operation();
        } finally {
            $connection->selectOne('SELECT pg_advisory_unlock(?, ?)', self::LIFECYCLE_LOCK, false);
        }
    }

    private function installRuntime(OutputInterface $output): void
    {
        $assets = $this->assets(); // Preflight every path before any mutation.
        $created = [];
        $directories = [];
        try {
            foreach ($assets as [$source, $target, $link]) {
                if ($this->existing($source, $target)) continue;
                $this->createDirectory(dirname($target), $directories);
                $this->copyNew($source, $target, $created);
            }
            $this->dialplan->install($output);
        } catch (Throwable $error) {
            $this->rollbackCreated($created, $error, $directories);
            throw $error;
        }
        foreach ($assets as [, $target]) {
            $output->writeln("Verified {$target}");
        }
    }

    private function uninstallRuntime(OutputInterface $output): void
    {
        $assets = $this->assets();
        $removed = [];
        try {
            $this->dialplan->uninstall($output, function () use ($assets, &$removed): void {
                foreach ($assets as [$source, $target, $link]) {
                    if (!$this->existing($source, $target)) continue;
                    if (!unlink($target)) {
                        throw new RuntimeException("Unable to remove runtime asset: {$target}");
                    }
                    $removed[] = [$source, $target, $link];
                }
            });
        } catch (Throwable $error) {
            $failures = [];
            foreach ($removed as [$source, $target, $link]) {
                try {
                    if (file_exists($target) || is_link($target)) {
                        throw new RuntimeException("Path was replaced: {$target}");
                    }
                    if ($link !== null) {
                        if (!symlink($link, $target)) throw new RuntimeException("Unable to restore link: {$target}");
                    } else {
                        $restored = [];
                        try {
                            $this->copyNew($source, $target, $restored);
                        } catch (Throwable $restoreError) {
                            $this->rollbackCreated($restored, $restoreError);
                            throw $restoreError;
                        }
                    }
                } catch (Throwable $restoreError) {
                    $failures[] = $restoreError->getMessage();
                }
            }
            if ($failures) throw new RuntimeException('Uninstall failed and runtime restoration needs review: '.implode('; ', $failures), 0, $error);
            throw $error;
        }
        foreach ($removed as [, $target]) $output->writeln("Removed {$target}");
    }

    private function assets(): array
    {
        $root = $this->runtimeRoot();
        $assets = [];
        foreach (self::FILES as $relative) {
            $source = __DIR__.'/../Resources/freeswitch_scripts/'.$relative;
            if (!is_file($source)) throw new RuntimeException("Missing module runtime asset: {$relative}");
            $directory = $root;
            foreach (explode('/', dirname($relative)) as $part) {
                $directory .= '/'.$part;
                if (is_link($directory) || (file_exists($directory) && !is_dir($directory))) {
                    throw new RuntimeException("Unsafe runtime directory: {$directory}");
                }
            }
            $target = $root.'/'.$relative;
            $this->existing($source, $target);
            $link = is_link($target) ? readlink($target) : null;
            if ($link === false) throw new RuntimeException("Unable to inspect runtime link: {$target}");
            $assets[] = [$source, $target, $link];
        }
        return $assets;
    }

    private function existing(string $source, string $target): bool
    {
        clearstatcache(true, $target);
        if (is_link($target)) {
            // Accept only an existing direct module-source link, never a dangling
            // or foreign link even when its content happens to match.
            $resolved = realpath($source);
            if ($resolved === false || realpath($target) !== $resolved) throw new RuntimeException("Refusing unmanaged runtime link: {$target}");
            return true;
        }
        if (!file_exists($target)) return false;
        $sourceHash = hash_file('sha256', $source);
        $targetHash = is_file($target) ? hash_file('sha256', $target) : false;
        if (!is_string($sourceHash) || !is_string($targetHash) || !hash_equals($sourceHash, $targetHash)) {
            throw new RuntimeException("Refusing to overwrite or remove unmanaged runtime asset: {$target}");
        }
        return true;
    }

    private function copyNew(string $source, string $target, array &$created): void
    {
        $input = fopen($source, 'rb');
        if ($input === false) throw new RuntimeException("Unable to read runtime asset: {$source}");
        try {
            // Exclusive creation prevents following a newly occupied target path.
            $destination = fopen($target, 'xb');
            if ($destination === false) throw new RuntimeException("Unable to create runtime asset: {$target}");
            try {
                $stat = fstat($destination);
                $created[] = [$target, $stat];
                if (stream_copy_to_stream($input, $destination) === false || !fflush($destination)) {
                    throw new RuntimeException("Unable to copy runtime asset: {$target}");
                }
            } finally {
                fclose($destination);
            }
            if (!$this->existing($source, $target)) throw new RuntimeException("Runtime asset vanished: {$target}");
        } finally {
            fclose($input);
        }
    }

    private function createDirectory(string $directory, array &$created): void
    {
        if (is_dir($directory) && ! is_link($directory)) {
            return;
        }
        if (is_link($directory) || file_exists($directory)) {
            throw new RuntimeException("Unsafe runtime directory: {$directory}");
        }
        $this->createDirectory(dirname($directory), $created);
        if (! mkdir($directory, 0755)) {
            throw new RuntimeException("Unable to create runtime directory: {$directory}");
        }
        $created[] = [$directory, lstat($directory)];
    }

    private function rollbackCreated(array $created, Throwable $error, array $directories = []): void
    {
        $failures = [];
        foreach (array_reverse($created) as [$target, $stat]) {
            clearstatcache(true, $target);
            if (!file_exists($target) && !is_link($target)) continue;
            $current = lstat($target);
            if (is_link($target) || !$stat || !$current || $current['dev'] !== $stat['dev'] || $current['ino'] !== $stat['ino'] || !unlink($target)) {
                $failures[] = $target;
            }
        }
        foreach (array_reverse($directories) as [$directory, $stat]) {
            clearstatcache(true, $directory);
            $current = file_exists($directory) || is_link($directory) ? lstat($directory) : false;
            if (! $current) {
                continue;
            }
            if (is_link($directory) || ! $stat || $current['dev'] !== $stat['dev'] || $current['ino'] !== $stat['ino']) {
                $failures[] = $directory;
            } else {
                $entries = scandir($directory);
                if ($entries === false || ($entries === ['.', '..'] && ! rmdir($directory))) {
                    $failures[] = $directory;
                }
            }
        }
        if ($failures) throw new RuntimeException('Runtime rollback needs review: '.implode(', ', $failures), 0, $error);
    }

    private function runtimeRoot(): string
    {
        $path = DB::table('v_default_settings')->where([
            'default_setting_category' => 'switch',
            'default_setting_subcategory' => 'dir',
            'default_setting_name' => 'scripts',
            'default_setting_enabled' => 'true',
        ])->value('default_setting_value');
        $path = is_string($path) ? rtrim(trim($path), '/') : '';
        if ($path === '' && is_dir('/usr/share/freeswitch/scripts')) $path = '/usr/share/freeswitch/scripts';
        if ($path === '' || !str_starts_with($path, '/') || !is_dir($path) || !($root = realpath($path)) || $root === '/') {
            throw new RuntimeException('FreeSWITCH script directory is not configured or does not exist.');
        }
        return $root;
    }
}
