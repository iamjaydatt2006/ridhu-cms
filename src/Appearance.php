<?php

declare(strict_types=1);

namespace App;

/**
 * Website appearance: branding, header, homepage sections, footer, typography,
 * layout and theme colours, edited in Admin → Appearance.
 *
 * Every option is an ordinary setting key (existing keys such as site_name and
 * brand_color are reused, so there is one source of truth). Editing works on a
 * draft: saveDraft() stores the values as JSON in `appearance_draft`, the admin
 * previews the site with ?ap_preview=1 (the draft is overlaid on the settings for
 * that request only), and publish() writes the draft to the live keys. reset()
 * restores the defaults and keeps the previous values in `appearance_backup`.
 *
 * Menus are edited in Admin → Navigation (App\Nav) and change when they are saved.
 */
final class Appearance
{
    private const DRAFT  = 'appearance_draft';
    private const BACKUP = 'appearance_backup';

    /**
     * Fonts the site can use: key => [label, CSS stack, Google Fonts family spec ('' = no download)].
     * The site has two roles (assets/css/site.css): the interface font (logo, menus, labels, buttons, dates, footer)
     * and the editorial font (headlines and article text). Defaults: Montserrat and Faustina. Each stack starts with
     * a metric-matched local fallback (see site.css) so text does not jump when the web font arrives.
     */
    public const FONTS = [
        'montserrat' => ['Montserrat', '"Montserrat", "Montserrat Fallback", "Noto Sans Devanagari", system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif', 'Montserrat:wght@400..800'],
        'faustina'   => ['Faustina (serif)', '"Faustina", "Faustina Fallback", "Noto Serif Devanagari", Georgia, "Times New Roman", serif', 'Faustina:ital,wght@0,400..700;1,400..700'],
        'inter'      => ['Inter', '"Inter", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", "Noto Sans Devanagari", Arial, sans-serif', 'Inter:opsz,wght@14..32,400..800'],
        'noto-sans'  => ['Noto Sans', '"Noto Sans", "Noto Sans Devanagari", system-ui, Arial, sans-serif', 'Noto+Sans:wght@400..800'],
        'roboto'     => ['Roboto', 'Roboto, system-ui, Arial, sans-serif', 'Roboto:wght@400;500;700;900'],
        'merriweather' => ['Merriweather (serif)', 'Merriweather, Georgia, "Times New Roman", serif', 'Merriweather:wght@400;700;900'],
        'source-serif' => ['Source Serif 4 (serif)', '"Source Serif 4", Georgia, "Times New Roman", serif', 'Source+Serif+4:opsz,wght@8..60,400..800'],
        'system'     => ['System UI (no download)', 'system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", Arial, sans-serif', ''],
    ];

    /** Default homepage blocks (the layout the site shipped with). */
    /**
     * The homepage plan when Admin → Appearance → Homepage was never saved: the major sections each get their own
     * block, every other menu category is grouped in "More Beats" (a block of type beats with no categories = every
     * active "Show in menu" category that has no block of its own). Blocks whose category does not exist, or that have
     * no story to show, are left out (index.php).
     */
    public const HOME_DEFAULT = [
        ['type' => 'lead',  'cats' => ['india'],            'limit' => 6, 'visible' => true, 'source' => 'auto', 'ids' => []],
        ['type' => 'grid3', 'cats' => ['world'],            'limit' => 6, 'visible' => true, 'source' => 'auto', 'ids' => []],
        ['type' => 'grid3', 'cats' => ['sports'],           'limit' => 6, 'visible' => true, 'source' => 'auto', 'ids' => []],
        ['type' => 'grid3', 'cats' => ['entertainment'],    'limit' => 6, 'visible' => true, 'source' => 'auto', 'ids' => []],
        ['type' => 'grid3', 'cats' => ['business'],         'limit' => 6, 'visible' => true, 'source' => 'auto', 'ids' => []],
        ['type' => 'grid3', 'cats' => ['education-career'], 'limit' => 6, 'visible' => true, 'source' => 'auto', 'ids' => []],
        ['type' => 'beats', 'cats' => [],                   'limit' => 3, 'visible' => true, 'source' => 'auto', 'ids' => [], 'title' => 'More Beats'],
    ];

