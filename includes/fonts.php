<?php
// Fonts for the text watermark: the shipped ones, the CJK fonts downloaded on request,
// which characters a font has, and picking a font for characters the current one lacks
if (!defined('WPINC')) {
    exit;
}

// Every font: setting value => definition.
// Shipped fonts ('file' in fonts/): static TTF with Latin and Cyrillic (including Ukrainian),
// Apache 2.0 (Roboto) or the SIL Open Font License; the licenses are next to the files.
// Downloadable fonts ('download'): Google Noto CJK (SIL Open Font License), 5.5-10 MB each, so they
// are not shipped; downloaded on request into uploads/robo-watermark-fonts/ from a fixed version on
// Google Fonts (a static TTF, the same glyphs as the noto-cjk Sans2.004 subset) and checked by size
// and SHA-256. 'covers' (Unicode blocks) is what they are known to have before
// download, 'prefer' the blocks that only this font is the right choice for, 'locales' the site
// languages it is preferred for when several fit (Chinese characters alone fit them all)
function robo_watermark_fonts() {
    $google = 'https://fonts.gstatic.com/s/';
    // Latin, punctuation, basic Russian Cyrillic, CJK symbols, kana, CJK ideographs, full-width forms
    $cjk = array(
        array(0x20, 0x7E), array(0xA0, 0xFF), array(0x401, 0x401), array(0x410, 0x451), array(0x2000, 0x206F),
        array(0x3000, 0x30FF), array(0x3400, 0x4DBF), array(0x4E00, 0x9FFF), array(0xFF00, 0xFFEF),
    );
    $hangul = array(array(0x1100, 0x11FF), array(0x3130, 0x318F), array(0xAC00, 0xD7AF));
    return array(
        'roboto' => array('label' => 'Roboto', 'file' => 'Roboto-Regular.ttf'),
        'roboto-bold' => array('label' => 'Roboto Bold', 'file' => 'Roboto-Bold.ttf'),
        'open-sans' => array('label' => 'Open Sans', 'file' => 'OpenSans-Regular.ttf'),
        'montserrat-bold' => array('label' => 'Montserrat Bold', 'file' => 'Montserrat-Bold.ttf'),
        'oswald' => array('label' => 'Oswald', 'file' => 'Oswald-Regular.ttf'),
        'pt-serif' => array('label' => 'PT Serif', 'file' => 'PTSerif-Regular.ttf'),
        'lobster' => array('label' => 'Lobster', 'file' => 'Lobster-Regular.ttf'),
        'roboto-mono' => array('label' => 'Roboto Mono', 'file' => 'RobotoMono-Regular.ttf'),
        'noto-sans-sc' => array(
            'label' => 'Noto Sans SC (简体中文)',
            'file' => 'NotoSansSC-Regular.ttf',
            'download' => array('url' => $google . 'notosanssc/v41/k3kCo84MPvpLmixcA63oeAL7Iqp5IZJF9bmaG9_FnYw.ttf', 'bytes' => 10540644, 'sha256' => '450625c8d46ab3df97b7904ded955ec2746d17ec76740cb1e91d1ba63a0f89af'),
            'covers' => $cjk,
            'prefer' => array(),
            'locales' => array('zh_CN', 'zh_SG'),
        ),
        'noto-sans-tc' => array(
            'label' => 'Noto Sans TC (繁體中文)',
            'file' => 'NotoSansTC-Regular.ttf',
            'download' => array('url' => $google . 'notosanstc/v40/-nFuOG829Oofr2wohFbTp9ifNAn722rq0MXz76Cy_Co.ttf', 'bytes' => 7090820, 'sha256' => '619662a0583f38311e92666927e5edbfd30f2a1fbe8593685660bd11bdd46a10'),
            'covers' => $cjk,
            'prefer' => array(),
            'locales' => array('zh_TW', 'zh_HK'),
        ),
        'noto-sans-jp' => array(
            'label' => 'Noto Sans JP (日本語)',
            'file' => 'NotoSansJP-Regular.ttf',
            'download' => array('url' => $google . 'notosansjp/v57/-F6jfjtqLzI2JPCgQBnw7HFyzSD-AsregP8VFBEj75s.ttf', 'bytes' => 5703608, 'sha256' => 'f037d714109f22d57ce75fd9a6b9d23439c903061fb11106c070b2dcc03f2021'),
            'covers' => $cjk,
            // Hiragana and katakana: the text is Japanese
            'prefer' => array(array(0x3040, 0x30FF)),
            'locales' => array('ja'),
        ),
        'noto-sans-kr' => array(
            'label' => 'Noto Sans KR (한국어)',
            'file' => 'NotoSansKR-Regular.ttf',
            'download' => array('url' => $google . 'notosanskr/v40/PbyxFmXiEBPT4ITbgNA5Cgms3VYcOA-vvnIzzuoyeLQ.ttf', 'bytes' => 6170740, 'sha256' => '84e2b8acadd0a01af9f0de6b0a2d29117fb5b0eabd7c2f8353d9d2da0461d5fa'),
            // Sorted: robo_watermark_ranges_contain() searches binary
            'covers' => robo_watermark_merge_ranges(array_merge($cjk, $hangul)),
            'prefer' => $hangul,
            'locales' => array('ko_KR'),
        ),
    );
}

