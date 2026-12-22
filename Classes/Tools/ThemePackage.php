<?php
namespace Vinou\SiteBuilder\Tools;

use \Composer\InstalledVersions;

/**
 * Themes as plain Composer packages.
 *
 * A theme stays in vendor/ like any other package. Templates, routes and
 * settings are read from there; only the folders it names as public are
 * copied into the web directory (see publish()):
 *
 *   "type": "vinou-sitebuilder-theme",
 *   "extra": { "vinou-theme": { "name": "VinouShop2026", "public": ["Assets", "Styles", "Scripts"] } }
 *
 * The copy lands in <web-dir>/Theme/<name>/, so the public URLs are
 * /Theme/<name>/Styles/main.css and so on. No Composer plugin is involved:
 * the shop calls "vinou theme:publish" from its Composer scripts.
 */
class ThemePackage {

    public const TYPE = 'vinou-sitebuilder-theme';

    /**
     * Absolute path of an installed theme package, with trailing slash.
     *
     * @param string $package  Composer name, e.g. 'vinou/shop-2026'.
     * @throws \RuntimeException If the package is not installed.
     */
    public static function path(string $package): string {
        $path = InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null;
        $real = is_null($path) ? false : realpath($path);

        if ($real === false)
            throw new \RuntimeException("theme package $package is not installed");

        return rtrim($real, '/') . '/';
    }

    /**
     * Copies the public folders of every installed theme into <webDir>/Theme/<name>/.
     *
     * The target of a theme is emptied first, so files a theme no longer
     * ships disappear. Names are restricted to letters, digits, "_" and "-"
     * because of that.
     *
     * @param string $webDir  Absolute path of the web directory.
     * @return list<array{package: string, target: string, folders: list<string>}>
     * @throws \RuntimeException On an invalid theme definition or a failed copy.
     */
    public static function publish(string $webDir): array {
        $webDir = rtrim($webDir, '/');
        if (!is_dir($webDir))
            throw new \RuntimeException("web directory $webDir does not exist");

        $published = [];

        foreach (array_unique(InstalledVersions::getInstalledPackagesByType(self::TYPE)) as $package) {
            $source     = self::path($package);
            $definition = json_decode((string)file_get_contents($source . 'composer.json'), true);
            $theme      = $definition['extra']['vinou-theme'] ?? null;

            // Themes without the entry are still placed by an installer plugin of the shop.
            if (!is_array($theme))
                continue;

            $name    = (string)($theme['name'] ?? '');
            $folders = array_values((array)($theme['public'] ?? []));

            if (!preg_match('/^[A-Za-z0-9_-]+$/', $name))
                throw new \RuntimeException("$package: extra.vinou-theme.name must consist of letters, digits, _ or -");

            foreach ($folders as $folder) {
                if (!is_string($folder) || !preg_match('/^[A-Za-z0-9_-]+$/', $folder))
                    throw new \RuntimeException("$package: invalid public folder in extra.vinou-theme.public");
                if (!is_dir($source . $folder))
                    throw new \RuntimeException("$package: public folder $folder does not exist");
            }

            $target = $webDir . '/Theme/' . $name;
            self::remove($target);

            foreach ($folders as $folder)
                self::copy($source . $folder, $target . '/' . $folder);

            $published[] = ['package' => $package, 'target' => $target, 'folders' => $folders];
        }

        return $published;
    }

    private static function remove(string $path): void {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path))
            return;

        foreach (array_diff((array)scandir($path), ['.', '..']) as $entry)
            self::remove($path . '/' . $entry);

        rmdir($path);
    }

    private static function copy(string $source, string $target): void {
        if (!is_dir($target) && !mkdir($target, 0755, true))
            throw new \RuntimeException("cannot create $target");

        foreach (array_diff((array)scandir($source), ['.', '..']) as $entry) {
            $from = $source . '/' . $entry;
            $to   = $target . '/' . $entry;

            if (is_dir($from))
                self::copy($from, $to);
            elseif (!copy($from, $to))
                throw new \RuntimeException("cannot copy $from");
        }
    }
}