    /**
     * key => [group, type, default, label, options]
     * types: text, textarea, image, color, bool, select, range, blocks
     */
    public static function fields(): array
    {
        $fonts = array_map(static fn (array $f): string => $f[0], self::FONTS);
        return [
            // Branding
            'site_name'         => ['branding', 'text', '', 'Site name', ['max' => 80, 'required' => true]],
            'site_tagline'      => ['branding', 'text', '', 'Tagline', ['max' => 160]],
            'default_meta_desc' => ['branding', 'textarea', '', 'Site description (search engines, sharing)', ['max' => 300]],
            'brand_logo'        => ['branding', 'image', '', 'Logo', []],
            'brand_logo_mobile' => ['branding', 'image', '', 'Mobile logo (small screens; blank = main logo)', []],
            'brand_favicon'     => ['branding', 'image', '', 'Favicon', []],
            'brand_logo_light'  => ['branding', 'image', '', 'Footer logo (blank = main logo)', []],
            'footer_about'      => ['branding', 'textarea', '', 'Footer text about the site', ['max' => 600]],
            // Header
            'ap_header_layout'  => ['header', 'select', 'centered', 'Header layout', ['options' => ['centered' => 'Logo centred above the menu', 'left' => 'Logo on the left', 'compact' => 'Compact: logo inside the menu bar']]],
            'ap_header_height'  => ['header', 'select', 'normal', 'Header height', ['options' => ['compact' => 'Compact', 'normal' => 'Normal', 'tall' => 'Tall']]],
            'ap_show_util'      => ['header', 'bool', '1', 'Show the top bar (date, links, follow icons)', []],
            'ap_show_trending'  => ['header', 'bool', '1', 'Show trending topics', []],
            'ap_show_breaking'  => ['header', 'bool', '1', 'Show the breaking / latest ticker', []],
            'ap_show_header_ad' => ['header', 'bool', '1', 'Show the header advertisement', []],
            'ap_header_bg'      => ['header', 'color', '', 'Header background', []],
            'ap_menu_bg'        => ['header', 'color', '', 'Menu bar background', []],
            'ap_nav_text'       => ['header', 'color', '', 'Menu text colour', []],
            // Homepage
            'ap_home_top'       => ['home', 'bool', '1', 'Top band (lead story, headlines, Just In)', []],
            'ap_home_sidebar'   => ['home', 'bool', '1', 'Right column (Most Read)', []],
            'ap_home_stories'   => ['home', 'bool', '1', 'Web stories strip', []],
            'ap_home_stories_min' => ['home', 'range', '4', 'Web stories strip: shown from this many published stories', ['min' => 1, 'max' => 12, 'step' => 1]],
            'ap_home_blocks'    => ['home', 'blocks', '', 'Category sections', []],
            // Footer
            'ap_ft_show'        => ['footer', 'bool', '1', 'Show the footer columns (the bottom bar always shows)', []],
            'ap_ft_brand'       => ['footer', 'bool', '1', 'Column 1: logo, about text and follow icons', []],
            'ap_ft_identity'    => ['footer', 'text', '', 'Editorial identity line under the about text (blank = site tagline)', ['max' => 160]],
            'ap_ft_sections'    => ['footer', 'bool', '1', 'Categories column (Navigation → Footer categories)', []],
            'ap_ft_company'     => ['footer', 'bool', '1', 'Newsroom column, shown first after the brand (Navigation → Footer navigation)', []],
            'ap_ft_contact'     => ['footer', 'bool', '1', 'Contact column: contact details and the Footer contact & support links', []],
            'ap_ft_newsletter'  => ['footer', 'bool', '0', 'Newsletter sign-up in the contact column', []],
            'ap_ft_t_sections'  => ['footer', 'text', 'Sections', 'Categories column title', ['max' => 40]],
            'ap_ft_t_company'   => ['footer', 'text', 'Company', 'Newsroom column title', ['max' => 40]],
            'ap_ft_t_contact'   => ['footer', 'text', 'Contact', 'Contact column title', ['max' => 40]],
            'ap_ft_news_text'   => ['footer', 'text', 'Get the day\'s top stories in your inbox.', 'Newsletter text', ['max' => 160]],
            'ap_ft_copyright'   => ['footer', 'text', '© {{year}} {{site_name}}. All rights reserved.', 'Copyright line ({{year}} and {{site_name}} are filled in)', ['max' => 200]],
            'ap_ft_credit'      => ['footer', 'bool', '1', 'Show the credit line (Settings → Branding & Credits) in the bottom bar', []],
            'ap_footer_bg'      => ['footer', 'color', '', 'Footer background', []],
            'ap_footer_text'    => ['footer', 'color', '', 'Footer text colour', []],
            'ap_footer_link'    => ['footer', 'color', '', 'Footer link hover / accent colour', []],
            // Typography
            'ap_font_body'      => ['typography', 'select', 'montserrat', 'Interface font (logo, menus, labels, buttons, dates, footer)', ['options' => $fonts]],
            'ap_font_heading'   => ['typography', 'select', 'faustina', 'Editorial font (headlines and article text)', ['options' => $fonts]],
            'ap_font_scale'     => ['typography', 'range', '100', 'Text size (%)', ['min' => 90, 'max' => 115, 'step' => 5]],
            'ap_heading_weight' => ['typography', 'select', '700', 'Headline weight', ['options' => ['600' => 'Semibold', '700' => 'Bold', '800' => 'Extra bold']]],
            'ap_prose_size'     => ['typography', 'select', 'normal', 'Article text size', ['options' => ['normal' => 'Normal (17–18px)', 'large' => 'Large (19–20px)']]],
            // Layout
            'ap_wrap'           => ['layout', 'range', '1200', 'Page width (px)', ['min' => 1080, 'max' => 1440, 'step' => 40]],
            'ap_side_w'         => ['layout', 'select', '300', 'Right column width', ['options' => ['300' => '300px (standard ad)', '336' => '336px (large rectangle ad)']]],
            // Theme colours
            'brand_color'       => ['theme', 'color', '', 'Brand colour (accents, labels, links)', []],
            'button_color'      => ['theme', 'color', '', 'Button colour', []],
            'icon_color'        => ['theme', 'color', '', 'Icon colour', []],
            'heading_color'     => ['theme', 'color', '', 'Headline colour', []],
            'ap_text_color'     => ['theme', 'color', '', 'Body text colour', []],
            'ap_bg_color'       => ['theme', 'color', '', 'Page background', []],
            'ap_line_color'     => ['theme', 'color', '', 'Lines and borders', []],
        ];
    }