// Folder for downloaded fonts. In uploads, not in the plugin folder, so they survive plugin updates
function robo_watermark_fonts_upload_dir() {
    return trailingslashit(wp_upload_dir(null, false)['basedir']) . 'robo-watermark-fonts';
}

// Path of a font file; an unknown value falls back to the default font
function robo_watermark_font_path($font) {
    $fonts = robo_watermark_fonts();
    if (!isset($fonts[$font])) {
        $font = 'roboto';
    }
    $dir = empty($fonts[$font]['download']) ? untrailingslashit(ROBO_WATERMARK_FONTS_DIR) : robo_watermark_fonts_upload_dir();
    return $dir . '/' . $fonts[$font]['file'];
}

function robo_watermark_font_available($font) {
    return is_readable(robo_watermark_font_path($font));
}

// Fonts for the settings app. The browser loads the shipped files to show each name in its own
// font; downloadable ones have no URL (megabytes just for a name) but their download size
function robo_watermark_font_options() {
    $options = array();
    foreach (robo_watermark_fonts() as $value => $font) {
        $downloadable = !empty($font['download']);
        $options[] = array(
            'value' => $value,
            'label' => $font['label'],
            'url' => $downloadable ? null : ROBO_WATERMARK_PLUGIN_URL . 'fonts/' . $font['file'],
            'available' => robo_watermark_font_available($value),
            'bytes' => $downloadable ? $font['download']['bytes'] : null,
        );
    }
    return $options;
}

// Characters a font has, as sorted [first, last] code point ranges, read from its cmap table.
// false when the file is not a readable TrueType / OpenType font
function robo_watermark_font_ranges($path) {
    static $cache = array();
    if (!array_key_exists($path, $cache)) {
        $cache[$path] = robo_watermark_read_cmap($path);
    }
    return $cache[$path];
}

// The whole file is read (WP_Filesystem has no partial reads); a CJK font is up to 10 MB, and
// robo_watermark_font_ranges() reads each font once per request
function robo_watermark_read_cmap($path) {
    $font = is_readable($path) ? robo_watermark_filesystem()->get_contents($path) : false;
    if (!is_string($font) || strlen($font) < 12) return false;
    $num_tables = unpack('n', $font, 4)[1];
    if ($num_tables < 1 || strlen($font) < 12 + 16 * $num_tables) return false;
    for ($i = 0; $i < $num_tables; $i++) {
        $entry = 12 + 16 * $i;
        if (substr($font, $entry, 4) === 'cmap') {
            list(, $offset, $length) = unpack('N2', $font, $entry + 8);
            $cmap = (string) substr($font, $offset, $length);
            return strlen($cmap) < 4 ? false : robo_watermark_parse_cmap($cmap);
        }
    }
    return false;
}

