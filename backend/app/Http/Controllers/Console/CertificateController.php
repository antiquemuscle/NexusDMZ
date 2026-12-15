<?php

namespace App\Http\Controllers\Console;

use App\Services\ConsoleAccess;
use App\Services\Relay\CertificateFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A certificate's redacted copy for a console (NexusLMS intent/37 R7, user
 * 2026-12-15): served when the console can see the certificate's
 * enrollment, as its certificates show on the enrollment. The copy prints
 * "Redacted"; the official one stays in NexusLMS.
 */
class CertificateController extends ConsoleController
{
    public function file(Request $request, string $schoolUid, int $lmsCertificateId)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $q = DB::table('certificates')->join('schools', 'schools.id', '=', 'certificates.school_id')
            ->join('enrollments', fn ($j) => $j->on('enrollments.school_id', '=', 'certificates.school_id')->on('enrollments.lms_enrollment_id', '=', 'certificates.lms_enrollment_id'))
            ->where('schools.uid', $schoolUid)->where('certificates.lms_certificate_id', $lmsCertificateId)
            ->select('certificates.*');
        $cert = $access->records($q, 'enrollments.school_id', 'enrollments.company_id', 'enrollments.person_id', 'enrollments.shared', 'enrollments.company_code')->first();
        if (! $cert) {
            return $this->error('not_found', 404);
        }
        if (! $cert->file_path || ! Storage::disk(CertificateFiles::DISK)->exists($cert->file_path)) {
            return $this->error('file_not_here', 404, ['hint' => 'The redacted copy has not reached this DMZ yet.']);
        }
        CertificateFiles::fileServed($access->console->name, $cert);

        return response(Storage::disk(CertificateFiles::DISK)->get($cert->file_path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="certificate-'.$lmsCertificateId.'-v'.$cert->file_version.'-redacted.pdf"',
            'X-Content-SHA256' => $cert->redacted_sha256,
            'Cache-Control' => 'no-store',
        ]);
    }
}