    public const GROUPS = [
        'branding'   => ['Branding', 'fa-id-badge'],
        'header'     => ['Header', 'fa-window-maximize'],
        'home'       => ['Homepage', 'fa-house'],
        'footer'     => ['Footer', 'fa-shoe-prints'],
        'typography' => ['Typography', 'fa-font'],
        'layout'     => ['Layout', 'fa-table-columns'],
        'theme'      => ['Theme colours', 'fa-palette'],
    ];

    /** Live value of an appearance option (draft when previewing). */
    public static function get(string $key): string
    {
        $f = self::fields()[$key] ?? null;
        $v = Settings::get($key, null);
        return ($v === null || $v === '') ? (string) ($f[2] ?? '') : $v;
    }

    public static function on(string $key): bool
    {
        return self::get($key) === '1';
    }

    /** @return array<string,string> current draft, or [] */
    public static function draft(): array
    {
        $d = json_decode((string) (Settings::raw(self::DRAFT) ?? ''), true);
        return is_array($d) ? array_map('strval', $d) : [];
    }

    /**
     * Validate submitted values. Unknown keys are ignored.
     * @param array<string,mixed> $in
     * @param string $only validate just this group (unchecked boxes of other groups are not touched)
     * @return array{0:array<string,string>,1:list<string>} [clean values, errors]
     */
    public static function validate(array $in, string $only = ''): array
    {
        $out = [];
        $err = [];
        foreach (self::fields() as $key => [$group, $type, $def, $label, $opt]) {
            if ($only !== '' && $group !== $only) {
                continue;   // a form posts one group; leave the others untouched
            }
            if ($type === 'bool') {
                $out[$key] = !empty($in[$key]) ? '1' : '0';
                continue;
            }
            if (!array_key_exists($key, $in)) {
                continue;
            }
            $v = is_string($in[$key]) ? trim($in[$key]) : '';
            switch ($type) {
                case 'text':
                case 'textarea':
                    $v = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v);
                    if (isset($opt['max']) && mb_strlen($v) > $opt['max']) {
                        $err[] = $label . ': at most ' . $opt['max'] . ' characters.';
                        $v = mb_substr($v, 0, (int) $opt['max']);
                    }
                    if (!empty($opt['required']) && $v === '') {
                        $err[] = $label . ' cannot be empty.';
                        continue 2;
                    }
                    break;
                case 'color':
                    if ($v !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $v)) {
                        $err[] = $label . ': use a colour like #1a3e8c.';
                        continue 2;
                    }
                    $v = strtolower($v);
                    break;
                case 'image':
                    if ($v !== '' && !preg_match('#^(/assets/[A-Za-z0-9._/-]+|https?://[^\s"<>]+)$#', $v)) {
                        $err[] = $label . ': choose an uploaded image or an https:// address.';
                        continue 2;
                    }
                    break;
                case 'select':
                    if (!array_key_exists($v, $opt['options'])) {
                        $v = (string) $def;
                    }
                    break;
                case 'range':
                    $n = filter_var($v, FILTER_VALIDATE_INT);
                    $v = (string) ($n === false ? (int) $def : max((int) $opt['min'], min((int) $opt['max'], (int) $n)));
                    break;
                case 'blocks':
                    $v = json_encode(self::cleanBlocks(json_decode($v, true)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
                    break;
            }
            $out[$key] = $v;
        }
        return [$out, $err];
    }

