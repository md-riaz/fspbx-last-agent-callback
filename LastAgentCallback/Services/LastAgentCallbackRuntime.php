<?php

namespace Modules\LastAgentCallback\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

final class LastAgentCallbackRuntime
{
    private const FILES = [
        'app/last_agent_callback/index.lua',
        'app/last_agent_callback/lib.lua',
        'app/last_agent_callback_hangup/index.lua',
        'app/last_agent_callback_consume/index.lua',
    ];

    public function install(OutputInterface $output): void
    {
        $root = $this->runtimeRoot();
        foreach (self::FILES as $relative) {
            $source = __DIR__.'/../Resources/freeswitch_scripts/'.$relative;
            $target = rtrim($root, '/').'/'.$relative;
            if (!is_file($source)) throw new RuntimeException("Missing module runtime asset: {$relative}");
            if (file_exists($target) && (!is_file($target) || hash_file('sha256', $source) !== hash_file('sha256', $target))) {
                throw new RuntimeException("Refusing to overwrite unmanaged runtime asset: {$target}");
            }
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
                throw new RuntimeException("Unable to create runtime directory: ".dirname($target));
            }
            if (!is_file($target) && !copy($source, $target)) throw new RuntimeException("Unable to install runtime asset: {$target}");
            $output->writeln("Verified {$target}");
        }
    }

    public function uninstall(OutputInterface $output): void
    {
        $root = $this->runtimeRoot();
        foreach (self::FILES as $relative) {
            $source = __DIR__.'/../Resources/freeswitch_scripts/'.$relative;
            $target = rtrim($root, '/').'/'.$relative;
            if (!file_exists($target)) continue;
            if (!is_file($target) || hash_file('sha256', $source) !== hash_file('sha256', $target)) {
                throw new RuntimeException("Refusing to remove unmanaged runtime asset: {$target}");
            }
            unlink($target);
            $output->writeln("Removed {$target}");
        }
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
        if ($path === '' && is_dir('/usr/share/freeswitch/scripts')) {
            return '/usr/share/freeswitch/scripts';
        }
        if ($path === '' || !str_starts_with($path, '/')) throw new RuntimeException('FreeSWITCH script directory is not configured.');
        return $path;
    }
}