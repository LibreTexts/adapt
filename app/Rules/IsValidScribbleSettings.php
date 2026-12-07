<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

/**
 * A Scribbling question: students draw their answer either on a bare canvas or over an image the instructor
 * uploaded (stored on S3 under uploads/images, the same place as images in the question editor).
 */
class IsValidScribbleSettings implements Rule
{
    private $message = 'Please choose a bare canvas or upload an image for students to draw on.';

    public function passes($attribute, $value): bool
    {
        $qti_array = json_decode($value, true);
        $canvas = $qti_array['canvas'] ?? null;
        if (!in_array($canvas, ['blank', 'image'], true)) {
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
