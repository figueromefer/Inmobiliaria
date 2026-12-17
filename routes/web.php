<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\CashRentBalanceRepairController;
use App\Http\Controllers\ArchivadoController;
use App\Http\Controllers\BackfillContratosController;
use App\Http\Controllers\ClienteController as ClienteCtl;
use App\Http\Controllers\ContractDocumentPreviewController;
use App\Http\Controllers\ContractDraftController;
use App\Http\Controllers\ContractDraftWizardController;
use App\Http\Controllers\ContractRevisionController;
use App\Http\Controllers\ContractRenewalController;
use App\Http\Controllers\ContratoCalendarController;
use App\Http\Controllers\ContratoController;
use App\Http\Controllers\ContratoPendienteController;
use App\Http\Controllers\DocumentoController;
use App\Http\Controllers\InquilinoController;
use App\Http\Controllers\MovimientoController;
use App\Http\Controllers\PagoCalendarController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PropiedadController;
use App\Http\Controllers\PrivateContractPreparationController;
use App\Http\Controllers\PrivateContractFinalizationController;
use App\Http\Controllers\PrivateContractWizardController;
use App\Http\Controllers\PublicContractRequestController;
use App\Http\Controllers\ReporteGananciasClientesController;
use App\Http\Controllers\ReporteMensualController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\Web\TicketWebController;
use App\Services\RecurringTaskService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/*
 * Operational endpoints are deliberately available only to local/testing
 * environments. Production and staging maintenance must be performed through
 * the hosting control plane or the authenticated CLI, never through HTTP.
 */
if (app()->environment(['local', 'testing'])) {
    Route::get('/__backfill_contratos_fk__', [BackfillContratosController::class, 'run']);
    Route::get('/__migrate_status__', function () {
        Artisan::call('migrate:status');

        return nl2br(e(Artisan::output()));
    });
    Route::get('/__migrate_dry_run__', function () {
        Artisan::call('migrate', ['--pretend' => true]);

        return nl2br(e(Artisan::output()));
    });
    Route::get('/__run_migrate__', function () {
        Artisan::call('migrate', ['--force' => true]);

        return nl2br(Artisan::output());
    });
    Route::get('/__clear_caches__', function () {
        Artisan::call('config:clear');
        Artisan::call('cache:clear');
        Artisan::call('route:clear');
        Artisan::call('view:clear');

        return nl2br(Artisan::output()."\nCaches limpiados ✔️");
    });
}

Route::match(['GET', 'HEAD'], '/', function () {
    return auth()->check() ? redirect()->route('tasks.index') : view('auth.login');
})->name('home');

Route::view('/login', 'auth.login')->name('login')->middleware('guest');
Route::view('/forgot-password', 'auth.forgot-password')->name('password.request')->middleware('guest');

Route::prefix('/contrato/solicitud')->name('contrato.solicitud.')->middleware('throttle:60,1')->group(function () {
    Route::get('/', [PublicContractRequestController::class, 'create'])->name('create');
    Route::post('/', [PublicContractRequestController::class, 'start'])->name('start');
    Route::get('/{reference}/recibida', [PublicContractRequestController::class, 'received'])->name('recibida');
    Route::get('/{reference}/{token}/{step}', [PublicContractRequestController::class, 'show'])->name('step');
    Route::put('/{reference}/{token}/{step}', [PublicContractRequestController::class, 'save'])->name('save');
    Route::post('/{reference}/{token}/enviar', [PublicContractRequestController::class, 'submit'])->name('submit');
});

Route::get('/dashboard', function () {
    return redirect()->route('tasks.index');
})->middleware(['auth'])->name('dashboard');

Route::middleware(['auth', 'can:manage-users'])->group(function () {
    Route::resource('users', UserController::class)->except(['show']);
    Route::get('/usuarios', function () {
        return redirect()->route('users.index');
    })->name('usuarios.index');
});

