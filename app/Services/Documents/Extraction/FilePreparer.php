<?php

namespace App\Services\Documents\Extraction;

use Illuminate\Support\Facades\Process;

/** Turns a stored file into something the API accepts: HEIC to JPEG, upright, and no larger than useful. */
class FilePreparer
{
    public const MAX_PDF_PAGES = 20;

    /** Claude scales larger images down to this anyway. */
    private const MAX_EDGE = 2576;

    private const MAX_PIXELS = 50_000_000;

    /** The API's limit is 10 MB once base64-encoded, which adds a third. */
    private const MAX_IMAGE_BYTES = 7_000_000;

    public function prepare(string $contents, string $mime): PreparedFile
    {
        if ($mime === 'application/pdf') {
            // Best effort: pages inside compressed object streams cannot be counted this way.
            if (preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $contents) > self::MAX_PDF_PAGES) {
                throw new ExtractionException(__('PDFs longer than :pages pages are not read.', ['pages' => self::MAX_PDF_PAGES]));
            }

            return new PreparedFile($contents, $mime);
        }

        $converted = false;

        if (in_array($mime, ['image/heic', 'image/heif'], true)) {
            $contents = $this->heicToJpeg($contents);
            $mime = 'image/jpeg';
            $converted = true;
        }

        $size = getimagesizefromstring($contents);

        if ($size === false) {
            throw new ExtractionException(__('The image could not be opened. It may be damaged.'));
        }

        [$width, $height] = $size;

        if ($width * $height > self::MAX_PIXELS) {
            throw new ExtractionException(__('The image is too large to read. Save a smaller copy and upload that.'));
        }

        $orientation = $mime === 'image/jpeg' ? $this->orientation($contents) : 1;

        if (max($width, $height) <= self::MAX_EDGE && strlen($contents) <= self::MAX_IMAGE_BYTES && $orientation === 1) {
            return new PreparedFile($contents, $mime, $converted);
        }

        return new PreparedFile($this->resize($contents, $width, $height, $orientation), 'image/jpeg', $converted);
    }

    private function orientation(string $jpeg): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($jpeg));

        return (int) ($exif['Orientation'] ?? 1);
    }

    private function resize(string $contents, int $width, int $height, int $orientation): string
    {
        // Decoding needs about 5 bytes a pixel for the source, plus the copy.
        if (ini_get('memory_limit') !== '-1' && ini_parse_quantity((string) ini_get('memory_limit')) < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }

        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            throw new ExtractionException(__('The image could not be opened. It may be damaged.'));
        }

        $scale = min(1, self::MAX_EDGE / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        // Phones record rotation in EXIF, which re-encoding drops.
        $angle = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($angle !== 0) {
            $target = imagerotate($target, $angle, 0);
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($target, IMG_FLIP_HORIZONTAL);
        }

        ob_start();
        imagejpeg($target, null, 85);

        return (string) ob_get_clean();
    }

    private function heicToJpeg(string $contents): string
    {
        $directory = sys_get_temp_dir().'/heic-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);

        try {
            file_put_contents($directory.'/in.heic', $contents);

            $result = Process::timeout(60)->run([
                (string) config('services.anthropic.heif_convert'), '-q', '90', $directory.'/in.heic', $directory.'/out.jpg',
            ]);

            // A file holding several images is written as out-1.jpg, out-2.jpg; the first is the photo.
            $output = is_file($directory.'/out.jpg') ? $directory.'/out.jpg' : $directory.'/out-1.jpg';

            if ($result->failed() || ! is_file($output)) {
                throw new ExtractionException(__('This HEIC photo could not be converted. Check that heif-convert is installed, or upload a JPEG.'));
            }

            return (string) file_get_contents($output);
        } finally {
            array_map('unlink', glob($directory.'/*') ?: []);
            rmdir($directory);
        }
    }
}
