<?php
// Drawing the watermark on an image file with GD
if (!defined('WPINC')) {
    exit;
}

// Grid steps for tiling a $box_w x $box_h box over a $width x $height image. Small, short text on
// a huge image would need hundreds of thousands of copies (each one a FreeType call), so past
// ROBO_WATERMARK_MAX_TILES both steps grow evenly: the image is still covered, the copies sparser
function robo_watermark_tile_steps($width, $height, $box_w, $box_h, $spacing) {
    $step_x = max(1, $box_w + $spacing);
    $step_y = max(1, $box_h + $spacing);
    $count = function () use ($width, $height, &$step_x, &$step_y) {
        return ceil($width / $step_x) * ceil($height / $step_y);
    };
    if ($count() > ROBO_WATERMARK_MAX_TILES) {
        $scale = sqrt($count() / ROBO_WATERMARK_MAX_TILES);
        $step_x = (int) ceil($step_x * $scale);
        $step_y = (int) ceil($step_y * $scale);
        // Rounding up the number of rows and columns can still leave a few too many
        while ($count() > ROBO_WATERMARK_MAX_TILES) {
            $step_x = (int) ceil($step_x * 1.02);
            $step_y = (int) ceil($step_y * 1.02);
        }
    }
    return array($step_x, $step_y);
}

// Top-left coordinates of a $box_w x $box_h box
function robo_watermark_position_xy($position, $width, $height, $box_w, $box_h, $margin = 10) {
    switch ($position) {
        case 'top-left': $x = $margin; $y = $margin; break;
        case 'top-right': $x = $width - $box_w - $margin; $y = $margin; break;
        case 'bottom-left': $x = $margin; $y = $height - $box_h - $margin; break;
        case 'center': $x = ($width - $box_w) / 2; $y = ($height - $box_h) / 2; break;
        case 'bottom-right':
        default: $x = $width - $box_w - $margin; $y = $height - $box_h - $margin; break;
    }
    return array((int) round($x), (int) round($y));
}

function robo_watermark_hex_to_rgb($hex) {
    $hex = ltrim((string) $hex, '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
        $hex = 'FFFFFF';
    }
    return array_map('hexdec', str_split($hex, 2));
}

// Multiplies the alpha channel of every pixel by the opacity, keeping the original PNG transparency
function robo_watermark_apply_opacity($image, $opacity) {
    if ($opacity >= 100) return;
    $w = imagesx($image);
    $h = imagesy($image);
    imagealphablending($image, false);
    for ($x = 0; $x < $w; $x++) {
        for ($y = 0; $y < $h; $y++) {
            $rgba = imagecolorat($image, $x, $y);
            $alpha = ($rgba >> 24) & 0x7F;
            $new_alpha = 127 - (int) round((127 - $alpha) * $opacity / 100);
            $color = imagecolorallocatealpha($image, ($rgba >> 16) & 0xFF, ($rgba >> 8) & 0xFF, $rgba & 0xFF, $new_alpha);
            imagesetpixel($image, $x, $y, $color);
        }
    }
    imagesavealpha($image, true);
}

