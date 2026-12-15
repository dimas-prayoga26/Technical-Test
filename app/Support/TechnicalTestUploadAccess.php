<?php

namespace App\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TechnicalTestUploadAccess
{
    private const APPLICANTS_TABLE = 'applicants';

    private const UPLOAD_REQUESTS_TABLE = 'applicant_technical_test_upload_requests';

    private const DOCUMENTS_TABLE = 'applicant_documents';

    private const LINK_TOKEN_HASH_SESSION_KEY = 'upload_file_link_token_hash';

    private const EMAIL_VERIFIED_SESSION_KEY = 'upload_file_email_verified_applicant_id';

    private const UPLOAD_VERIFIED_SESSION_KEY = 'upload_file_verified_applicant_id';

    public function applicantForRequest(string $applicantId, Request $request, bool $allowCompletedUpload = false): object
    {
        $brandKey = $this->brandKeyForHost($request->getHost());

        abort_if($brandKey === null, 404);

        $applicant = $this->applicantRecord($applicantId);

        abort_if($applicant === null, 404);
        abort_unless($this->brandMatchesApplicant($brandKey, $applicant), 404);
        abort_if(
            ! $this->hasActiveUploadLink($applicantId, $request)
            && (! $allowCompletedUpload || ! $this->hasTechnicalTestDocument($applicantId)),
            404,
        );

        return $applicant;
    }

    public function hasTechnicalTestDocument(string $applicantId): bool
    {
        return $this->connection()
            ->table(self::DOCUMENTS_TABLE)
            ->where('applicant_id', $applicantId)
            ->where('document_type', (string) config('technical_test_upload.document_type', 'technical_test'))
            ->exists();
    }

    public function isEmailVerified(Request $request, string $applicantId): bool
    {
        return (string) $request->session()->get(self::EMAIL_VERIFIED_SESSION_KEY) === $applicantId;
    }

    public function isUploadVerified(Request $request, string $applicantId): bool
    {
        return (string) $request->session()->get(self::UPLOAD_VERIFIED_SESSION_KEY) === $applicantId;
    }

    public function markEmailVerified(Request $request, string $applicantId): void
    {
        $request->session()->put(self::EMAIL_VERIFIED_SESSION_KEY, $applicantId);
        $request->session()->forget(self::UPLOAD_VERIFIED_SESSION_KEY);
    }

    public function markUploadVerified(Request $request, string $applicantId): void
    {
        $request->session()->put(self::UPLOAD_VERIFIED_SESSION_KEY, $applicantId);
        $request->session()->forget(self::EMAIL_VERIFIED_SESSION_KEY);
    }

    public function emailMatches(object $applicant, string $email): bool
    {
        return Str::lower(trim((string) $applicant->email)) === Str::lower(trim($email));
    }

    public function phonePinMatches(object $applicant, string $pin): bool
    {
        return $this->lastPhoneDigits($applicant) !== ''
            && $this->lastPhoneDigits($applicant) === $pin;
    }

    public function maskedPhone(object $applicant): string
    {
        $digits = $this->phoneDigits($applicant);

        if (Str::length($digits) <= 4) {
            return '****';
        }

        return trim(substr($digits, 0, 4).' '.substr($digits, 4, -4).' ****');
    }

    public function storeTechnicalTestDocument(string $applicantId, UploadedFile $documentFile, Request $request): string
    {
        $brandKey = $this->brandKeyForHost($request->getHost());

        abort_if($brandKey === null, 404);

        $connection = $this->connection();
        $uploadRequest = $this->activeUploadRequest($applicantId, $this->linkTokenHash($applicantId, $request));

        abort_if($uploadRequest === null, 404);

        $path = $documentFile->store(
            (string) config('technical_test_upload.storage_directory', 'uploaded-technical-tests'),
            (string) config('technical_test_upload.storage_disk', 'public'),
        );
        $documentType = (string) config('technical_test_upload.document_type', 'technical_test');
        $now = now();

        $connection->transaction(function () use ($applicantId, $connection, $documentFile, $documentType, $now, $path): void {
            $existingDocumentId = $connection
                ->table(self::DOCUMENTS_TABLE)
                ->where('applicant_id', $applicantId)
                ->where('document_type', $documentType)
                ->value('id');

            $document = [
                'applicant_id' => $applicantId,
                // applicant_upload_request_id references assessment test links only; technical test links live in their own table.
                'applicant_upload_request_id' => null,
                'document_type' => $documentType,
                'file_path' => $path,
                'original_name' => $documentFile->getClientOriginalName(),
                'mime_type' => $documentFile->getMimeType(),
                'file_size' => $documentFile->getSize(),
                'uploaded_at' => $now,
                'updated_at' => $now,
            ];

            if (is_string($existingDocumentId) && $existingDocumentId !== '') {
                $connection
                    ->table(self::DOCUMENTS_TABLE)
                    ->where('id', $existingDocumentId)
                    ->update($document);
            } else {
                $connection
                    ->table(self::DOCUMENTS_TABLE)
                    ->insert([
                        ...$document,
                        'id' => (string) Str::uuid(),
                        'created_at' => $now,
                    ]);
            }
        });

        return basename($path);
    }