Route::middleware('auth')->group(function () {

    Route::prefix('/admin/mantenimiento')->name('admin.mantenimiento.')->middleware('can:delete-anything')->group(function () {
        Route::get('/reparar-rentas-efectivo', [CashRentBalanceRepairController::class, 'preview'])->name('reparar-rentas-efectivo.preview');
        Route::post('/reparar-rentas-efectivo', [CashRentBalanceRepairController::class, 'apply'])->name('reparar-rentas-efectivo.apply');
    });

    Route::get('/tareas', [\App\Http\Controllers\TaskController::class, 'index'])->name('tasks.index');
    Route::post('/tareas', [\App\Http\Controllers\TaskController::class, 'store'])->name('tasks.store');
    Route::patch('/tareas/{task}', [\App\Http\Controllers\TaskController::class, 'updateStatus'])->name('tasks.updateStatus');
    Route::get('/tareas/archivadas', [\App\Http\Controllers\TaskController::class, 'archived'])->name('tasks.archived');
    Route::post('/tareas/generar-recurrentes/mantenimiento', function (RecurringTaskService $service) {
        $created = $service->generateMaintenancePaymentTasks();

        return redirect()->route('tasks.index')->with('success', "Tareas de mantenimiento generadas: {$created}");
    })->middleware('can:manage-records')->name('tasks.generate-maintenance');

    Route::get('/bitacora', [ActivityLogController::class, 'index'])->name('bitacora.index');
    Route::get('/archivados', [ArchivadoController::class, 'index'])
        ->middleware('can:delete-anything')
        ->name('archivados.index');
    Route::patch('/archivados/clientes/{cliente}/restore', [ArchivadoController::class, 'restoreCliente'])
        ->middleware('can:delete-anything')
        ->name('archivados.clientes.restore');
    Route::patch('/archivados/contratos/{contrato}/restore', [ArchivadoController::class, 'restoreContrato'])
        ->middleware('can:delete-anything')
        ->name('archivados.contratos.restore');
    Route::patch('/archivados/propiedades/{propiedad}/restore', [ArchivadoController::class, 'restorePropiedad'])
        ->middleware('can:delete-anything')
        ->name('archivados.propiedades.restore');
    Route::resource('clientes', ClienteCtl::class);

    Route::get('/propiedades/mapa', [PropiedadController::class, 'mapa'])->name('propiedades.mapa');
    Route::resource('propiedades', PropiedadController::class)->parameters(['propiedades' => 'propiedad']);

    Route::resource('inquilinos', InquilinoController::class)->only(['index', 'show']);
    Route::get('/contratos', [ContratoController::class, 'index'])->name('contratos.index');
    Route::get('/contratos/{contrato}/corregir-justicia-alternativa', [ContratoController::class, 'showJusticiaAlternativaCorrection'])
        ->middleware('can:manage-records')->name('contratos.justicia-alternativa.correccion.edit');
    Route::put('/contratos/{contrato}/corregir-justicia-alternativa', [ContratoController::class, 'updateJusticiaAlternativaCorrection'])
        ->middleware('can:manage-records')->name('contratos.justicia-alternativa.correccion.update');
    Route::put('/contratos/{contrato}/comision-mensual', [ContratoController::class, 'updateMonthlyCommission'])
        ->middleware('can:manage-records')->name('contratos.comision-mensual.update');
    Route::get('/contratos/{contrato}/recalcular-igualas', [ContratoController::class, 'previewMonthlyCommissions'])->middleware('can:manage-records')->name('contratos.igualas.preview');
    Route::post('/contratos/{contrato}/recalcular-igualas', [ContratoController::class, 'recalculateMonthlyCommissions'])->middleware('can:manage-records')->name('contratos.igualas.recalculate');
    Route::post('/contratos/{contrato}/editar', [ContractRevisionController::class, 'start'])
        ->middleware('can:manage-records')->name('contratos.revision.start');
    Route::post('/contratos/{contrato}/renovar', [ContractRenewalController::class, 'store'])
        ->middleware('can:manage-records')->name('contratos.renew');
    Route::middleware(['can:create-private-contracts', 'can:manage-records'])
        ->prefix('/contratos/privados')
        ->name('contratos.privados.')
        ->group(function () {
            Route::get('/nuevo', [PrivateContractPreparationController::class, 'start'])->name('create');
            Route::get('/{draft}/preparacion', [PrivateContractPreparationController::class, 'show'])->name('preparacion.show');
            Route::put('/{draft}/preparacion/generales', [PrivateContractPreparationController::class, 'saveGeneral'])->name('preparacion.generales');
            Route::post('/{draft}/preparacion/conciliacion/{entity}', [PrivateContractPreparationController::class, 'reconcile'])->name('preparacion.conciliacion');
            Route::put('/{draft}/preparacion/fiador', [PrivateContractPreparationController::class, 'saveGuarantor'])->name('preparacion.fiador');
            Route::post('/{draft}/preparacion/siguiente', [PrivateContractPreparationController::class, 'next'])->name('preparacion.next');
            Route::get('/{draft}/captura/{step}', [PrivateContractWizardController::class, 'show'])->name('wizard.show');
            Route::put('/{draft}/captura/{step}', [PrivateContractWizardController::class, 'save'])->name('wizard.save');
            Route::get('/{draft}/finalizar', [\App\Http\Controllers\ContractCompletionController::class, 'show'])->name('completion.show');
            Route::post('/{draft}/finalizar/datos', [\App\Http\Controllers\ContractCompletionController::class, 'link'])->name('completion.link');
            Route::post('/{draft}/finalizar/arrendatario', [\App\Http\Controllers\ContractCompletionController::class, 'createTenant'])->name('completion.tenant.create');
            Route::get('/{draft}/finalizado', [\App\Http\Controllers\ContractCompletionController::class, 'success'])->name('completion.success');
            Route::post('/{draft}/generar', [PrivateContractFinalizationController::class, 'store'])->name('finalize');
            Route::post('/{draft}/generar-revision', [ContractRevisionController::class, 'publish'])->name('revision.publish');
        });
    Route::get('/contratos/pendientes', [ContratoPendienteController::class, 'index'])
        ->middleware('can:manage-records')
        ->name('contratos.pendientes.index');
    Route::get('/contratos/pendientes/{pendiente}', [ContratoPendienteController::class, 'show'])
        ->middleware('can:manage-records')
        ->name('contratos.pendientes.show');
    Route::get('/contratos/pendientes/{pendiente}/resolver', [ContratoPendienteController::class, 'showResolveForm'])
        ->middleware('can:manage-records')
        ->name('contratos.pendientes.resolver.form');
    Route::delete('/contratos/pendientes/{pendiente}', [ContratoPendienteController::class, 'destroy'])
        ->middleware('can:manage-records')
        ->name('contratos.pendientes.destroy');
    Route::post('/contratos/pendientes/{pendiente}/resolver', [ContratoPendienteController::class, 'resolver'])
        ->middleware('can:manage-records')
        ->name('contratos.pendientes.resolver');
    Route::middleware('can:manage-records')->prefix('/contratos/borradores')->name('contratos.borradores.')->group(function () {
        Route::get('/', [ContractDraftController::class, 'index'])->name('index');
        Route::get('/nuevo', [ContractDraftController::class, 'create'])->name('create');
        Route::post('/', [ContractDraftController::class, 'store'])->name('store');
        Route::post('/{draft}/conciliacion/{entity}', [ContractDraftController::class, 'linkEntity'])
            ->whereIn('entity', ['cliente', 'propiedad', 'inquilino'])
            ->name('reconciliation.link');
        Route::delete('/{draft}/conciliacion/{entity}', [ContractDraftController::class, 'unlinkEntity'])
            ->whereIn('entity', ['cliente', 'propiedad', 'inquilino'])
            ->name('reconciliation.unlink');
        Route::get('/{draft}/captura/{step}', [ContractDraftWizardController::class, 'show'])
            ->name('wizard.show');
        Route::put('/{draft}/captura/{step}', [ContractDraftWizardController::class, 'save'])
            ->name('wizard.save');
        Route::get('/{draft}/previsualizacion-documental', [ContractDocumentPreviewController::class, 'show'])->name('document-preview');
        Route::post('/{draft}/previsualizacion-documental/solicitud', [ContractDocumentPreviewController::class, 'request'])->name('document-preview.request');
        Route::post('/{draft}/previsualizacion-documental/generar', [ContractDocumentPreviewController::class, 'generate'])->name('document-preview.generate');
        Route::post('/{draft}/previsualizacion-documental/{documentVersion}/revisado', [ContractDocumentPreviewController::class, 'confirmReviewed'])->middleware('can:create-private-contracts')->name('document-preview.review');
        Route::post('/{draft}/previsualizacion-documental/documentos/{documentVersion}/reintentar', [ContractDocumentPreviewController::class, 'retry'])->name('document-preview.retry');
        Route::post('/{draft}/enlace-continuacion', [ContractDraftController::class, 'regeneratePublicContinuationLink'])
            ->name('public-continuation-link.regenerate');
        Route::delete('/{draft}', [ContractDraftController::class, 'destroy'])
            ->middleware('can:delete-anything')
            ->name('destroy');
        Route::get('/{draft}', [ContractDraftController::class, 'show'])->name('show');
        Route::get('/{draft}/editar', [ContractDraftController::class, 'edit'])->name('edit');
        Route::put('/{draft}', [ContractDraftController::class, 'update'])->name('update');
        Route::get('/{draft}/versiones', [ContractDraftController::class, 'versions'])->name('versions');
        Route::get('/{draft}/versiones/{version}', [ContractDraftController::class, 'version'])->name('version');
    });
    Route::get('/contratos/justicia-alternativa', [ContratoController::class, 'showImportJusticiaAlternativaForm'])
        ->middleware('can:import-justice-alternative-contracts')
        ->name('contratos.justicia-alternativa');
    Route::post('/contratos/justicia-alternativa/preview', [ContratoController::class, 'previewJusticiaAlternativa'])
        ->middleware('can:import-justice-alternative-contracts')
        ->name('contratos.justicia-alternativa.preview');
    Route::post('/contratos/justicia-alternativa/importar', [ContratoController::class, 'storeJusticiaAlternativa'])
        ->middleware('can:import-justice-alternative-contracts')
        ->name('contratos.justicia-alternativa.importar');
    Route::get('/contratos/{contrato}', [ContratoController::class, 'show'])->name('contratos.show');
    Route::get('/calendario', [ContratoCalendarController::class, 'index'])->name('calendario.index');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/movimientos', [MovimientoController::class, 'index'])->name('movimientos.index');
    Route::get('/movimientos/crear', [MovimientoController::class, 'create'])->name('movimientos.create');
    Route::post('/movimientos', [MovimientoController::class, 'store'])->name('movimientos.store');
    Route::get('/movimientos/{movimiento}/editar', [MovimientoController::class, 'edit'])
        ->middleware('can:manage-records')
        ->name('movimientos.edit');
    Route::put('/movimientos/{movimiento}', [MovimientoController::class, 'update'])
        ->middleware('can:manage-records')
        ->name('movimientos.update');
    Route::delete('/movimientos/{movimiento}', [MovimientoController::class, 'destroy'])
        ->middleware('can:delete-anything')
        ->name('movimientos.destroy');
    Route::patch('/movimientos/{movimiento}/aprobar', [MovimientoController::class, 'approve'])->name('movimientos.approve');
    Route::patch('/movimientos/aprobar-seleccionados', [MovimientoController::class, 'approveBulk'])
        ->middleware('can:delete-anything')
        ->name('movimientos.approve-bulk');
    Route::get('/movimientos/{movimiento}/comprobante', [MovimientoController::class, 'comprobante'])->name('movimientos.comprobante');
    Route::get('/movimientos/propiedades-por-cliente/{cliente}', [MovimientoController::class, 'propiedadesPorCliente'])->name('movimientos.propiedadesPorCliente');
    Route::get('/movimientos/propiedades/{propiedad}/renta-vigente', [MovimientoController::class, 'rentaVigentePorPropiedad'])->name('movimientos.renta-vigente');
    Route::get('/movimientos/inquilinos/{inquilino}/renta-vigente', [MovimientoController::class, 'rentaVigentePorInquilino'])->name('movimientos.inquilino-renta-vigente');
    Route::get('/movimientos/{movimiento}/recibo', [MovimientoController::class, 'recibo'])->name('movimientos.recibo');

    Route::get('/reportes/mensual', [ReporteMensualController::class, 'index'])->name('reportes.mensual');
    Route::post('/reportes/mensual/cerrar', [ReporteMensualController::class, 'cerrar'])->name('reportes.mensual.cerrar');
    Route::post('/reportes/mensual/{entrega}/reabrir', [ReporteMensualController::class, 'reabrir'])->name('reportes.mensual.reabrir');
    Route::get('/reportes/mensual/pdf', [ReporteMensualController::class, 'pdf'])->name('reportes.mensual.pdf');
    Route::get('/reportes/mensual/anexos', [ReporteMensualController::class, 'anexos'])->name('reportes.mensual.anexos');
    Route::get('/reportes/ganancias-clientes', [ReporteGananciasClientesController::class, 'index'])->name('reportes.ganancias-clientes');

    Route::resource('documentos', DocumentoController::class);
    Route::get('documentos/{documento}/download', [DocumentoController::class, 'download'])->name('documentos.download');
    Route::get('documentos/{documento}/ver', [DocumentoController::class, 'view'])->name('documentos.view');

    Route::get('/tickets', [TicketWebController::class, 'index'])->name('tickets.index');
    Route::get('/tickets/create', [TicketWebController::class, 'create'])->name('tickets.create');
    Route::post('/tickets', [TicketWebController::class, 'store'])->name('tickets.store');
    Route::get('/tickets/{ticket}', [TicketWebController::class, 'show'])->name('tickets.show');
    Route::get('/tickets/{ticket}/edit', [TicketWebController::class, 'edit'])->name('tickets.edit');
    Route::put('/tickets/{ticket}', [TicketWebController::class, 'update'])->name('tickets.update');
    Route::delete('/tickets/{ticket}', [TicketWebController::class, 'destroy'])->name('tickets.destroy');
    Route::post('/tickets/{ticket}/comments', [TicketWebController::class, 'storeComment'])->name('tickets.comments.store');
    Route::patch('/tickets/{ticket}/status', [TicketWebController::class, 'updateStatus'])->name('tickets.status.update');
    Route::get('/tickets/{ticket}/attachment/{encodedPath}', [TicketWebController::class, 'attachment'])->name('tickets.attachment');

    Route::get('/calendario/eventos-adeudos', [\App\Http\Controllers\CalendarioController::class, 'eventosDeAdeudos'])->name('calendario.eventos-adeudos');
    Route::get('/pagos-pendientes/events', [PagoCalendarController::class, 'events'])->name('api.pagos.events');
});

require __DIR__.'/auth.php';
