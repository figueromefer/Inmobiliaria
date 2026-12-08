<?php

namespace App\Console\Commands;

use App\Models\Inquilino;
use App\Services\ContractTenantReconciliationService;
use Illuminate\Console\Command;
use Throwable;

class ReconcileContractTenants extends Command
{
    protected $signature = 'contratos:reconciliar-inquilinos {--dry-run : Solo auditar (predeterminado)} {--commit : Aplicar coincidencias únicas de alta confianza} {--create-missing : Crear inquilinos sin candidato (requiere --commit)} {--confidence=high : Únicamente high} {--contract= : Limitar a un contrato}';
    protected $description = 'Audita o vincula arrendatarios existentes de contratos privados con evidencia única.';

    public function handle(ContractTenantReconciliationService $service): int
    {
        if ($this->option('dry-run') && $this->option('commit')) { $this->error('Usa --dry-run o --commit, no ambos.'); return self::FAILURE; }
        if ($this->option('create-missing') && ! $this->option('commit')) { $this->error('--create-missing requiere --commit.'); return self::FAILURE; }
        if ($this->option('confidence') !== 'high') { $this->error('Solo se admite --confidence=high.'); return self::FAILURE; }
        $id = $this->option('contract');
        if ($id !== null && (! ctype_digit((string) $id) || (int) $id < 1)) { $this->error('--contract debe ser un ID positivo.'); return self::FAILURE; }
        $base = $service->scope()->when($id, fn ($q) => $q->whereKey((int) $id));
        $ignored = (clone $base)->whereNotNull('inquilino_id')->count();
        $contracts = (clone $base)->whereNull('inquilino_id')->with(['cliente', 'propiedad'])->orderBy('id')->get();
        $tenants = Inquilino::query()->get();
        $counts = ['high' => 0, 'medium' => 0, 'none' => 0, 'insufficient' => 0, 'errors' => 0, 'updated' => 0, 'created' => 0, 'changed' => 0];
        $rows = []; $missing = [];
        foreach ($contracts as $contract) {
            try {
                $p = $service->proposal($contract, $tenants);
                $counts[$p['confidence']]++;
                $person = $p['person'];
                $name = ($person['full_name'] ?? null) ?: ($person['legal_name'] ?? '—');
                $candidates = collect($p['candidates'])->map(fn ($t) => '#'.$t->id.' '.$t->nombre)->join(' / ') ?: '—';
                $action = match ($p['confidence']) { 'high' => 'AUTO VINCULAR', 'medium' => 'REVISIÓN MANUAL', 'none' => $service->canCreateMissing($p) ? 'CREAR INQUILINO Y VINCULAR' : 'CREAR / REVISAR', default => 'SIN DATOS SUFICIENTES' };
                // Creation mode cannot tell whether a candidate appeared since an earlier dry-run.
                // Send every candidate to review instead of silently linking it.
                if ($this->option('commit') && ! $this->option('create-missing') && $p['confidence'] === 'high') { $result = $service->apply($p); $counts[$result]++; $action = $result === 'updated' ? 'VINCULADO' : 'CAMBIÓ / REVISAR'; }
                if ($this->option('commit') && $this->option('create-missing') && ! empty($p['candidates'])) { $counts['changed']++; $action = 'CAMBIÓ / REVISAR'; }
                if ($this->option('commit') && $this->option('create-missing') && $service->canCreateMissing($p)) { $result = $service->createMissing($p); $counts[$result]++; $action = $result === 'created' ? 'CREADO Y VINCULADO' : 'CAMBIÓ / REVISAR'; }
                $confidenceLabel = ['high' => 'ALTA', 'medium' => 'MEDIA', 'none' => 'NINGUNA', 'insufficient' => 'INSUFICIENTE'][$p['confidence']];
                $rows[] = [$contract->id, $person['full_name'] ?? '—', $person['legal_name'] ?? '—', $candidates, $confidenceLabel, $p['rule'], $action, $p['cliente'] ?: '—', $p['propiedad'] ?: '—', $p['domicilio'] ?: '—', $p['fecha_inicio'] ?: '—', $p['fecha_fin'] ?: '—', $p['draft_id'] ?: '—', $p['version_id'] ?: '—', $p['document_id'] ?: '—', $person['email'] ?? '—', $person['phone'] ?? '—', $person['rfc'] ?? '—', $person['address'] ?? '—'];
                if ($p['confidence'] === 'none') $missing[] = [$contract->id, $name, $person['email'] ?? '—', $person['phone'] ?? '—', $p['propiedad'] ?: '—', ($p['fecha_inicio'] ?: '—').' / '.($p['fecha_fin'] ?: '—')];
            } catch (Throwable $e) {
                $counts['errors']++;
                $this->error('Contrato #'.$contract->id.': '.$e->getMessage());
            }
        }
        $this->info($this->option('commit') ? 'MODO COMMIT' : 'MODO DRY-RUN — sin modificaciones');
        $this->line('Contratos analizados: '.$contracts->count().' | Ya vinculados ignorados: '.$ignored.' | Con snapshot utilizable: '.($counts['high'] + $counts['medium'] + $counts['none']));
        $this->line('Alta confianza: '.$counts['high'].' | Ambiguos/revisión: '.$counts['medium'].' | Sin candidato: '.$counts['none'].' | Sin datos suficientes: '.$counts['insufficient'].' | Errores: '.$counts['errors']);
        if ($this->option('commit')) $this->line('Vinculados: '.$counts['updated'].' | Creados y vinculados: '.$counts['created'].' | Cambiaron / revisión: '.$counts['changed']);
        $this->table(['Contrato', 'Nombre snapshot', 'Razón social snapshot', 'Candidato', 'Confianza', 'Criterio', 'Acción', 'Cliente', 'Propiedad', 'Domicilio', 'Inicio', 'Fin', 'Draft', 'Versión', 'Documento', 'Email', 'Teléfono', 'RFC', 'Domicilio snapshot'], $rows);
        $this->info('CONTRATOS SIN INQUILINO EN MAESTRO');
        $this->table(['Contrato', 'Nombre', 'Email', 'Teléfono', 'Propiedad', 'Vigencia'], $missing);
        return $counts['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
