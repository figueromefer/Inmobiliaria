<?php

namespace App\Services;

use App\Exceptions\ContractFinalizationException;
use Illuminate\Support\Facades\Http;

class ContractDriveMetadataService
{
    /** @return array{version:string,modifiedTime:string,mimeType:string,revisionId:string} */
    public function read(string $fileId): array
    {
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $fileId)) throw new ContractFinalizationException('El documento de Drive no tiene un identificador válido.');
        try {
            $response = Http::withToken(app(GoogleServiceAccountTokenProvider::class)->accessToken())
                ->acceptJson()->timeout((int) config('services.google_contracts.timeout', 20))
                ->get('https://www.googleapis.com/drive/v3/files/'.$fileId, [
                    'fields' => 'id,mimeType,modifiedTime,version,trashed', 'supportsAllDrives' => 'true',
                ]);
            $data = $response->json();
            if (! $response->successful() || ($data['id'] ?? null) !== $fileId || ($data['trashed'] ?? false)
                || ($data['mimeType'] ?? null) !== 'application/vnd.google-apps.document'
                || ! is_string($data['version'] ?? null) || ! is_string($data['modifiedTime'] ?? null)) {
                throw new \RuntimeException('No fue posible verificar el documento.');
            }
            $revision = Http::withToken(app(GoogleServiceAccountTokenProvider::class)->accessToken())
                ->acceptJson()->timeout((int) config('services.google_contracts.timeout', 20))
                ->get('https://docs.googleapis.com/v1/documents/'.$fileId, ['fields' => 'revisionId']);
            if (! $revision->successful() || ! is_string($revision->json('revisionId')) || $revision->json('revisionId') === '') {
                throw new \RuntimeException('No fue posible verificar la revisión del documento.');
            }
            return ['version' => $data['version'], 'modifiedTime' => $data['modifiedTime'], 'mimeType' => $data['mimeType'], 'revisionId' => $revision->json('revisionId')];
        } catch (\Throwable $e) {
            throw new ContractFinalizationException('No fue posible verificar el estado del documento en Drive. Inténtalo de nuevo.', 0, $e);
        }
    }
}
