<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\PluginHero\Helpers;

// @phpcs:disable PSR1.Files.SideEffects

if (!function_exists('WP_Filesystem')) {
    require_once(ABSPATH . 'wp-admin/includes/file.php');
}

WP_Filesystem();

trait Debug
{
    /**
     * @param string $message
     * @param string $level
     * @param array<mixed>|\Throwable $context
     * @return void
     */
    public static function debug(string $message, string $level = 'INFO', array|\Throwable $context = []): void
    {
        global $wp_filesystem;

        if (self::getProp('debugging', false)) {
            $debugLevel = self::getProp('debugLevel', 'ALL');
            if ('ALL' !== $debugLevel && $debugLevel !== $level) {
                return;
            }

            if ($context instanceof \Throwable) {
                $e = $context;
                $context = [];
                $context['line'] = $e->getLine();
                $context['file'] = $e->getFile();
                $context['code'] = $e->getCode();
                $context['message'] = $e->getMessage();
            }

            $trace = debug_backtrace();
            $content = self::getTemplate('log', [
                'level' => strtoupper($level),
                'message' => $message,
                'file' => $trace[0]['file'] . '(' . $trace[0]['line'] . ')',
                'class' => $trace[1]['class'] ?? null,
                'function' => $trace[1]['function'] ?? null,
                'date' => self::getTime()->format('Y-m-d H:i:s'),
                'context' => print_r(array_merge(self::getProp('debugDefaultContext', []) ?? [], $context), true)
            ]);

            $file = self::getLogFilePath();

            if ($wp_filesystem->exists($file)) {
                $content = $wp_filesystem->get_contents($file) . $content;
                $wp_filesystem->put_contents($file, $content, FS_CHMOD_FILE);
            } else {
                $wp_filesystem->put_contents($file, $content, FS_CHMOD_FILE);
            }
        }
    }

    /**
     * @return ?string
     */
    public static function getLogFile(): ?string
    {
        global $wp_filesystem;
        $file = self::getLogFilePath();
        if (file_exists($file)) {
            return $wp_filesystem->get_contents($file);
        } else {
            return null;
        }
    }

    /**
     * @return void
     */
    public static function deleteLogFile(): void
    {
        if (file_exists(self::getLogFilePath())) {
            wp_delete_file(self::getLogFilePath());
        }
    }

    /**
     * The log holds order and customer data. Inside the plugin folder the web
     * server hands it to anyone who asks for it, so it lives in an uploads
     * folder with a random name, an index.php and a deny-all .htaccess. A log
     * left in the plugin folder by an older version is moved there.
     * @return string
     */
    public static function getLogFilePath(): string
    {
        $option = self::getProp('pluginKey') . '_log_dir';

        if (!$name = get_option($option)) {
            // wp_generate_password() does not exist yet while the plugins load
            $name = self::getProp('pluginKey') . '-logs-' . bin2hex(random_bytes(12));
            update_option($option, $name, false);
        }

        $dir = trailingslashit(wp_upload_dir(null, false)['basedir']) . $name . '/';
        $file = $dir . 'debug.log';

        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
            // @phpcs:disable
            @file_put_contents($dir . 'index.php', "<?php // Silence is golden.\n");
            @file_put_contents($dir . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");

            $legacy = self::getProp('pluginDir') . 'debug.log';
            if (file_exists($legacy)) {
                @rename($legacy, $file);
            }
            // @phpcs:enable
        }

        return $file;
    }
}
