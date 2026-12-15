<?php
/**
 * Language Switcher Web Component
 *
 * @package Universally
 */

namespace Universally;

if (!defined('ABSPATH')) {
    exit;
}

class LanguageSwitcher
{
    public function __construct()
    {
        add_shortcode('universally_switcher', [$this, 'renderShortcode']);
        add_action('wp_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('wp_footer', [$this, 'renderAutoSwitcher']);
        add_action('init', [$this, 'registerBlock']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueueEditorAssets']);
    }

    public function enqueueAssets(): void
    {
        if ($this->isCurrentPageExcluded()) {
            return;
        }

        wp_enqueue_script(
            'universally-switcher',
            UNIVERSALLY_PLUGIN_URI . 'assets/js/language-switcher.js',
            [],
            UNIVERSALLY_VERSION,
            true
        );
    }

    public function renderShortcode($atts = []): string
    {
        if ($this->isCurrentPageExcluded()) {
            return '';
        }

        // Extract style overrides before shortcode_atts filters them out
        $styleOverrides = $atts['style'] ?? [];
        if (!is_array($styleOverrides)) {
            $styleOverrides = [];
        }

        $atts = shortcode_atts([
            'show_flags' => null,
            'show_names' => null,
            'flag_style' => null,
        ], $atts);

        $overrides = array_filter($atts, fn($v) => $v !== null);

        if (isset($overrides['show_flags'])) {
            $overrides['show_flags'] = filter_var($overrides['show_flags'], FILTER_VALIDATE_BOOLEAN);
        }
        if (isset($overrides['show_names'])) {
            $overrides['show_names'] = filter_var($overrides['show_names'], FILTER_VALIDATE_BOOLEAN);
        }

        $config = $this->buildConfig($overrides, false);
        if (!$config) return '';

        return $this->renderElement($config, $styleOverrides);
    }

    public function renderAutoSwitcher(): void
    {
        $settings = $this->getSettings();
        if ($settings['implementation'] !== 'auto') return;
        if ($this->isCurrentPageExcluded()) return;

        $config = $this->buildConfig([], true);
        if (!$config) return;

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderElement returns pre-escaped HTML web component
        echo $this->renderElement($config);
    }

    public function registerBlock(): void
    {
        register_block_type(
            UNIVERSALLY_PLUGIN_DIR . 'panel/build/blocks/language-switcher',
            ['render_callback' => [$this, 'renderBlock']]
        );
    }

    public function renderBlock(array $attributes): string
    {
        if ($this->isCurrentPageExcluded()) {
            return '';
        }

        $overrides = [];

        if (!empty($attributes['showFlags'])) {
            $overrides['show_flags'] = $attributes['showFlags'] === 'true';
        }
        if (!empty($attributes['showNames'])) {
            $overrides['show_names'] = $attributes['showNames'] === 'true';
        }
        if (!empty($attributes['flagStyle'])) {
            $overrides['flag_style'] = $attributes['flagStyle'];
        }

        $config = $this->buildConfig($overrides, false);
        if (!$config) return '';

        return $this->renderElement($config);
    }

    public function enqueueEditorAssets(): void
    {
        // Enqueue the Web Component script so the preview renders in the editor
        wp_enqueue_script(
            'universally-switcher',
            UNIVERSALLY_PLUGIN_URI . 'assets/js/language-switcher.js',
            [],
            UNIVERSALLY_VERSION,
            true
        );

        // Localize language data + global settings onto the block's auto-registered
        // editor script handle. WordPress derives this handle from the block name
        // (universally/language-switcher → universally-language-switcher-editor-script).
        // This guarantees the data is inlined before the block's edit.tsx executes.
        $settings = $this->getSettings();

        wp_localize_script(
            'universally-language-switcher-editor-script',
            'universallyBlockData',
            [
                'languages' => array_values(universally_get_switcher_urls()),
                'settings' => [
                    'showFlags' => $settings['show_country_flags'],
                    'showNames' => $settings['show_language_names'],
                    'flagStyle' => $settings['flag_style'],
                    'rememberLanguage' => universally_remember_language_enabled(),
                ],
                'styleAttr' => $this->buildStyleAttr(),
            ]
        );
    }

    private function buildConfig(array $overrides, bool $fixed): ?array
    {
        $languages = universally_get_switcher_urls();
        if (empty($languages)) return null;

        $settings = $this->getSettings();

        $config = [
            'languages' => array_values($languages),
            'showNames' => $overrides['show_names'] ?? $settings['show_language_names'],
            'showFlags' => $overrides['show_flags'] ?? $settings['show_country_flags'],
            'flagStyle' => $overrides['flag_style'] ?? $settings['flag_style'],
            'rememberLanguage' => universally_remember_language_enabled(),
        ];

        if ($fixed) {
            $config['fixed'] = true;
            $config['position'] = $settings['position'];
        }

        /**
         * Filter the language switcher config before it is rendered.
         *
         * Shared by all three render paths — shortcode, auto-insert and block.
         * `languages` carries the entries from universally_get_switcher_urls()
         * (url, isCurrent, hreflang); `rememberLanguage` mirrors the "Remember
         * visitor's language" setting so the component only writes its cookie
         * when the server will honor it; the rest are display options. `fixed`
         * and `position` are present only for the auto-inserted switcher.
         *
         * Return an empty array to render no switcher for this instance.
         *
         * @param array $config    The config passed to the web component.
         * @param bool  $fixed     Whether this is the auto-inserted (fixed) switcher.
         * @param array $overrides Per-instance overrides from the shortcode or block.
         */
        $config = apply_filters('universally_switcher_config', $config, $fixed, $overrides);

        return (is_array($config) && !empty($config)) ? $config : null;
    }

    private function renderElement(array $config, array $styleOverrides = []): string
    {
        // Hex-escape every character that means something in HTML. esc_attr()
        // does not double-encode, so an entity smuggled in through the request
        // URI (e.g. "&quot;") would otherwise survive it, be decoded by the
        // browser and break out of a JSON string before JSON.parse() runs.
        $json = wp_json_encode(
            $config,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
        );
        $style = $this->buildStyleAttr($styleOverrides);
        $styleAttr = $style ? " style='" . esc_attr($style) . "'" : '';
        $html = "<universally-switcher data-config='" . esc_attr($json) . "'" . $styleAttr . "></universally-switcher>";

        /**
         * Filter the language switcher markup.
         *
         * The single choke point for all three render paths — shortcode,
         * auto-insert and block — so one callback covers every switcher on the
         * page. Wrap it in your own markup, or return an empty string to drop
         * it. The result is echoed as-is, so escape anything you add.
         *
         * @param string $html   The web component markup.
         * @param array  $config The config it was built from.
         */
        return (string) apply_filters('universally_switcher_html', $html, $config);
    }

    private function buildStyleAttr(array $styleOverrides = []): string
    {
        $stored = get_option('universally_settings', []);
        if (!is_array($stored)) {
            $stored = [];
        }

        $map = [
            'trigger_bg'           => '--universally-trigger-bg',
            'trigger_text'         => '--universally-trigger-text',
            'trigger_border'       => '--universally-trigger-border',
            'trigger_border_hover' => '--universally-trigger-border-hover',
            'trigger_radius'       => '--universally-trigger-radius',
            'dropdown_bg'          => '--universally-dropdown-bg',
            'dropdown_text'        => '--universally-dropdown-text',
            'dropdown_border'      => '--universally-dropdown-border',
            'dropdown_hover_bg'    => '--universally-dropdown-hover-bg',
            'dropdown_radius'      => '--universally-dropdown-radius',
        ];

        // Defaults applied when a setting isn't stored, so the switcher matches the
        // admin-panel preview even before anything is saved. Mirrors the schema
        // defaults in settings.php (the range fields default to 6). Colors are left
        // unset here on purpose: the stylesheet's var() fallbacks carry the same hex
        // values as the schema defaults in settings.php, so an unsaved site renders
        // exactly what the panel shows.
        $defaults = [
            'trigger_radius'  => '6',
            'dropdown_radius' => '6',
        ];

        // Range fields store a bare number ("6"); these CSS vars feed border-radius,
        // which needs a length unit. Append px to unitless numeric values.
        $pixelKeys = ['trigger_radius', 'dropdown_radius'];

        // Merge: style overrides take priority over admin panel defaults
        $merged = array_merge($stored, $styleOverrides);

        $vars = [];
        foreach ($map as $key => $varName) {
            $value = trim((string) ($merged[$key] ?? ''));
            if ($value === '' && isset($defaults[$key])) {
                $value = $defaults[$key];
            }
            if ($value === '') {
                continue;
            }
            if (in_array($key, $pixelKeys, true) && is_numeric($value)) {
                $value .= 'px';
            }
            $vars[] = $varName . ':' . $value;
        }

        return implode(';', $vars);
    }

    private function getSettings(): array
    {
        $stored = get_option('universally_settings', []);
        if (!is_array($stored)) $stored = [];

        return [
            'implementation' => $stored['implementation'] ?? 'auto',
            'position' => $stored['position'] ?? 'bottom_right',
            'show_language_names' => $stored['show_language_names'] ?? true,
            'show_country_flags' => $stored['show_country_flags'] ?? true,
            'flag_style' => $stored['flag_style'] ?? 'rounded',
        ];
    }

    private function isCurrentPageExcluded(): bool
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- URL is parsed by wp_parse_url; sanitize_text_field would strip percent-encoded UTF-8.
        $currentPath = wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/';

        // UnifiedBuffer strips the language prefix from REQUEST_URI before WP's router
        // runs, but be defensive in case this is called from a non-buffered path.
        $currentLang = universally_get_current_lang();
        if ($currentLang !== null) {
            $currentPath = preg_replace('#^/' . preg_quote($currentLang, '#') . '(/|$)#', '/$1', $currentPath);
        }

        return universally_path_is_excluded($currentPath);
    }
}
