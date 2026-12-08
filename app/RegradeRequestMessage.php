<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * One message in a regrade request conversation, from the student or a grader, with an optional file.
 */
class RegradeRequestMessage extends Model
{
    const STUDENT = 'student';
    const GRADER = 'grader';

    // what can be attached: files graders and students can open in a browser
    const ALLOWED_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'gif'];
    const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;

    protected $guarded = [];

    public function regradeRequest(): BelongsTo
    {
        return $this->belongsTo(RegradeRequest::class);
    }

    public static function attachmentDir(int $assignment_id): string
    {
        return "regrade-requests/$assignment_id";
    }

    /**
     * Why an uploaded file can't be attached, or null if it can: it has to have been uploaded for this assignment,
     * be a kind people can open in a browser, and be at most 10 MB.
     */
    public static function attachmentError(array $attachment, int $assignment_id): ?string
    {
        $s3_key = (string)$attachment['s3_key'];
        $not_found = 'That file could not be found.  Please upload it again.';
        $dir = self::attachmentDir($assignment_id) . '/';
        if (strpos($s3_key, $dir) !== 0 || strpos($s3_key, '..') !== false || strpos(substr($s3_key, strlen($dir)), '/') !== false) {
            return $not_found;
        }
        $allowed = self::ALLOWED_EXTENSIONS;
        $extensions = [strtolower(pathinfo($s3_key, PATHINFO_EXTENSION)),
            strtolower(pathinfo((string)$attachment['filename'], PATHINFO_EXTENSION))];
        if (array_diff($extensions, $allowed)) {
            return 'Please attach a PDF or an image (' . implode(', ', $allowed) . ').';
        }
        if (self::where('attachment_s3_key', $s3_key)->exists()) {
            return $not_found;
        }
        $disk = Storage::disk('s3');
        if (!$disk->exists($s3_key)) {
            return $not_found;
        }
        if ($disk->size($s3_key) > self::MAX_ATTACHMENT_BYTES) {
            return 'Files can be at most 10 MB.';
        }
        return null;
    }

    public static function cleanFilename(string $filename): string
    {
        $filename = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '', $filename));
        return mb_substr($filename === '' ? 'attachment' : $filename, 0, 255);
    }

    /**
     * The header that opens a file in the browser under its own name. S3 only takes ISO-8859-1 here, and file names
     * often have other characters (a Mac screenshot has a narrow space before AM), so there's a plain ASCII name for
     * every browser plus the exact name, encoded, for browsers that read it.
     */
    public static function contentDisposition(?string $filename): string
    {
        $filename = $filename ?: 'attachment';
        $ascii = preg_replace('/[\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]/u', ' ', $filename);
        $transliterated = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $ascii) : false;
        $ascii = $transliterated !== false ? $transliterated : $ascii;
        if (strpos($filename, '?') === false) {
            //characters with no ASCII spelling (日本語) come back as ?
            $ascii = str_replace('?', '', $ascii);
        }
        $ascii = trim(preg_replace('/[^\x20-\x7E]|["\\\\]/', '', $ascii));
        if ($ascii === '' || $ascii[0] === '.') {
            //nothing left of the name but its extension
            $ascii = 'attachment' . ($ascii === '' ? '' : $ascii);
        }
        return 'inline; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
    }
}
