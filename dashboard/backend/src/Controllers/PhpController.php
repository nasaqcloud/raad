<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\Services\CommandRunner;
use Raad\Services\DB;

/**
 * PhpController — PHP profile application and version listing.
 */
class PhpController
{
    private CommandRunner $runner;
    private DB $db;

    public function __construct()
    {
        $this->db     = DB::getInstance();
        $this->runner = new CommandRunner($this->db);
    }

    /**
     * POST /api/php/profile
     * Body: {"profile": "medium", "php_version": "8.3"}
     */
    public function applyProfile(array $request): array
    {
        $body       = $request['_body'] ?? [];
        $profile    = $body['profile']     ?? '';
        $phpVersion = $body['php_version'] ?? '8.3';

        $allowedProfiles  = ['light', 'medium', 'high'];
        $allowedVersions  = ['8.3', '8.4'];

        if (!in_array($profile, $allowedProfiles, true)) {
            throw new \InvalidArgumentException("Invalid profile: {$profile}. Allowed: " . implode(', ', $allowedProfiles));
        }

        if (!in_array($phpVersion, $allowedVersions, true)) {
            throw new \InvalidArgumentException("Invalid PHP version: {$phpVersion}. Allowed: " . implode(', ', $allowedVersions));
        }

        $result = $this->runner->run(
            scriptKey:   'apply_php_profile',
            allowedArgs: array_merge($allowedProfiles, $allowedVersions),
            userArgs:    [$profile, $phpVersion]
        );

        if ($result['success']) {
            $this->db->setConfig('php_profile', $profile);
            $this->db->setConfig('php_version', $phpVersion);
        }

        return $result;
    }

    /**
     * GET /api/php/versions
     * Returns installed EA4 PHP versions and their FPM status.
     */
    public function versions(array $request): array
    {
        $versions = [];

        foreach (['8.3', '8.4'] as $ver) {
            $short  = str_replace('.', '', $ver);
            $iniDir = "/opt/cpanel/ea-php{$short}/root/etc/php.d";
            $fpmSvc = "ea-php{$short}-php-fpm";

            $installed = is_dir($iniDir);

            $fpmStatus = 'inactive';
            if ($installed) {
                $output = [];
                exec("systemctl is-active " . escapeshellarg($fpmSvc) . " 2>/dev/null", $output, $code);
                $fpmStatus = ($code === 0) ? 'active' : 'inactive';
            }

            $currentProfile = 'unknown';
            $profileIni = "/opt/cpanel/ea-php{$short}/root/etc/php.d/zz-raad-profile.ini";
            if (is_file($profileIni)) {
                $content = file_get_contents($profileIni);
                preg_match('/Profile:\s*(\w+)/', $content, $m);
                $currentProfile = $m[1] ?? 'custom';
            }

            $versions[$ver] = [
                'version'        => $ver,
                'installed'      => $installed,
                'fpm_status'     => $fpmStatus,
                'current_profile'=> $currentProfile,
            ];
        }

        return ['versions' => $versions];
    }
}