// The best Unicode subtable: format 12 (all planes) over format 4 (Basic Multilingual Plane)
function robo_watermark_parse_cmap($cmap) {
    $count = unpack('n', $cmap, 2)[1];
    $best = null;
    $best_rank = 0;
    for ($i = 0; $i < $count && 4 + 8 * $i + 8 <= strlen($cmap); $i++) {
        $record = unpack('nplatform/nencoding/Noffset', $cmap, 4 + 8 * $i);
        if ($record['offset'] + 2 > strlen($cmap)) continue;
        $format = unpack('n', $cmap, $record['offset'])[1];
        $unicode = $record['platform'] === 0 || ($record['platform'] === 3 && in_array($record['encoding'], array(1, 10), true));
        $rank = !$unicode ? 0 : ($format === 12 ? 2 : ($format === 4 ? 1 : 0));
        if ($rank > $best_rank) {
            $best = $record['offset'];
            $best_rank = $rank;
        }
    }
    if ($best === null) return false;
    $ranges = $best_rank === 2 ? robo_watermark_parse_cmap12($cmap, $best) : robo_watermark_parse_cmap4($cmap, $best);
    return $ranges ? robo_watermark_merge_ranges($ranges) : false;
}

function robo_watermark_parse_cmap12($cmap, $offset) {
    $groups = unpack('N', $cmap, $offset + 12)[1];
    $ranges = array();
    for ($i = 0; $i < $groups; $i++) {
        $at = $offset + 16 + 12 * $i;
        if ($at + 12 > strlen($cmap)) break;
        list(, $start, $end) = unpack('N2', $cmap, $at);
        $ranges[] = array($start, $end);
    }
    return $ranges;
}

// Format 4 maps code points to glyphs segment by segment; a code point whose glyph is 0
// (.notdef) is not in the font, so segments read from the glyph array are checked one by one
function robo_watermark_parse_cmap4($cmap, $offset) {
    $seg_count = unpack('n', $cmap, $offset + 6)[1] / 2;
    $ends = $offset + 14;
    $starts = $ends + 2 * $seg_count + 2;
    $deltas = $starts + 2 * $seg_count;
    $range_offsets = $deltas + 2 * $seg_count;
    if ($range_offsets + 2 * $seg_count > strlen($cmap)) return array();
    $ranges = array();
    for ($i = 0; $i < $seg_count; $i++) {
        $end = unpack('n', $cmap, $ends + 2 * $i)[1];
        $start = unpack('n', $cmap, $starts + 2 * $i)[1];
        $delta = unpack('n', $cmap, $deltas + 2 * $i)[1];
        $range_offset = unpack('n', $cmap, $range_offsets + 2 * $i)[1];
        if ($start === 0xFFFF || $start > $end) continue;
        if ($range_offset === 0) {
            for ($code = $start; $code <= $end; $code++) {
                if ((($code + $delta) & 0xFFFF) !== 0) {
                    $ranges[] = array($code, $code);
                }
            }
            continue;
        }
        for ($code = $start; $code <= $end; $code++) {
            $at = $range_offsets + 2 * $i + $range_offset + 2 * ($code - $start);
            if ($at + 2 > strlen($cmap)) break;
            $glyph = unpack('n', $cmap, $at)[1];
            if ($glyph !== 0 && (($glyph + $delta) & 0xFFFF) !== 0) {
                $ranges[] = array($code, $code);
            }
        }
    }
    return $ranges;
}

function robo_watermark_merge_ranges(array $ranges) {
    usort($ranges, function ($a, $b) {
        return $a[0] - $b[0];
    });
    $merged = array();
    foreach ($ranges as $range) {
        $last = count($merged) - 1;
        if ($last >= 0 && $range[0] <= $merged[$last][1] + 1) {
            $merged[$last][1] = max($merged[$last][1], $range[1]);
        } else {
            $merged[] = $range;
        }
    }
    return $merged;
}

function robo_watermark_ranges_contain(array $ranges, $code) {
    // Binary search: a CJK font has thousands of ranges
    $low = 0;
    $high = count($ranges) - 1;
    while ($low <= $high) {
        $mid = ($low + $high) >> 1;
        if ($code < $ranges[$mid][0]) {
            $high = $mid - 1;
        } elseif ($code > $ranges[$mid][1]) {
            $low = $mid + 1;
        } else {
            return true;
        }
    }
    return false;
}

// Code point of one UTF-8 character (as preg_split('//u') gives them), false for anything else.
// Not mb_ord(): mbstring is an optional PHP extension, and WordPress polyfills it only since 7.1
function robo_watermark_code_point($char) {
    $bytes = array_values((array) unpack('C*', (string) $char));
    switch (count($bytes)) {
        case 1:
            return $bytes[0] < 0x80 ? $bytes[0] : false;
        case 2:
            return (($bytes[0] & 0x1F) << 6) | ($bytes[1] & 0x3F);
        case 3:
            return (($bytes[0] & 0x0F) << 12) | (($bytes[1] & 0x3F) << 6) | ($bytes[2] & 0x3F);
        case 4:
            return (($bytes[0] & 0x07) << 18) | (($bytes[1] & 0x3F) << 12) | (($bytes[2] & 0x3F) << 6) | ($bytes[3] & 0x3F);
    }
    return false;
}