    /** @return list<array{type:string,cats:list<string>,limit:int,visible:bool,source:string,ids:list<int>}> */
    public static function cleanBlocks(mixed $raw): array
    {
        if (!is_array($raw)) {
            return self::HOME_DEFAULT;
        }
        $out = [];
        foreach (array_slice($raw, 0, 30) as $b) {
            if (!is_array($b)) {
                continue;
            }
            $type = in_array($b['type'] ?? '', ['lead', 'grid3', 'pair', 'list', 'beats'], true) ? (string) $b['type'] : 'grid3';
            $cats = array_values(array_unique(array_filter(array_map(static fn ($c): string => (string) preg_replace('/[^a-z0-9-]/', '', strtolower((string) $c)), (array) ($b['cats'] ?? [])))));
            $cats = array_slice($cats, 0, $type === 'beats' ? 12 : ($type === 'pair' ? 2 : 1));   // beats: none = automatic
            $ids  = array_values(array_unique(array_filter(array_map('intval', (array) ($b['ids'] ?? [])), static fn (int $i): bool => $i > 0)));
            $out[] = [
                'type'    => $type,
                'cats'    => $cats,
                'limit'   => $type === 'beats' ? max(2, min(6, (int) ($b['limit'] ?? 3))) : max(3, min(12, (int) ($b['limit'] ?? 6))),
                'visible' => !empty($b['visible']),
                'source'  => $type !== 'beats' && ($b['source'] ?? '') === 'manual' ? 'manual' : 'auto',
                'ids'     => array_slice($ids, 0, 12),
                'title'   => mb_substr(trim((string) ($b['title'] ?? '')), 0, 60),
            ];
        }
        return $out;
    }

    /** Homepage blocks in effect (draft when previewing). */
    public static function homeBlocks(): array
    {
        $raw = Settings::get('ap_home_blocks', '');
        return $raw === null || $raw === '' ? self::HOME_DEFAULT : self::cleanBlocks(json_decode($raw, true));
    }

