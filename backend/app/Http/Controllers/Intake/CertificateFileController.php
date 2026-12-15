<?php

namespace App\Http\Controllers\Intake;

use App\Models\Certificate;
use App\Support\Seq;
use App\Models\AuditEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * NexusLMS intent/37 R6 (user, 2026-12-15): after a certificate's notice,
 * NexusLMS delivers its redacted copy in a separate signed request (it
 * always calls; the Sun never calls in, decision 52). The Sun keeps it only
 * when it is exactly the file the notice described (version, size,
 * SHA-256); the answer is the receipt NexusLMS records.
 */
class CertificateFileController
{
    public const DISK = 'local';

    public function store(Request $request, int $lmsCertificateId)
    {
        $school = $request->attributes->get('dmz_school');
        $version = (int) $request->header('X-Certificate-Version', '0');
        $body = $request->getContent();
        $cert = Certificate::where('school_id', $school->id)->where('lms_certificate_id', $lmsCertificateId)->first();

        $refuse = fn (string $code, string $message, int $status = 409) => response()->json(['format_version' => '1', 'status' => 'refused', 'code' => $code, 'message' => $message], $status);
        if (! $cert || ! $cert->redacted_sha256) {
            return $refuse('notice_not_received', 'The notice for this certificate has not arrived yet; send the file after it.');
        }
        if ($version !== (int) $cert->version) {
            return $refuse('version_mismatch', "The Sun has version {$cert->version} of this certificate's notice, not {$version}.");
        }
        $sha = hash('sha256', $body);
        if (strlen($body) !== (int) $cert->redacted_size || ! hash_equals($cert->redacted_sha256, $sha)) {
            return $refuse('file_mismatch', 'The file is not the one the notice described (size or SHA-256).', 422);
        }

        if ($cert->file_version !== $version || ! $cert->file_path || ! Storage::disk(self::DISK)->exists($cert->file_path)) {
            $path = "certificates/{$school->id}/{$lmsCertificateId}-v{$version}-redacted.pdf";
            Storage::disk(self::DISK)->put($path, $body);
            // Its place in the push to the satellites (intent/37 R7).
            $cert->forceFill(['file_path' => $path, 'file_version' => $version, 'file_received_at' => now(), 'file_push_seq' => Seq::next()])->save();
            AuditEntry::record('certificate_file_received', "certificate {$lmsCertificateId} (school {$school->id})", ['version' => $version, 'sha256' => $sha], 'NexusLMS');
        }

        return response()->json(['format_version' => '1', 'status' => 'stored', 'version' => $version, 'sha256' => $sha, 'received_at' => $cert->file_received_at?->toIso8601String()]);
    }
}
