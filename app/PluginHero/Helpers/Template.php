<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\PluginHero\Helpers;

trait Template
{
    /**
     * @param string $html
     * @param array<mixed> $allowedHtml
     * @return void
     */
    public static function ksesEcho(string $html, array $allowedHtml = []): void
    {
        // The allowlist is fixed. It used to be built from the HTML being
        // filtered, which let every tag and attribute of the input through,
        // <script> and on* handlers included. A caller that needs more passes
        // it explicitly, a plugin declares it (see allowedHtml()).
        $allowed = self::allowedHtml();

        foreach ($allowedHtml as $tag => $attributes) {
            $allowed[$tag] = array_merge(
                is_array($allowed[$tag] ?? null) ? $allowed[$tag] : [],
                is_array($attributes) ? $attributes : []
            );
        }

        // SVG animation values can set an href: check them like URLs. A list of
        // values is judged by its first one, see animate in allowedHtml().
        $uriAttributes = fn(array $attributes): array => array_merge($attributes, ['values', 'from', 'to', 'by']);
        add_filter('wp_kses_uri_attributes', $uriAttributes);
        echo wp_kses($html, $allowed);
        remove_filter('wp_kses_uri_attributes', $uriAttributes);
    }

    /**
     * What views need on top of post content: form controls, inline styles and
     * inline SVG. A plugin whose HTML has tags of its own (a custom element, say)
     * adds them with the allowedHtml property of its Plugin constructor:
     * 'allowedHtml' => ['my-element' => ['src' => true]]
     * @return array<string,array<string,mixed>>
     */
    private static function allowedHtml(): array
    {
        $common = [
            'id' => true,
            'class' => true,
            'style' => true,
            'title' => true,
            'role' => true,
            'data-*' => true,
            'aria-label' => true,
            'aria-labelledby' => true,
        ];

        $tags = [
            'form' => ['action' => true, 'method' => true, 'enctype' => true, 'name' => true],
            'input' => [
                'type' => true, 'name' => true, 'value' => true, 'placeholder' => true, 'size' => true,
                'spellcheck' => true, 'autocomplete' => true, 'required' => true, 'checked' => true,
                'disabled' => true, 'readonly' => true, 'min' => true, 'max' => true, 'step' => true,
            ],
            'select' => ['name' => true, 'multiple' => true, 'required' => true, 'disabled' => true],
            'option' => ['value' => true, 'selected' => true, 'disabled' => true],
            'textarea' => ['placeholder' => true, 'required' => true],
            'style' => [],
            'template' => [],
            'svg' => [
                'width' => true, 'height' => true, 'viewbox' => true, 'preserveaspectratio' => true,
                'xmlns' => true, 'fill' => true,
            ],
            'g' => ['fill' => true],
            'defs' => [],
            'clippath' => [],
            'lineargradient' => [],
            'rect' => [
                'x' => true, 'y' => true, 'rx' => true, 'ry' => true, 'width' => true, 'height' => true,
                'fill' => true, 'clip-path' => true,
            ],
            'path' => ['d' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true],
            'stop' => ['offset' => true, 'stop-color' => true, 'stop-opacity' => true],
            'animate' => [
                // any other attribute (href) would let the values hold a javascript: URL
                'attributename' => ['required' => true, 'values' => ['offset']],
                'values' => true, 'keytimes' => true, 'dur' => true, 'repeatcount' => true,
            ],
        ];

        $allowed = wp_kses_allowed_html('post');

        foreach ([$tags, self::getProp('allowedHtml', [])] as $list) {
            foreach ($list as $tag => $attributes) {
                $allowed[$tag] = array_merge(
                    is_array($allowed[$tag] ?? null) ? $allowed[$tag] : [],
                    $common,
                    $attributes
                );
            }
        }

        return $allowed;
    }

    /**
     * @param string $viewName
     * @param array<mixed> $args
     * @return string
     */
    public static function view(string $viewName, array $args = []): string
    {
        ob_start();
        extract($args);

        // for use in templates
        $getImageUrl = fn($name) => self::getImageUrl($name);
        $view = fn($viewName, $args = []) => self::view($viewName, $args);
        $viewEcho = fn($viewName, $args = []) => self::viewEcho($viewName, $args);
        $ksesEcho = fn($html, $allowedHtml = []) => self::ksesEcho($html, $allowedHtml);

        include self::getProp('pluginDir') . 'views/' . $viewName . '.php';
        return ob_get_clean();
    }

