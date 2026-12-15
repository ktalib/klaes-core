<?php

namespace App\Services\Survey;

use App\Models\Survey\SurveyPlanSignature as Signature;
use App\Models\Survey\SurveyPlanUpload as Plan;
use App\Support\SignatureImage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Writes signatures into the surveyor's own plan (user, 2026-12-15): the SG signs on the plan itself, on its
 * SURVEYOR GENERAL line near the top, with the day and month written on the "........20.." line (the year is
 * printed already). Each signature goes where its signer placed it (SurveyPlanSignature::placement()).
 *
 * PDF plans are copied page by page with FPDI; JPG and PNG plans are drawn on with GD. Anything else (TIFF)
 * returns null: the signer then prints and uploads a signed copy. The original file is never changed.
 */
class SurveyPlanSignatureWriter
{
    /** The plan file types KLAES can write into. */
    public const WRITABLE = ['pdf', 'jpg', 'jpeg', 'png'];

    public static function canWrite(?string $name): bool
    {
        return in_array(strtolower(pathinfo((string) $name, PATHINFO_EXTENSION)), self::WRITABLE, true);
    }

    /**
     * @param  iterable<Signature>  $signatures
     * @return array{path: string, name: string, mime: string, size: int}|null the new file on Plan::DISK, or null
     */
    public function write(Plan $plan, string $basePath, string $baseName, iterable $signatures, string $dir): ?array
    {
        $disk = Storage::disk(Plan::DISK);
        $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION) ?: pathinfo($basePath, PATHINFO_EXTENSION));
        if (! in_array($ext, self::WRITABLE, true) || ! $disk->exists($basePath)) {
            return null;
        }

        $tmp = [];
        try {
            $stamps = [];
            foreach ($signatures as $sig) {
                $img = $this->imageFile($sig->signature_path, $tmp);
                if ($img) {
                    $stamps[] = ['img' => $img, 'place' => $sig->placement(), 'date' => $sig->slot === Signature::SLOT_SG ? $sig->day_month : ''];
                }
            }
            if (! $stamps) {
                return null;
            }
            $src = $disk->path($basePath);
            $bytes = $ext === 'pdf' ? $this->pdf($src, $stamps) : $this->image($src, $ext, $stamps);
            if ($bytes === null) {
                return null;
            }
            $outExt = $ext === 'jpeg' ? 'jpg' : $ext;
            $path = trim($dir, '/') . '/' . Str::uuid() . '.' . $outExt;
            $disk->put($path, $bytes);

            return [
                'path' => $path,
                'name' => mb_substr(pathinfo($baseName, PATHINFO_FILENAME), 0, 200) . '-signed.' . $outExt,
                'mime' => ['pdf' => 'application/pdf', 'png' => 'image/png'][$outExt] ?? 'image/jpeg',
                'size' => strlen($bytes),
            ];
        } catch (\Throwable $e) {
            Log::warning('Survey plan: could not write the signatures into the plan', ['ref' => $plan->upload_ref, 'error' => $e->getMessage()]);

            return null;
        } finally {
            foreach ($tmp as $t) @unlink($t);
        }
    }

    /** The signature as a temporary PNG/JPG file (FPDF and GD read files), or null. */
    private function imageFile(?string $path, array &$tmp): ?array
    {
        $uri = SignatureImage::dataUri($path);
        if (! $uri || ! preg_match('#^data:image/(png|jpe?g);base64,(.+)$#s', $uri, $m)) {
            return null;
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || ! @getimagesizefromstring($bytes)) {
            return null;
        }
        $type = $m[1] === 'png' ? 'png' : 'jpg';
        $file = tempnam(sys_get_temp_dir(), 'spsig') . '.' . $type;
        file_put_contents($file, $bytes);
        $tmp[] = $file;
        [$w, $h] = getimagesizefromstring($bytes);

        return ['file' => $file, 'type' => $type, 'w' => $w, 'h' => $h];
    }

    private function pdf(string $src, array $stamps): string
    {
        $pdf = new \setasign\Fpdi\Fpdi();
        $pdf->SetAutoPageBreak(false);
        $pages = $pdf->setSourceFile($src);
        for ($n = 1; $n <= $pages; $n++) {
            $tpl = $pdf->importPage($n);
            $size = $pdf->getTemplateSize($tpl);
            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($tpl, 0, 0, $size['width'], $size['height']);
            $W = $size['width'];
            $H = $size['height'];
            foreach ($stamps as $s) {
                $p = $s['place'];
                if ((int) $p['page'] !== $n && ! ($n === $pages && $p['page'] > $pages)) continue;
                $pdf->Image($s['img']['file'], $p['x'] * $W, $p['y'] * $H, $p['w'] * $W, 0, $s['img']['type']);
                if ($s['date'] !== '' && $p['date_x'] !== null) {
                    $pdf->SetFont('Times', 'I', 10);
                    $pt = max(5, min(40, 10 * ($p['date_w'] * $W) / max(1, $pdf->GetStringWidth($s['date']))));
                    $pdf->SetFont('Times', 'I', $pt);
                    $pdf->SetTextColor(20, 30, 110);
                    // Text() puts the baseline at y; the placed box's top is date_y.
                    $pdf->Text($p['date_x'] * $W, $p['date_y'] * $H + $pt * 0.3528 * 0.8, $s['date']);
                }
            }
        }

        return $pdf->Output('S');
    }

    private function image(string $src, string $ext, array $stamps): ?string
    {
        $im = $ext === 'png' ? @imagecreatefrompng($src) : @imagecreatefromjpeg($src);
        if (! $im) {
            return null;
        }
        imagealphablending($im, true);
        $W = imagesx($im);
        $H = imagesy($im);
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSerif-Italic.ttf');
        if (! is_file($font)) $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Oblique.ttf');
        foreach ($stamps as $s) {
            $p = $s['place'];
            if ((int) $p['page'] !== 1) continue; // an image has one page
            $sig = $s['img']['type'] === 'png' ? @imagecreatefrompng($s['img']['file']) : @imagecreatefromjpeg($s['img']['file']);
            if ($sig) {
                $dw = max(1, (int) round($p['w'] * $W));
                $dh = max(1, (int) round($dw * $s['img']['h'] / max(1, $s['img']['w'])));
                imagecopyresampled($im, $sig, (int) round($p['x'] * $W), (int) round($p['y'] * $H), 0, 0, $dw, $dh, $s['img']['w'], $s['img']['h']);
                imagedestroy($sig);
            }
            if ($s['date'] !== '' && $p['date_x'] !== null) {
                $ink = imagecolorallocate($im, 20, 30, 110);
                $target = $p['date_w'] * $W;
                if (is_file($font) && function_exists('imagettfbbox')) {
                    $bb = imagettfbbox(100, 0, $font, $s['date']);
                    $pt = max(6, 100 * $target / max(1, $bb[2] - $bb[0]));
                    imagettftext($im, $pt, 0, (int) round($p['date_x'] * $W), (int) round($p['date_y'] * $H + $pt * 1.13), $ink, $font, $s['date']);
                } else {
                    imagestring($im, 5, (int) round($p['date_x'] * $W), (int) round($p['date_y'] * $H), $s['date'], $ink);
                }
            }
        }
        ob_start();
        $ext === 'png' ? imagepng($im) : imagejpeg($im, null, 92);
        imagedestroy($im);

        return ob_get_clean();
    }
}