    public function technicalTestDocumentForRequest(string $applicantId, Request $request): object
    {
        $brandKey = $this->brandKeyForHost($request->getHost());

        abort_if($brandKey === null, 404);

        $applicant = $this->applicantRecord($applicantId);

        abort_if($applicant === null, 404);
        abort_unless($this->brandMatchesApplicant($brandKey, $applicant), 404);

        $document = $this->connection()
            ->table(self::DOCUMENTS_TABLE)
            ->select(['file_path', 'original_name', 'mime_type'])
            ->where('applicant_id', $applicantId)
            ->where('document_type', (string) config('technical_test_upload.document_type', 'technical_test'))
            ->latest('uploaded_at')
            ->first();

        abort_if($document === null, 404);

        return $document;
    }

    private function applicantRecord(string $applicantId): ?object
    {
        return $this->connection()
            ->table(self::APPLICANTS_TABLE)
            ->select(['id', 'full_name', 'email', 'phone', 'brand_key'])
            ->where('id', $applicantId)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * The token is only in the first URL, so its hash is kept in the session for the following steps.
     * Opening a different link resets the email and phone verification.
     */
    private function hasActiveUploadLink(string $applicantId, Request $request): bool
    {
        $tokenHash = $this->linkTokenHash($applicantId, $request);

        if ($this->activeUploadRequest($applicantId, $tokenHash) === null) {
            return false;
        }

        $sessionKey = $this->linkTokenHashSessionKey($applicantId);

        if ($request->session()->get($sessionKey) !== $tokenHash) {
            $request->session()->put($sessionKey, $tokenHash);
            $request->session()->forget([self::EMAIL_VERIFIED_SESSION_KEY, self::UPLOAD_VERIFIED_SESSION_KEY]);
        }

        return true;
    }

    private function linkTokenHash(string $applicantId, Request $request): ?string
    {
        $token = $request->query('token');

        if (is_string($token) && $token !== '') {
            return hash('sha256', $token);
        }

        return $request->session()->get($this->linkTokenHashSessionKey($applicantId));
    }

    private function linkTokenHashSessionKey(string $applicantId): string
    {
        return self::LINK_TOKEN_HASH_SESSION_KEY.'.'.$applicantId;
    }

    private function activeUploadRequest(string $applicantId, ?string $tokenHash): ?object
    {
        if ($tokenHash === null) {
            return null;
        }

        $uploadRequest = $this->connection()
            ->table(self::UPLOAD_REQUESTS_TABLE)
            ->select(['id', 'used_at', 'revoked_at', 'expires_at'])
            ->where('applicant_id', $applicantId)
            ->where('token_hash', $tokenHash)
            ->first();

        if (! $this->isUploadRequestActive($uploadRequest)) {
            return null;
        }

        return $uploadRequest;
    }

    private function isUploadRequestActive(?object $uploadRequest): bool
    {
        return $uploadRequest !== null
            && $uploadRequest->used_at === null
            && $uploadRequest->revoked_at === null
            && $uploadRequest->expires_at !== null
            && Carbon::parse($uploadRequest->expires_at)->isFuture();
    }

    private function brandKeyForHost(string $host): ?string
    {
        $hostBrands = (array) config('technical_test_upload.host_brands', []);
        $hostBrand = $hostBrands[Str::lower($host)] ?? null;

        if (! is_string($hostBrand) || $hostBrand === '') {
            return null;
        }

        return $hostBrand;
    }

    private function brandMatchesApplicant(string $brandKey, object $applicant): bool
    {
        return $brandKey === $this->brandKeyFor($applicant);
    }

    private function brandKeyFor(object $applicant): string
    {
        $brandKey = Str::lower(trim((string) $applicant->brand_key));
        $knownBrandKeys = array_values((array) config('technical_test_upload.host_brands', []));

        if ($brandKey !== '' && in_array($brandKey, $knownBrandKeys, true)) {
            return $brandKey;
        }

        return (string) config('technical_test_upload.default_brand', 'rnb');
    }

    private function lastPhoneDigits(object $applicant): string
    {
        $digits = $this->phoneDigits($applicant);

        if (Str::length($digits) < 4) {
            return '';
        }

        return substr($digits, -4);
    }

    private function phoneDigits(object $applicant): string
    {
        return preg_replace('/\D+/', '', (string) $applicant->phone) ?? '';
    }

    private function connection(): ConnectionInterface
    {
        $connection = config('technical_test_upload.connection', config('database.default', 'mysql'));

        return DB::connection((string) $connection);
    }
}