// Loads the image watermark once per request (with opacity and rotation applied)
function robo_watermark_get_image_watermark(array $settings) {
    static $cache = [];
    $url = $settings['image'];
    if ($url === '') return null;
    $opacity = $settings['opacity'];
    $rotation = $settings['rotation'];
    $key = md5($url . '|' . $opacity . '|' . $rotation);
    if (isset($cache[$key])) return $cache[$key];

    // Media Library images are read from disk, external ones are downloaded
    $attachment_id = attachment_url_to_postid($url);
    $local_path = $attachment_id ? get_attached_file($attachment_id) : '';
    if ($local_path && file_exists($local_path)) {
        $data = file_get_contents($local_path);
    } else {
        if (!function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $tmp_path = download_url($url, 15);
        if (is_wp_error($tmp_path)) {
            return $cache[$key] = 'Failed to download watermark image: ' . $tmp_path->get_error_message();
        }
        $data = filesize($tmp_path) <= ROBO_WATERMARK_MAX_WATERMARK_BYTES ? file_get_contents($tmp_path) : null;
        wp_delete_file($tmp_path);
        if ($data === null) {
            return $cache[$key] = 'Watermark image is too large';
        }
    }
    // Dimensions are checked before decoding: per-pixel opacity on a huge image would hang
    $size = $data ? @getimagesizefromstring($data) : false;
    if (!$size) {
        return $cache[$key] = 'Invalid watermark image';
    }
    if ($size[0] * $size[1] > ROBO_WATERMARK_MAX_WATERMARK_PIXELS) {
        return $cache[$key] = 'Watermark image is too large';
    }
    $watermark = @imagecreatefromstring($data);
    if (!$watermark) {
        return $cache[$key] = 'Invalid watermark image';
    }
    if (!imageistruecolor($watermark)) {
        imagepalettetotruecolor($watermark);
    }
    imagealphablending($watermark, false);
    imagesavealpha($watermark, true);
    if ($rotation % 360 !== 0) {
        // Counter-clockwise rotation, the same as text (imagettftext)
        $rotated = imagerotate($watermark, $rotation, imagecolorallocatealpha($watermark, 0, 0, 0, 127));
        if ($rotated) {
            $watermark = $rotated;
            imagealphablending($watermark, false);
            imagesavealpha($watermark, true);
        }
    }
    robo_watermark_apply_opacity($watermark, $opacity);
    return $cache[$key] = $watermark;
}

function robo_watermark_draw_text($image, array $settings) {
    $font_path = robo_watermark_font_path($settings['font']);
    if (!file_exists($font_path)) return 'Font file not found';
    if (!function_exists('imagettftext')) return 'GD FreeType support is not available';

    $text = $settings['text'];
    $font_size = $settings['font_size'];
    $opacity = $settings['text_opacity'];
    $rotation = $settings['rotation'];
    $spacing = $settings['spacing'];
    $width = imagesx($image);
    $height = imagesy($image);

    list($r, $g, $b) = robo_watermark_hex_to_rgb($settings['text_color']);
    // GD alpha channel: 0 is opaque, 127 is fully transparent
    $alpha = (int) round(127 - 127 * $opacity / 100);
    $color = imagecolorallocatealpha($image, $r, $g, $b, $alpha);

    // Without a background the text box itself is positioned and tiled
    if (!empty($settings['text_background'])) {
        return robo_watermark_draw_text_with_background($image, $settings, $font_path, $color);
    }

    // Bounding box of the rotated text relative to the baseline origin
    $bbox = imagettfbbox($font_size, $rotation, $font_path, $text);
    if (!$bbox) return 'Failed to measure text';
    $xs = array($bbox[0], $bbox[2], $bbox[4], $bbox[6]);
    $ys = array($bbox[1], $bbox[3], $bbox[5], $bbox[7]);
    $min_x = min($xs);
    $min_y = min($ys);
    $box_w = max($xs) - $min_x;
    $box_h = max($ys) - $min_y;

    if ($settings['tiled']) {
        list($step_x, $step_y) = robo_watermark_tile_steps($width, $height, $box_w, $box_h, $spacing);
        for ($y = 0; $y < $height; $y += $step_y) {
            for ($x = 0; $x < $width; $x += $step_x) {
                imagettftext($image, $font_size, $rotation, $x - $min_x, $y - $min_y, $color, $font_path, $text);
            }
        }
    } else {
        list($x, $y) = robo_watermark_position_xy($settings['text_position'], $width, $height, $box_w, $box_h);
        imagettftext($image, $font_size, $rotation, $x - $min_x, $y - $min_y, $color, $font_path, $text);
    }
    return true;
}

// How far the background reaches past the text, in pixels: a brush stroke runs further out
// than a highlight box. GD draws font sizes in points at 96 dpi
function robo_watermark_background_padding($style, $font_size) {
    $px = $font_size * 96 / 72;
    return $style === 'brush'
        ? array(max(5, (int) round($px * 0.6)), max(4, (int) round($px * 0.35)))
        : array(max(3, (int) round($px * 0.3)), max(2, (int) round($px * 0.2)));
}

// Text on a background: the background is drawn unrotated on its own layer around the text,
// rotated with it, and placed under each copy of the text. Its outline, not the text's, is what
// is positioned and tiled, so it keeps the same margin from the image edge as the text does
function robo_watermark_draw_text_with_background($image, array $settings, $font_path, $color) {
    $text = $settings['text'];
    $font_size = $settings['font_size'];
    $rotation = $settings['rotation'];
    $width = imagesx($image);
    $height = imagesy($image);

    // The unrotated text, relative to its baseline origin, and a pixel more: antialiasing can
    // reach past the measured box. The height covers ascenders and descenders whatever the text
    // is, so "ooo" gets the same band as "Hgy"
    $plain = imagettfbbox($font_size, 0, $font_path, $text);
    $line = imagettfbbox($font_size, 0, $font_path, 'Hgjy');
    if (!$plain || !$line) return 'Failed to measure text';
    list($pad_x, $pad_y) = robo_watermark_background_padding($settings['text_background_style'], $font_size);
    $u0 = min($plain[0], $plain[6]) - 1 - $pad_x;
    $u1 = max($plain[2], $plain[4]) + 1 + $pad_x;
    $v0 = min($plain[5], $plain[7], $line[5], $line[7]) - 1 - $pad_y;
    $v1 = max($plain[1], $plain[3], $line[1], $line[3]) + 1 + $pad_y;

    // A point of the unrotated text as an offset from the origin after the counter-clockwise
    // rotation imagettftext() makes (y grows downwards)
    $angle = deg2rad($rotation);
    $cos = cos($angle);
    $sin = sin($angle);
    $turn = function ($u, $v) use ($cos, $sin) {
        return array($u * $cos + $v * $sin, -$u * $sin + $v * $cos);
    };
    $xs = array();
    $ys = array();
    foreach (array(array($u0, $v0), array($u1, $v0), array($u1, $v1), array($u0, $v1)) as $corner) {
        list($xs[], $ys[]) = $turn($corner[0], $corner[1]);
    }
    $min_x = (int) floor(min($xs));
    $min_y = (int) floor(min($ys));
    $box_w = (int) ceil(max($xs)) - $min_x;
    $box_h = (int) ceil(max($ys)) - $min_y;

    $layer = robo_watermark_text_background_layer($settings, $u1 - $u0, $v1 - $v0, $pad_x);
    $layer_w = imagesx($layer);
    $layer_h = imagesy($layer);
    // imagerotate() turns the layer around its centre: that centre stays where it was in the text
    list($center_x, $center_y) = $turn(($u0 + $u1) / 2, ($v0 + $v1) / 2);
    $draw = function ($x, $y) use ($image, $layer, $layer_w, $layer_h, $center_x, $center_y, $min_x, $min_y, $font_size, $rotation, $color, $font_path, $text) {
        $origin_x = $x - $min_x;
        $origin_y = $y - $min_y;
        imagecopy($image, $layer, (int) round($origin_x + $center_x - $layer_w / 2), (int) round($origin_y + $center_y - $layer_h / 2), 0, 0, $layer_w, $layer_h);
        imagettftext($image, $font_size, $rotation, $origin_x, $origin_y, $color, $font_path, $text);
    };

    if ($settings['tiled']) {
        list($step_x, $step_y) = robo_watermark_tile_steps($width, $height, $box_w, $box_h, $settings['spacing']);
        for ($y = 0; $y < $height; $y += $step_y) {
            for ($x = 0; $x < $width; $x += $step_x) {
                $draw($x, $y);
            }
        }
    } else {
        list($x, $y) = robo_watermark_position_xy($settings['text_position'], $width, $height, $box_w, $box_h);
        $draw($x, $y);
    }
    return true;
}

// The background of one copy of the text: $w x $h around it, in its color and opacity, rotated
function robo_watermark_text_background_layer(array $settings, $w, $h, $pad_x) {
    $layer = imagecreatetruecolor(max(1, $w), max(1, $h));
    // Shapes write their color as it is, so overlapping parts never get darker
    imagealphablending($layer, false);
    imagesavealpha($layer, true);
    $transparent = imagecolorallocatealpha($layer, 0, 0, 0, 127);
    imagefill($layer, 0, 0, $transparent);

    list($r, $g, $b) = robo_watermark_hex_to_rgb($settings['text_background_color']);
    $alpha = (int) round(127 - 127 * $settings['text_background_opacity'] / 100);
    $solid = imagecolorallocatealpha($layer, $r, $g, $b, $alpha);
    if ($settings['text_background_style'] === 'brush') {
        // Bristle streaks: a little lighter than the stroke
        $faint = imagecolorallocatealpha($layer, $r, $g, $b, 127 - (int) round((127 - $alpha) * 0.7));
        robo_watermark_draw_brush($layer, $solid, $faint, $transparent, $pad_x, crc32($settings['text'] . '|' . $settings['font_size']));
    } else {
        robo_watermark_draw_highlight($layer, $solid, (int) round(min($h, $w) * 0.15));
    }

    if ($settings['rotation'] % 360 !== 0) {
        $rotated = imagerotate($layer, $settings['rotation'], $transparent);
        if ($rotated) {
            $layer = $rotated;
            imagealphablending($layer, false);
            imagesavealpha($layer, true);
        }
    }
    return $layer;
}

// A box with slightly rounded corners
function robo_watermark_draw_highlight($layer, $color, $radius) {
    $w = imagesx($layer);
    $h = imagesy($layer);
    $radius = max(0, min($radius, (int) floor(($h - 1) / 2), (int) floor(($w - 1) / 2)));
    if ($radius === 0) {
        imagefilledrectangle($layer, 0, 0, $w - 1, $h - 1, $color);
        return;
    }
    imagefilledrectangle($layer, $radius, 0, $w - 1 - $radius, $h - 1, $color);
    imagefilledrectangle($layer, 0, $radius, $w - 1, $h - 1 - $radius, $color);
    foreach (array(array($radius, $radius), array($w - 1 - $radius, $radius), array($radius, $h - 1 - $radius), array($w - 1 - $radius, $h - 1 - $radius)) as $center) {
        imagefilledellipse($layer, $center[0], $center[1], 2 * $radius, 2 * $radius, $color);
    }
}

// Smooth noise in -1..1, one value per pixel: random values every $step pixels, eased in between
function robo_watermark_noise(callable $rand, $length, $step) {
    $points = array();
    for ($i = 0; $i <= (int) ceil($length / $step) + 1; $i++) {
        $points[] = 2 * $rand() - 1;
    }
    $values = array();
    for ($x = 0; $x < $length; $x++) {
        $i = (int) floor($x / $step);
        $t = ($x - $i * $step) / $step;
        $t = (1 - cos($t * M_PI)) / 2;
        $values[] = $points[$i] * (1 - $t) + $points[$i + 1] * $t;
    }
    return $values;
}

// A brush stroke: a band that bends a little, with uneven top and bottom edges, a rounded start
// and a dry, ragged end where the brush runs out of paint, and faint bristle streaks along it.
// Drawn with lines (one per column, a few per row), so a long text costs little.
// The text itself - all but $pad_x at each end and the outer rows - is always covered.
// $seed: the same text gives the same stroke on every image and thumbnail
function robo_watermark_draw_brush($layer, $solid, $faint, $gap, $pad_x, $seed) {
    $w = imagesx($layer);
    $h = imagesy($layer);
    $state = ($seed & 0x7FFFFFFF) ?: 1;
    $rand = function () use (&$state) {
        $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;
        return $state / 0x7FFFFFFF;
    };
    $pad_x = max(1, $pad_x);
    $mid = ($h - 1) / 2;
    $half = $h * 0.46;
    // The middle line of the stroke and its edges, as offsets in pixels
    $bend = robo_watermark_noise($rand, $w, max(8, (int) round($w / 2.5)));
    $top = robo_watermark_noise($rand, $w, max(4, (int) round($h * 0.35)));
    $bottom = robo_watermark_noise($rand, $w, max(4, (int) round($h * 0.35)));
    $center = function ($x) use ($bend, $h, $mid) {
        return $mid + $bend[$x] * $h * 0.04;
    };

    // The body, column by column; thinner towards both ends (more at the dry one)
    for ($x = 0; $x < $w; $x++) {
        $start = min(1, $x / ($pad_x * 1.1));
        $end = min(1, ($w - 1 - $x) / $pad_x);
        $taper = min(0.6 + 0.4 * sin($start * M_PI / 2), 0.45 + 0.55 * sin($end * M_PI / 2));
        $c = $center($x);
        $y0 = (int) round($c - $half * $taper + abs($top[$x]) * $h * 0.06);
        $y1 = (int) round($c + $half * $taper - abs($bottom[$x]) * $h * 0.06);
        imageline($layer, $x, max(0, $y0), $x, min($h - 1, $y1), $solid);
    }

    // The ends, row by row: bristles of neighbouring rows end close to each other; at the dry end
    // some run far, some stop short, with gaps between them
    $left = robo_watermark_noise($rand, $h, 3);
    $right = robo_watermark_noise($rand, $h, 2);
    for ($y = 0; $y < $h; $y++) {
        $x0 = (int) round($pad_x * (0.2 + 0.25 * $left[$y]));
        $x1 = (int) round($w - 1 - $pad_x * (0.5 + 0.45 * $right[$y]));
        if ($x0 > 0) {
            imageline($layer, 0, $y, $x0, $y, $gap);
        }
        if ($x1 < $w - 1) {
            imageline($layer, $x1, $y, $w - 1, $y, $gap);
        }
        if ($rand() < 0.35) {
            $from = (int) round($w - 1 - $pad_x * (0.3 + 0.65 * $rand()));
            imageline($layer, $from, $y, min($w - 1, $from + 1 + (int) round($pad_x * 0.5 * $rand())), $y, $gap);
        }
    }

    // Faint streaks, following the bend
    for ($i = 0, $count = 3 + (int) round($rand() * 3); $i < $count; $i++) {
        $offset = (2 * $rand() - 1) * $half * 0.8;
        $from = (int) round($w * 0.6 * $rand());
        $to = min($w - 1, $from + (int) round($w * (0.25 + 0.5 * $rand())));
        $thick = 1 + (int) round($rand() * $h * 0.02);
        for ($x = $from; $x < $to; $x += 6) {
            $next = min($to, $x + 6);
            for ($t = 0; $t < $thick; $t++) {
                imageline($layer, $x, (int) round($center($x) + $offset) + $t, $next, (int) round($center($next) + $offset) + $t, $faint);
            }
        }
    }
}

function robo_watermark_draw_image($image, $watermark, array $settings) {
    $width = imagesx($image);
    $height = imagesy($image);
    $wm_w = imagesx($watermark);
    $wm_h = imagesy($watermark);

    if ($settings['tiled']) {
        list($step_x, $step_y) = robo_watermark_tile_steps($width, $height, $wm_w, $wm_h, $settings['spacing']);
        for ($y = 0; $y < $height; $y += $step_y) {
            for ($x = 0; $x < $width; $x += $step_x) {
                imagecopy($image, $watermark, $x, $y, 0, 0, $wm_w, $wm_h);
            }
        }
    } else {
        list($x, $y) = robo_watermark_position_xy($settings['position'], $width, $height, $wm_w, $wm_h);
        imagecopy($image, $watermark, $x, $y, 0, 0, $wm_w, $wm_h);
    }
}

// Whether decoding an image of this size fits into the memory limit. A truecolor image in GD takes
// about 5 bytes per pixel, plus headroom for the watermark image and the text rendering.
// An out-of-memory fatal error cannot be caught, and in the upload hook it would break the upload itself
function robo_watermark_has_memory_for($width, $height) {
    $limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
    if ($limit <= 0) {
        return true;
    }
    return memory_get_usage(true) + $width * $height * 5 + 32 * 1024 * 1024 <= $limit;
}

// Main watermarking function. true on success, a string describing the error otherwise.
// $settings: from robo_watermark_get_settings(), the saved settings when omitted.
// On PHP 8 GD throws ValueError/Error; it is turned into an error so the batch does not fail
function robo_apply_watermark($source_image_path, ?array $settings = null) {
    try {
        return robo_watermark_apply_to_file($source_image_path, $settings ?? robo_watermark_get_settings());
    } catch (\Throwable $e) {
        return 'Image processing error: ' . $e->getMessage();
    }
}

function robo_watermark_apply_to_file($source_image_path, array $settings) {
    if (!function_exists('imagecreatetruecolor')) return 'GD extension is not available';

    $text = $settings['text'];
    $image_url = $settings['image'];
    if ($text === '' && $image_url === '') return 'No watermark text or image configured';

    $image_info = @getimagesize($source_image_path);
    if (!$image_info) return 'Invalid image';
    if ($image_info[0] * $image_info[1] > ROBO_WATERMARK_MAX_PIXELS) return 'Image is too large';
    if (!wp_is_writable($source_image_path)) return 'File is not writable';
    $mime = $image_info['mime'];
    if ($mime === 'image/webp' && !function_exists('imagecreatefromwebp')) return 'WebP is not supported by GD';

    wp_raise_memory_limit('image');
    if (!robo_watermark_has_memory_for($image_info[0], $image_info[1])) return 'Not enough memory to process this image';
    switch ($mime) {
        case 'image/jpeg':
            $source_gd_image = @imagecreatefromjpeg($source_image_path);
            break;
        case 'image/png':
            $source_gd_image = @imagecreatefrompng($source_image_path);
            break;
        case 'image/gif':
            $source_gd_image = @imagecreatefromgif($source_image_path);
            break;
        case 'image/webp':
            $source_gd_image = @imagecreatefromwebp($source_image_path);
            break;
        default:
            return 'Unsupported MIME type';
    }
    if (!$source_gd_image) return 'Failed to create GD image';

    // Palette images (GIF, PNG-8) are converted to truecolor, otherwise alpha does not work
    if (!imageistruecolor($source_gd_image)) {
        imagepalettetotruecolor($source_gd_image);
    }
    imagealphablending($source_gd_image, true);

    // Image watermark
    if ($image_url !== '') {
        $watermark = robo_watermark_get_image_watermark($settings);
        if (is_string($watermark)) return $watermark;
        if ($watermark) {
            robo_watermark_draw_image($source_gd_image, $watermark, $settings);
        }
    }

    // Text watermark
    if ($text !== '') {
        $result = robo_watermark_draw_text($source_gd_image, $settings);
        if ($result !== true) return $result;
    }

    // Save the result
    switch ($mime) {
        case 'image/jpeg':
            $saved = imagejpeg($source_gd_image, $source_image_path, 90);
            break;
        case 'image/png':
            imagesavealpha($source_gd_image, true);
            $saved = imagepng($source_gd_image, $source_image_path);
            break;
        case 'image/gif':
            $saved = imagegif($source_gd_image, $source_image_path);
            break;
        case 'image/webp':
            imagesavealpha($source_gd_image, true);
            $saved = imagewebp($source_gd_image, $source_image_path, 80);
            break;
        default:
            $saved = false;
    }
    unset($source_gd_image);
    return $saved ? true : 'Failed to save image';
}
