<?php

declare(strict_types=1);

namespace Loja\Core;

use GdImage;

/**
 * Processa imagens enviadas: valida, corrige orientação, redimensiona e
 * regrava em WebP (descarta qualquer conteúdo embutido no arquivo original).
 */
final class Image
{
    public const SIZES = [400, 800, 1600];
    private const MAX_BYTES = 12 * 1024 * 1024;
    private const MAX_PIXELS = 40_000_000;

    /**
     * @param array{tmp_name?:string,error?:int,size?:int,name?:string} $upload
     * @return array{file:string,width:int,height:int}
     */
    public static function storeUpload(array $upload, string $folder): array
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($upload['tmp_name'])) {
            throw ValidationException::one('image', 'Falha no envio da imagem.');
        }
        if (($upload['size'] ?? 0) > self::MAX_BYTES) {
            throw ValidationException::one('image', 'Imagem muito grande (máximo 12 MB).');
        }
        $path = (string) $upload['tmp_name'];
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($path)) {
            throw ValidationException::one('image', 'Envio inválido.');
        }
        return self::storeFile($path, $folder);
    }

    /** @return array{file:string,width:int,height:int} */
    public static function storeFile(string $path, string $folder): array
    {
        $info = @getimagesize($path);
        if ($info === false) {
            throw ValidationException::one('image', 'Arquivo não é uma imagem válida.');
        }
        [$w, $h] = $info;
        if ($w < 1 || $h < 1 || $w * $h > self::MAX_PIXELS) {
            throw ValidationException::one('image', 'Dimensões de imagem não suportadas.');
        }
        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            IMAGETYPE_GIF => @imagecreatefromgif($path),
            default => false,
        };
        if (!$src instanceof GdImage) {
            throw ValidationException::one('image', 'Formato não suportado. Use JPG, PNG, WebP ou GIF.');
        }
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);
            $src = self::orient($src, (int) ($exif['Orientation'] ?? 1));
        }
        return self::saveVariants($src, $folder);
    }

    /** @return array{file:string,width:int,height:int} */
    public static function saveVariants(GdImage $src, string $folder): array
    {
        $folder = trim($folder, '/') . '/' . date('Y/m');
        $dir = App::publicPath('uploads/' . $folder);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Não foi possível criar a pasta de uploads.');
        }
        $name = Str::token(8);
        $w = imagesx($src);
        $h = imagesy($src);
        foreach (self::SIZES as $size) {
            $scale = min(1, $size / max($w, $h));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
            imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagewebp($dst, $dir . '/' . $name . '-' . $size . '.webp', 82);
            imagedestroy($dst);
        }
        $scale = min(1, 1600 / max($w, $h));
        imagedestroy($src);
        return [
            'file' => $folder . '/' . $name,
            'width' => (int) round($w * $scale),
            'height' => (int) round($h * $scale),
        ];
    }

    public static function delete(string $file): void
    {
        if (!preg_match('#^[a-z0-9_/-]+$#i', $file) || str_contains($file, '..')) {
            return;
        }
        foreach (self::SIZES as $size) {
            $p = App::publicPath('uploads/' . $file . '-' . $size . '.webp');
            if (is_file($p)) {
                @unlink($p);
            }
        }
    }

    private static function orient(GdImage $img, int $orientation): GdImage
    {
        $rotated = match ($orientation) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => $img,
        };
        return $rotated instanceof GdImage ? $rotated : $img;
    }

    /**
     * Gera uma ilustração simples (para produtos de demonstração), sem fotos de terceiros.
     * @return array{file:string,width:int,height:int}
     */
    public static function placeholder(string $title, string $hexFrom, string $hexTo, string $emojiLike = ''): array
    {
        $w = 1200;
        $h = 1200;
        $img = imagecreatetruecolor($w, $h);
        [$r1, $g1, $b1] = sscanf(ltrim($hexFrom, '#'), '%02x%02x%02x');
        [$r2, $g2, $b2] = sscanf(ltrim($hexTo, '#'), '%02x%02x%02x');
        for ($y = 0; $y < $h; $y++) {
            $t = $y / $h;
            $c = imagecolorallocate($img, (int) ($r1 + ($r2 - $r1) * $t), (int) ($g1 + ($g2 - $g1) * $t), (int) ($b1 + ($b2 - $b1) * $t));
            imageline($img, 0, $y, $w, $y, $c);
        }
        $white = imagecolorallocatealpha($img, 255, 255, 255, 0);
        $soft = imagecolorallocatealpha($img, 255, 255, 255, 100);
        imagefilledellipse($img, 980, 220, 520, 520, $soft);
        imagefilledellipse($img, 180, 1050, 420, 420, $soft);
        imagefilledrectangle($img, 140, 420, 1060, 780, imagecolorallocatealpha($img, 255, 255, 255, 90));
        $font = self::font();
        $lines = self::wrap($title, 18);
        $y = 560 - (count($lines) - 1) * 40;
        foreach ($lines as $line) {
            if ($font) {
                $box = imagettfbbox(54, 0, $font, $line);
                $tw = $box[2] - $box[0];
                imagettftext($img, 54, 0, (int) (($w - $tw) / 2), $y + 20, $white, $font, $line);
            } else {
                $tw = imagefontwidth(5) * strlen($line);
                imagestring($img, 5, (int) (($w - $tw) / 2), $y, $line, $white);
            }
            $y += 80;
        }
        if ($emojiLike !== '' && $font) {
            $box = imagettfbbox(30, 0, $font, $emojiLike);
            imagettftext($img, 30, 0, (int) (($w - ($box[2] - $box[0])) / 2), 900, $white, $font, $emojiLike);
        }
        return self::saveVariants($img, 'products');
    }

    private static function font(): ?string
    {
        foreach ([
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        ] as $f) {
            if (is_file($f) && function_exists('imagettftext')) {
                return $f;
            }
        }
        return null;
    }

    /** @return list<string> */
    private static function wrap(string $text, int $width): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            if ($line !== '' && mb_strlen($line . ' ' . $word) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $line === '' ? $word : $line . ' ' . $word;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        return array_slice($lines, 0, 4);
    }
}