// Characters of the text the font does not have (they would be drawn as empty boxes), unique,
// in text order. Spaces, control characters, joiners and variation selectors are never drawn
function robo_watermark_missing_chars($text, $font) {
    $ranges = robo_watermark_font_ranges(robo_watermark_font_path($font));
    if (!$ranges) return array();
    $missing = array();
    foreach (preg_split('//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY) ?: array() as $char) {
        $code = robo_watermark_code_point($char);
        if ($code === false || $code < 0x20 || preg_match('/^[\s\x{200B}-\x{200F}\x{FE00}-\x{FE0F}]$/u', $char)) continue;
        if (!robo_watermark_ranges_contain($ranges, $code)) {
            $missing[$char] = true;
        }
    }
    return array_keys($missing);
}

// A font with all the given characters, or null. A font that is already available wins (nothing to
// download), then one made for the script (kana: Japanese, hangul: Korean), then one for the
// language of the admin; otherwise the first in the list
function robo_watermark_suggest_font(array $chars, $current) {
    if (!$chars) return null;
    $codes = array_map(function ($char) {
        return robo_watermark_code_point($char);
    }, $chars);
    $locale = get_user_locale();
    $best = null;
    $best_score = -1;
    foreach (robo_watermark_fonts() as $value => $font) {
        if ($value === $current) continue;
        $available = robo_watermark_font_available($value);
        if ($available) {
            $ranges = robo_watermark_font_ranges(robo_watermark_font_path($value));
        } elseif (!empty($font['download'])) {
            $ranges = $font['covers'];
        } else {
            continue;
        }
        if (!$ranges) continue;
        foreach ($codes as $code) {
            if (!robo_watermark_ranges_contain($ranges, $code)) continue 2;
        }
        $score = $available ? 4 : 0;
        foreach ($codes as $code) {
            if (!empty($font['prefer']) && robo_watermark_ranges_contain($font['prefer'], $code)) {
                $score += 2;
                break;
            }
        }
        // "ja" is listed without a region; the others need it (zh_CN vs zh_TW)
        $locales = isset($font['locales']) ? $font['locales'] : array();
        if (in_array($locale, $locales, true) || in_array(substr($locale, 0, 2), $locales, true)) {
            $score += 1;
        }
        if ($score > $best_score) {
            $best = $value;
            $best_score = $score;
        }
    }
    return $best;
}

// Downloads a downloadable font into uploads. true on success (also when it is already there),
// a string describing the error otherwise
function robo_watermark_download_font($font) {
    $fonts = robo_watermark_fonts();
    if (empty($fonts[$font]['download'])) return 'This font cannot be downloaded';
    $target = robo_watermark_font_path($font);
    if (is_readable($target)) return true;
    $dir = dirname($target);
    if (!wp_mkdir_p($dir)) return 'Failed to create the fonts directory';
    if (!file_exists($dir . '/index.php')) {
        @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
    }
    return robo_watermark_fetch_font_file($fonts[$font]['download'], $target);
}

// The file is saved only if its size and SHA-256 match the release it was taken from,
// and only after it was read as a font: a changed or broken download never becomes a font
function robo_watermark_fetch_font_file(array $download, $target) {
    if (!function_exists('download_url')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    $tmp = download_url($download['url'], 300);
    if (is_wp_error($tmp)) {
        return 'Failed to download the font: ' . $tmp->get_error_message();
    }
    clearstatcache(true, $tmp);
    $valid = filesize($tmp) === $download['bytes']
        && hash_equals($download['sha256'], (string) hash_file('sha256', $tmp))
        && robo_watermark_read_cmap($tmp);
    if (!$valid) {
        wp_delete_file($tmp);
        return 'The downloaded file is not the expected font';
    }
    if (!robo_watermark_filesystem()->move($tmp, $target, true)) {
        wp_delete_file($tmp);
        return 'Failed to save the font';
    }
    return true;
}
