<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * Paths — مسار التثبيت الموحّد للـ PHP (مقابل RAAD_INSTALL_DIR في سكربتات Bash/Python).
 *
 * الافتراضي /opt/raad، ويمكن تجاوزه بمتغير البيئة RAAD_INSTALL_DIR
 * (للاختبارات فقط — الإنتاج لا يضبطه). لا يُبنى أي مسار هنا من مدخلات المستخدم.
 */
final class Paths
{
    public const DEFAULT_INSTALL_DIR = '/opt/raad';

    public static function installDir(): string
    {
        $env = getenv('RAAD_INSTALL_DIR');
        $dir = (is_string($env) && $env !== '') ? $env : self::DEFAULT_INSTALL_DIR;
        return rtrim($dir, '/') ?: '/';
    }
}
