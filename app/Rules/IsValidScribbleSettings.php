<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

/**
 * A Scribble question: students draw their answer either on a bare canvas or over an image the instructor
 * uploaded (stored on S3 under uploads/images, the same place as images in the question editor).
 */
class IsValidScribbleSettings implements Rule
{
    private $message = 'Please choose what students draw on: a bare canvas, an image you upload, or an image they upload.';

    public function passes($attribute, $value): bool
    {
        $qti_array = json_decode($value, true);
        $canvas = $qti_array['canvas'] ?? null;
        // upload: Upload file and draw (each student uploads their own image, then draws on it)
        if (!in_array($canvas, ['blank', 'image', 'upload'], true)) {
            return false;
        }
        if ($canvas === 'image') {
            $s3_key = $qti_array['backgroundImageS3Key'] ?? '';
            if (!is_string($s3_key) || !preg_match('#^uploads/images/[A-Za-z0-9._-]+\.(png|jpe?g|gif)$#i', $s3_key)) {
                $this->message = 'Please upload the image that students will draw on.';
                return false;
            }
        }
        return true;
    }

    public function message(): string
    {
        return $this->message;
    }
}