    /**
     * @param string $viewName
     * @param array<mixed> $args
     * @param array<mixed> $allowedHtml
     * @return void
     */
    public static function viewEcho(string $viewName, array $args = [], array $allowedHtml = []): void
    {
        self::ksesEcho(self::view($viewName, $args), $allowedHtml);
    }

    /**
     * @param string $templateName
     * @param array<mixed> $args
     * @return string
     */
    public static function getTemplate(string $templateName, array $args = []): string
    {
        extract($args);
        ob_start();
        // for use in templates
        $ksesEcho = fn($html, $allowedHtml = []) => self::ksesEcho($html, $allowedHtml);
        include self::getProp('phDir') . 'templates/' . $templateName . '.php';
        return ob_get_clean();
    }

    /**
     * @param string $templateName
     * @param array<mixed> $args
     * @param array<mixed> $allowedHtml
     * @return void
     */
    public static function echoTemplate(string $templateName, array $args = [], array $allowedHtml = []): void
    {
        self::ksesEcho(self::getTemplate($templateName, $args), $allowedHtml);
    }

        /**
     * @param string $templateName
     * @param string $templateFile
     * @param array<mixed> $params
     * @return void
     */
    public static function registerPageTemplate(string $templateName, string $templateFile, array $params = []): void
    {
        add_filter('theme_page_templates', function ($templates) use ($templateName, $templateFile) {
            $templateFile = self::getProp('pluginKey') . $templateFile;
            return array_merge($templates, [$templateFile => esc_html($templateName)]);
        });

        add_filter('template_include', function ($template) use ($params) {
            global $post;

            if ($post && is_page()) {
                $pageTemplate = get_page_template_slug($post->ID);

                if (false !== strpos($pageTemplate, self::getProp('pluginKey'))) {
                    self::viewEcho(
                        'page-templates/' . str_replace(self::getProp('pluginKey'), '', $pageTemplate),
                        $params
                    );
                    exit();
                }
            }

            return $template;
        }, 99);
    }

    /**
     * @param string $jsonString
     * @param bool $array
     * @return object|array<mixed>
     */
    public static function parseJson(string $jsonString, bool $array = false): object|array
    {
        return json_decode(html_entity_decode(stripslashes($jsonString)), $array);
    }

    /**
     *
     * @param string $content
     * @return string
     */
    public static function catchShortcode(string $content): string
    {
        global $shortcode_tags; // phpcs:ignore
        $tagNames = array_keys($shortcode_tags); // phpcs:ignore
        $tagRegexp = join('|', array_map('preg_quote', $tagNames));

        // WARNING! Do not change this regex without changing do_shortcode_tag() and strip_shortcodes()
        $pattern = '(.?)\[(' . $tagRegexp . ')\b(.*?)(?:(\/))?\](?:(.+?)\[\/\2\])?(.?)';

        return preg_replace_callback('/' . $pattern . '/s', 'do_shortcode_tag', $content);
    }

        /**
     * @param string $imageName
     * @return string
     */
    public static function getImageUrl(string $imageName): string
    {
        return self::getProp('pluginUrl') . 'assets/images/' . $imageName;
    }

    /**
     * @param string $notice notice to be given
     * @param string $type error, success more
     * @param bool $dismissible in-dismissible button show and hide
     * @return void
     */
    public static function basicNotice(string $notice, string $type = 'success', bool $dismissible = false): void
    {
        self::ksesEcho(self::getTemplate('notice', [
            'type' => $type,
            'notice' => $notice,
            'dismissible' => $dismissible
        ]));
    }

    /**
     * @param string $notice notice to be given
     * @param string $type error, success more
     * @param bool $dismissible in-dismissible button show and hide
     * @return void
     */
    public static function notice(string $notice, string $type = 'success', bool $dismissible = false): void
    {
        $id = md5($notice . $type . $dismissible);

        $dismissed = get_option('bp_dismissed_notices', []);

        if (in_array($id, $dismissed)) {
            return;
        }

        // the template's own dismiss script; the notice text inside it went
        // through ksesEcho() without script already
        self::ksesEcho(self::getTemplate('notice', [
            'id' => $id,
            'type' => $type,
            'notice' => $notice,
            'dismissible' => $dismissible
        ]), $dismissible ? ['script' => []] : []);
    }

    /**
     * @param string $notice notice to be given
     * @param string $type error, success more
     * @param bool $dismissible in-dismissible button show and hide
     * @return void
     */
    public static function adminNotice(string $notice, string $type = 'success', bool $dismissible = false): void
    {
        add_action('admin_notices', function () use ($notice, $type, $dismissible): void {
            self::notice($notice, $type, $dismissible);
        });
    }
}
