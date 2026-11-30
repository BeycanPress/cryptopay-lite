<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\PluginHero;

// @phpcs:disable WordPress.Security.NonceVerification.Missing
// @phpcs:disable WordPress.Security.NonceVerification.Recommended

use CSF;

abstract class Setting
{
    /**
     * @var array<mixed>
     */
    private static array $params;

    /**
     * @var string
     */
    public static string $prefix;

    /**
     * @var array<mixed>|null
     */
    private static ?array $data = null;

    /**
     * @var bool
     */
    private static bool $csfGuarded = false;

    /**
     * @param string $title
     * @param string|null $parent
     * @param array<mixed> $params
     * @return void
     */
    public function __construct(string $title, ?string $parent = null, array $params = [])
    {
        self::$prefix = self::getSettingKey();

        self::$params = array_merge([
            'framework_title'         => $title . ' <small>By BeycanPress</small>',

            // menu settings
            'menu_title'              => $title,
            'menu_slug'               => self::$prefix,
            'menu_capability'         => 'manage_options',
            'menu_position'           => 999,
            'menu_hidden'             => false,

            // menu extras
            'show_bar_menu'           => false,
            'show_sub_menu'           => false,
            'show_network_menu'       => true,
            'show_in_customizer'      => false,

            'show_search'             => true,
            'show_reset_all'          => true,
            'show_reset_section'      => true,
            'show_footer'             => true,
            'show_all_options'        => true,
            'sticky_header'           => true,
            'save_defaults'           => true,
            'ajax_save'               => true,

            // database model
            'transient_time'          => 0,

            // contextual help
            'contextual_help'         => [],

            // typography options
            'enqueue_webfont'         => false,
            'async_webfont'           => false,

            // others
            'output_css'              => false,

            // theme
            'theme'                   => 'dark',

            // external default values
            'defaults'                => [],
        ], $params);

        if (!is_null($parent)) {
            self::$params['menu_type'] = 'submenu';
            self::$params['menu_parent'] = $parent;
        }

        CSF::createOptions(self::$prefix, self::$params);

        // The CSF handlers that run are those of whichever plugin loads CSF first,
        // and older copies check only a nonce shared by every CSF instance.
        if (!self::$csfGuarded) {
            self::$csfGuarded = true;

            foreach (['csf-import', 'csf-export', 'csf-reset'] as $action) {
                add_action('wp_ajax_' . $action, [self::class, 'guardCsfBackup'], 1);
            }

            add_action('wp_ajax_csf_' . self::$prefix . '_ajax_save', [self::class, 'guardCsfSave'], 1);
            add_filter('csf_' . self::$prefix . '_args', [self::class, 'guardCsfPost'], 1);
        }
    }

    /**
     * The backup actions (import, export, reset) only touch the option of a
     * registered CSF options page, for a user who may open that page. Export
     * reads the option's name from GET, the others from POST, and the nonce of
     * any page passes, so every name in the request has to be allowed.
     * @return void
     */
    public static function guardCsfBackup(): void
    {
        foreach (array_filter([$_GET['unique'] ?? '', $_POST['unique'] ?? '']) ?: [''] as $unique) {
            $unique = is_string($unique) ? sanitize_text_field(wp_unslash($unique)) : '';
            $options = CSF::$args['admin_options'][$unique] ?? null;

            if (!is_array($options) || !current_user_can($options['menu_capability'] ?? 'manage_options')) {
                wp_send_json_error(['error' => esc_html__('Error: Invalid key.', 'cryptopay')], 403);
            }
        }
    }

    /**
     * @return void
     */
    public static function guardCsfSave(): void
    {
        if (!current_user_can(self::$params['menu_capability'] ?? 'manage_options')) {
            wp_send_json_error(['error' => esc_html__('Error while saving the changes.', 'cryptopay')], 403);
        }
    }

    /**
     * While CSF builds the options page, on any admin request, it saves a form
     * of that page found in POST. This filter runs just before that: without
     * its nonce field the form of a user who may not open the page is ignored.
     * @param array<mixed> $args
     * @return array<mixed>
     */
    public static function guardCsfPost(array $args): array
    {
        if (!current_user_can($args['menu_capability'] ?? 'manage_options')) {
            unset($_POST['csf_options_nonce' . self::$prefix]);
        }

        return $args;
    }

    /**
     * @param array<mixed> $params
     * @return void
     */
    public static function createSection(array $params): void
    {
        CSF::createSection(self::$prefix, $params);
    }

    /**
     * @return string
     */
    public static function getSettingKey(): string
    {
        return Helpers::getProp('settingKey', null) ?? (Helpers::getProp('pluginKey') . '_settings');
    }

    /**
     * Easy use for get_option
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $settings = self::getAll();
        $val = $settings[$key] ?? null;
        return $val ? $val : $default;
    }

    /**
     * @return array<mixed>
     */
    public static function getAll(): array
    {
        if (is_null(self::$data)) {
            $data = get_option(self::getSettingKey(), []);
            self::$data = is_array($data) ? $data : [];
        }

        return self::$data;
    }

    /**
     * @param string $key
     * @param mixed $value
     * @return void
     */
    public static function update(string $key, mixed $value): void
    {
        self::getAll();
        self::$data[$key] = $value;
        update_option(self::getSettingKey(), self::$data);
    }
}