    /** Merge values into the draft, keeping only those that differ from what is live. */
    public static function saveDraft(array $clean): void
    {
        $fields = self::fields();
        $draft  = array_merge(self::draft(), $clean);
        foreach ($draft as $k => $v) {
            $live = (string) (Settings::raw($k) ?? '');
            if ($live === '') {
                $live = (string) ($fields[$k][2] ?? '');
                if (($fields[$k][1] ?? '') === 'color') { $live = Settings::brand($k, ''); }
                if (($fields[$k][1] ?? '') === 'blocks') { $live = (string) json_encode(self::HOME_DEFAULT, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); $v = (string) json_encode(self::cleanBlocks(json_decode((string) $v, true)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); $live = (string) json_encode(self::cleanBlocks(json_decode($live, true)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
            }
            if ((string) $v === $live) {
                unset($draft[$k]);
            }
        }
        Settings::set(self::DRAFT, $draft === [] ? '' : (string) json_encode($draft, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public static function discardDraft(): void
    {
        Settings::set(self::DRAFT, '');
    }

    /** Make the draft live. Returns the number of options written. */
    public static function publish(): int
    {
        $d = self::draft();
        if ($d === []) {
            return 0;
        }
        $backup = [];
        foreach (array_keys($d) as $k) {
            $backup[$k] = (string) (Settings::raw($k) ?? '');
        }
        Settings::set(self::BACKUP, (string) json_encode($backup, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        Settings::setMany($d);
        self::discardDraft();
        self::flushCaches();
        return count($d);
    }

    /** Restore defaults for one group (or all, $group = ''). Previous values go to the backup. */
    public static function reset(string $group = ''): void
    {
        $backup = [];
        $pairs  = [];
        foreach (self::fields() as $key => [$g, $type, $def]) {
            if ($group !== '' && $g !== $group) {
                continue;
            }
            if ($g === 'branding') {
                continue;   // never wipe the site's name, logos or texts with a reset
            }
            $backup[$key] = (string) (Settings::raw($key) ?? '');
            $pairs[$key]  = $type === 'blocks' ? '' : (string) $def;
        }
        Settings::set(self::BACKUP, (string) json_encode($backup, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        Settings::setMany($pairs);
        self::discardDraft();
        self::flushCaches();
    }

    /** Undo the last publish or reset. */
    public static function undo(): bool
    {
        $b = json_decode((string) (Settings::raw(self::BACKUP) ?? ''), true);
        if (!is_array($b) || $b === []) {
            return false;
        }
        Settings::setMany(array_map('strval', $b));
        Settings::set(self::BACKUP, '');
        self::flushCaches();
        return true;
    }

    public static function hasBackup(): bool
    {
        return trim((string) (Settings::raw(self::BACKUP) ?? '')) !== '';
    }

    /** ?ap_preview=1 by someone allowed to edit appearance: overlay the draft for this request. */
    public static function bootPreview(): bool
    {
        if (($_GET['ap_preview'] ?? '') !== '1' || !Auth::check() || !Auth::can('appearance')) {
            return false;
        }
        $d = self::draft();
        if ($d !== []) {
            Settings::overlay($d);
        }
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store');
        return true;
    }

    private static function flushCaches(): void
    {
        foreach (glob(APP_ROOT . '/storage/cache/home_*.cache') ?: [] as $f) {
            @unlink($f);
        }
    }

    /**
     * Preconnect + one stylesheet request for the web fonts in use (both roles in a single URL, each family once,
     * only the weight range the site uses, font-display: swap). '' when both fonts are local (System UI).
     */
    public static function fontLink(): string
    {
        $fams = [];
        foreach (['ap_font_body', 'ap_font_heading'] as $k) {
            $key = self::get($k);
            $spec = (self::FONTS[$key] ?? self::FONTS[$k === 'ap_font_body' ? 'montserrat' : 'faustina'])[2];
            if ($spec === '') {
                continue;
            }
            if ($k === 'ap_font_heading' && self::get('ap_heading_weight') === '800') {
                $spec = str_replace(['400..700', 'wght@400;700;900'], ['400..800', 'wght@400;700;900'], $spec);   // extra-bold headlines
            }
            $fams[explode(':', $spec)[0]] = $spec;                // one entry per family (both roles may use the same font)
        }
        if ($fams === []) {
            return '';
        }
        $url = 'https://fonts.googleapis.com/css2?family=' . implode('&family=', array_values($fams)) . '&display=swap';
        return '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n"
            . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n"
            . '<link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . "\n";
    }

    /**
     * The typography settings for the admin editor's text area (.rt-content): the site's fonts, headline weight, text
     * size and text colour, scoped to the editor so the admin's own interface is unchanged ('' when all are default).
     */
    public static function contentCss(): string
    {
        $d = [];
        $body = self::get('ap_font_body');
        $head = self::get('ap_font_heading');
        if ($body !== 'montserrat' && isset(self::FONTS[$body])) { $d[] = '--font-ui:' . self::FONTS[$body][1]; }
        if ($head !== 'faustina' && isset(self::FONTS[$head])) { $d[] = '--font-editorial:' . self::FONTS[$head][1]; }
        if (in_array(self::get('ap_heading_weight'), ['600', '800'], true)) { $d[] = '--fw-headline:' . (int) self::get('ap_heading_weight'); }
        if (self::get('ap_prose_size') === 'large') { $d[] = '--fs-prose:clamp(1.1875rem, 1.1rem + 0.3vw, 1.25rem)'; }
        if (preg_match('/^#[0-9a-f]{6}$/i', self::get('ap_text_color'))) { $d[] = '--ink-2:' . strtolower(self::get('ap_text_color')); }
        return $d === [] ? '' : '<style id="ap-content-css">.rt-content{' . implode(';', $d) . '}</style>';
    }

    /** CSS custom properties for typography, layout, header and theme options ('' when all are default). */
    public static function css(): string
    {
        $d = [];
        $hex = static fn (string $k): string => preg_match('/^#[0-9a-f]{6}$/i', self::get($k)) ? strtolower(self::get($k)) : '';
        $body = self::get('ap_font_body');
        $head = self::get('ap_font_heading');
        $extra = '';
        if ($body !== 'montserrat' && isset(self::FONTS[$body])) { $d[] = '--font-ui:' . self::FONTS[$body][1]; }
        if ($head !== 'faustina' && isset(self::FONTS[$head])) { $d[] = '--font-editorial:' . self::FONTS[$head][1]; }
        if (in_array(self::get('ap_heading_weight'), ['600', '800'], true)) { $d[] = '--fw-headline:' . (int) self::get('ap_heading_weight'); }
        $wrap = (int) self::get('ap_wrap');
        if ($wrap !== 1200) { $d[] = '--wrap:' . $wrap . 'px'; }
        if (self::get('ap_side_w') === '336') { $d[] = '--side-w:336px'; }
        if (self::get('ap_prose_size') === 'large') { $d[] = '--fs-prose:clamp(1.1875rem, 1.1rem + 0.3vw, 1.25rem)'; }
        foreach (['ap_text_color' => '--ink-2', 'ap_bg_color' => '--bg', 'ap_line_color' => '--line', 'ap_header_bg' => '--header-bg', 'ap_nav_text' => '--menu-fg', 'ap_menu_bg' => '--ap-menu-bg', 'ap_footer_bg' => '--ap-footer-bg', 'ap_footer_text' => '--ap-footer-text', 'ap_footer_link' => '--ap-footer-link'] as $k => $var) {
            if (($c = $hex($k)) !== '') { $d[] = $var . ':' . $c; }
        }
        $h = ['compact' => '8px', 'normal' => '', 'tall' => '28px'][self::get('ap_header_height')] ?? '';
        if ($h !== '') { $d[] = '--mast-py:' . $h; }
        $css = ($d === [] ? '' : ':root{' . implode(';', $d) . '}') . $extra;
        // Dark menu bar or footer: switch their text to light colours so it stays readable (WCAG AA).
        $dark = static function (string $hex): bool {
            if (!preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m)) { return false; }
            $l = static fn (string $c): float => ($v = hexdec($c) / 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            return 0.2126 * $l($m[1]) + 0.7152 * $l($m[2]) + 0.0722 * $l($m[3]) < 0.18;
        };
        if ($dark($hex('ap_menu_bg')) && $hex('ap_nav_text') === '') {
            $css .= '.tp-nav{--menu-fg:#f2f2f2;--ink:#fff;--line:rgba(255,255,255,.2)}.tp-nav .icon-btn{color:#fff}';
        }
        // footer background: App\Theme (Branding → Footer colour, or this Appearance colour when set) also picks its text colours
        if ($dark($hex('ap_header_bg'))) {
            $css .= '.site-header{--ink:#fff;--ink-2:#ececec;--muted:#d0d0d0;--line:rgba(255,255,255,.2)}';
        }
        $scale = (int) self::get('ap_font_scale');
        if ($scale !== 100) { $css .= 'html{font-size:' . $scale . '%}'; }
        return $css === '' ? '' : '<style id="ap-css">' . $css . '</style>';
    }
}
