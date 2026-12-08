<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ContractDraft;
use App\Models\ContractDocumentVersion;
use App\Models\ContractDraftVersion;
use App\Models\Contrato;
use App\Models\Inquilino;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Read-only proposals; only apply() may change a contract. */
class ContractTenantReconciliationService
{
    public function scope()
    {
        return Contrato::query()->where(function ($q) {
            $q->where('origen', 'privado')->orWhereNull('origen');
        })->when(Schema::hasColumn('contratos', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'));
    }

    public function proposal(Contrato $contract, ?Collection $tenants = null, bool $lock = false): array
    {
        // Never use a current draft version as a substitute for the published snapshot.
        $draftQuery = ContractDraft::query()->where('contrato_id', $contract->id)->where('status', ContractDraft::STATUS_PUBLISHED)->orderBy('id');
        if ($lock) $draftQuery->lockForUpdate();
        $drafts = $draftQuery->get();
        $versionId = $contract->contract_draft_version_id;
        $fallbackDraft = null;
        if (! $versionId && $drafts->count() === 1 && $drafts[0]->finalization_draft_version_id) {
            $fallbackDraft = $drafts[0];
            $versionId = $fallbackDraft->finalization_draft_version_id;
        }
        $versionQuery = ContractDraftVersion::query()->whereKey($versionId);
        if ($lock) $versionQuery->lockForUpdate();
        $version = $versionId ? $versionQuery->first() : null;
        if ($fallbackDraft && $version && (int) $version->contract_draft_id !== (int) $fallbackDraft->id) $version = null;
        $document = null;
        if ($contract->contract_document_version_id) {
            $documentQuery = ContractDocumentVersion::query()->whereKey($contract->contract_document_version_id);
            if ($lock) $documentQuery->lockForUpdate();
            $document = $documentQuery->first();
            if (! $document || ! $version || (int) $document->contract_draft_version_id !== (int) $version->id) $version = null;
        }
        $person = data_get($version?->canonical_payload, 'lessee.person', []);
        if (! is_array($person)) $person = [];
        $match = $this->match($person, $tenants ?? Inquilino::query()->get());
        return $match + [
            'contract_id' => $contract->id,
            'draft_id' => $version?->contract_draft_id,
            'version_id' => $version?->id,
            'contract_version_id' => $contract->contract_draft_version_id,
            'document_id' => $contract->contract_document_version_id,
            'document_fingerprint' => $document ? hash('sha256', json_encode([$document->id, $document->contract_draft_version_id, $document->document_version, $document->snapshot_hash, $document->drive_file_id, $document->url])) : null,
            'snapshot_hash' => hash('sha256', json_encode($version?->canonical_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'person' => $person,
            'cliente' => $contract->cliente?->nombre,
            'propiedad' => $contract->propiedad?->alias,
            'domicilio' => $contract->domicilio_inmueble,
            'fecha_inicio' => $contract->fecha_inicio?->format('Y-m-d'),
            'fecha_fin' => $contract->fecha_fin?->format('Y-m-d'),
        ];
    }

    public function match(array $person, Collection $tenants): array
    {
        $name = $this->name($person['full_name'] ?? null) ?: $this->name($person['legal_name'] ?? null);
        $email = $this->email($person['email'] ?? null);
        $phone = $this->phone($person['phone'] ?? null);
        $rfc = $this->rfc($person['rfc'] ?? null);
        if (! $name && ! $email && ! $phone && ! $rfc) return ['confidence' => 'insufficient', 'rule' => 'Sin snapshot utilizable', 'candidates' => [], 'candidate_id' => null];

        $possible = []; $strong = []; $names = []; $emails = []; $phones = []; $rfcs = [];
        foreach ($tenants as $tenant) {
            $tenantName = $this->name($tenant->nombre);
            $sameName = $name !== '' && $name === $tenantName;
            $similarName = false;
            if (! $sameName && mb_strlen($name) >= 6 && mb_strlen($tenantName) >= 6) {
                similar_text($name, $tenantName, $similarity);
                $similarName = $similarity >= 85;
            }
            $sameEmail = $email !== '' && $email === $this->email($tenant->correo);
            $samePhone = $phone !== '' && $phone === $this->phone($tenant->telefono);
            $sameRfc = $rfc !== '' && $rfc === $this->rfc($tenant->rfc ?? null);
            if ($sameName) $names[] = $tenant->id;
            if ($sameEmail) $emails[] = $tenant->id;
            if ($samePhone) $phones[] = $tenant->id;
            if ($sameRfc) $rfcs[] = $tenant->id;
            if ($sameName || $similarName || $sameEmail || $samePhone || $sameRfc) $possible[$tenant->id] = $tenant;
            if ($sameRfc || ($sameName && ($sameEmail || $samePhone))) $strong[$tenant->id] = ['tenant' => $tenant, 'rfc' => $sameRfc, 'email' => $sameEmail, 'phone' => $samePhone];
        }
        if (count($strong) === 1 && count($possible) === 1 && count($emails) <= 1 && count($phones) <= 1 && count($rfcs) <= 1 && count($names) <= 1) {
            $candidate = reset($strong);
            // A shared identifier is ambiguous even if only one name matches.
            $rule = $candidate['rfc'] && count($rfcs) === 1 ? 'RFC exacto único'
                : ($candidate['email'] && count($emails) === 1 ? 'nombre y correo exactos' : ($candidate['phone'] && count($phones) === 1 ? 'nombre y teléfono exactos' : null));
            if ($rule) return ['confidence' => 'high', 'rule' => $rule, 'candidates' => [$candidate['tenant']], 'candidate_id' => $candidate['tenant']->id];
        }
        if ($possible) return ['confidence' => 'medium', 'rule' => count($possible) > 1 ? 'Coincidencias ambiguas o insuficientes' : 'Coincidencia insuficiente', 'candidates' => array_values($possible), 'candidate_id' => null];
        return ['confidence' => 'none', 'rule' => 'Sin candidato', 'candidates' => [], 'candidate_id' => null];
    }

    /** Recheck contract, snapshot and candidates under transaction before a single-column update. */
    public function apply(array $original): string
    {
        return DB::transaction(function () use ($original) {
            $contract = $this->scope()->whereKey($original['contract_id'])->lockForUpdate()->first();
            if (! $contract || $contract->inquilino_id !== null) return 'changed';
            $tenants = Inquilino::query()->orderBy('id')->lockForUpdate()->get();
            $current = $this->proposal($contract, $tenants, true);
            foreach (['contract_version_id', 'document_id', 'document_fingerprint', 'draft_id', 'version_id', 'snapshot_hash', 'candidate_id', 'rule'] as $key) {
                if ($current[$key] !== $original[$key]) return 'changed';
            }
            if ($current['confidence'] !== 'high') return 'changed';
            $updated = DB::table('contratos')->where('id', $contract->id)->whereNull('inquilino_id')->update(['inquilino_id' => $current['candidate_id']]);
            if ($updated !== 1) return 'changed';
            ActivityLog::create(['user_id' => null, 'action' => 'contract_tenant_reconciled', 'model_type' => Contrato::class, 'model_id' => $contract->id, 'module' => 'contrato', 'old_values' => ['inquilino_id' => null], 'new_values' => ['inquilino_id' => $current['candidate_id'], 'source' => 'automatic_reconciliation', 'execution' => 'administrative_command', 'confidence' => 'high', 'match_rule' => $current['rule'], 'contract_draft_version_id' => $current['version_id'], 'contract_document_version_id' => $current['document_id'], 'contract_draft_id' => $current['draft_id']]]);
            return 'updated';
        }, 3);
    }

    /** The published snapshot must have a readable name and at least one valid contact. */
    public function canCreateMissing(array $proposal): bool
    {
        if (($proposal['confidence'] ?? null) !== 'none' || ! empty($proposal['candidates']) || empty($proposal['version_id'])) return false;
        $person = $proposal['person'] ?? [];
        $name = $person['full_name'] ?? null;
        if (! is_string($name) || trim($name) === '') $name = $person['legal_name'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 255) return false;
        foreach (['nationality' => 100, 'address' => 255, 'phone' => 50, 'email' => 191] as $key => $maxLength) {
            $value = $person[$key] ?? null;
            if ($value !== null && (! is_string($value) || mb_strlen($value) > $maxLength)) return false;
        }
        $email = trim($person['email'] ?? '');
        $phone = $person['phone'] ?? '';
        return ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) || $this->phone($phone) !== '';
    }

    /** Create and link only after rechecking the original proposal in one transaction. */
    public function createMissing(array $original): string
    {
        if (! $this->canCreateMissing($original)) return 'changed';

        // MySQL serializable range locks prevent inserts into the scanned tenant range
        // until this transaction finishes, including when the tenant table is empty.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            if (DB::transactionLevel() !== 0) throw new \RuntimeException('La creación requiere una transacción independiente con aislamiento serializable.');
            DB::statement('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        }

        return DB::transaction(function () use ($original) {
            $contract = $this->scope()->whereKey($original['contract_id'])->lockForUpdate()->first();
            if (! $contract || $contract->inquilino_id !== null) return 'changed';
            $tenants = Inquilino::query()->where('id', '>=', 0)->orderBy('id')->lockForUpdate()->get();
            $current = $this->proposal($contract, $tenants, true);
            foreach (['contract_version_id', 'document_id', 'document_fingerprint', 'draft_id', 'version_id', 'snapshot_hash'] as $key) {
                if ($current[$key] !== $original[$key]) return 'changed';
            }
            if (! $this->canCreateMissing($current)) return 'changed';

            $person = $current['person'];
            $name = $person['full_name'] ?? null;
            if (! is_string($name) || trim($name) === '') $name = $person['legal_name'];
            $now = now();
            // Use the query builder so the generic model observer does not copy
            // unnecessary personal data into a second ActivityLog entry.
            $tenantId = DB::table('inquilinos')->insertGetId([
                'nombre' => $name,
                'nacionalidad' => $person['nationality'] ?? null,
                'domicilio' => $person['address'] ?? null,
                'telefono' => $person['phone'] ?? null,
                'correo' => $person['email'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $updated = DB::table('contratos')->where('id', $contract->id)->whereNull('inquilino_id')->update(['inquilino_id' => $tenantId]);
            if ($updated !== 1) throw new \RuntimeException('No se pudo vincular el arrendatario; se revirtió la creación.');
            ActivityLog::create([
                'user_id' => null,
                'action' => 'contract_tenant_created_and_reconciled',
                'model_type' => Contrato::class,
                'model_id' => $contract->id,
                'module' => 'contrato',
                'old_values' => ['inquilino_id' => null],
                'new_values' => ['inquilino_id' => $tenantId, 'tenant_created' => true, 'source' => 'contract_snapshot', 'execution' => 'administrative_command', 'contract_draft_id' => $current['draft_id'], 'contract_draft_version_id' => $current['version_id'], 'contract_document_version_id' => $current['document_id']],
            ]);
            return 'created';
        });
    }

    private function name(mixed $value): string { return preg_replace('/\s+/u', ' ', trim(Str::lower(Str::ascii((string) $value)))) ?? ''; }
    private function email(mixed $value): string { return mb_strtolower(trim((string) $value)); }
    private function phone(mixed $value): string { if (preg_match('/(?:ext\.?|extension|x|#)/i', (string) $value)) return ''; $digits = preg_replace('/\D+/', '', (string) $value) ?? ''; return strlen($digits) >= 10 ? substr($digits, -10) : ''; }
    private function rfc(mixed $value): string { return strtoupper(preg_replace('/\s+/', '', (string) $value) ?? ''); }
}
